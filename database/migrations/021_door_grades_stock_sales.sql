-- ТЗ 2.2, раздел 23: градации дверей, склады, утверждение цен, продажи, роль «менеджер».
-- Только добавление: существующие данные не изменяются и не удаляются.
-- Старые двери остаются без оценки (grade = NULL) и на производстве (location = 'production').
-- Перед применением на рабочей базе сделайте резервную копию БД (откат миграций не предусмотрен).

-- Роль менеджера (продажи со склада). Остальные значения сохраняются без изменений.
ALTER TABLE users MODIFY COLUMN role ENUM('owner','master','director','manager') NOT NULL;

-- Признак вида работы «требует оценки качества двери». По умолчанию включается только для «Ремонт двери»;
-- для остальных видов директор включает его в справочнике.
ALTER TABLE work_types
    ADD COLUMN requires_grade TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_multiple_per_door;

UPDATE work_types SET requires_grade = 1 WHERE name = 'Ремонт двери';

-- Качество, заявленное мастером при регистрации работы. К двери применяется только после приёмки директором.
ALTER TABLE work_records
    ADD COLUMN door_grade ENUM('commercial','restored','substandard') NULL AFTER resubmit_count;

-- Текущее качество и местонахождение двери.
-- commercial -> main_warehouse; restored, substandard -> small_warehouse; sold — после продажи.
ALTER TABLE doors
    ADD COLUMN grade ENUM('commercial','restored','substandard') NULL AFTER status,
    ADD COLUMN location ENUM('production','main_warehouse','small_warehouse','sold') NOT NULL DEFAULT 'production' AFTER grade,
    ADD COLUMN grade_set_by BIGINT UNSIGNED NULL AFTER location,
    ADD COLUMN grade_set_at DATETIME NULL AFTER grade_set_by,
    ADD KEY idx_doors_location (location, grade),
    ADD CONSTRAINT fk_doors_grade_set_by FOREIGN KEY (grade_set_by) REFERENCES users (id);

-- Цены на двери малого склада: предлагает менеджер, утверждает директор. Записи не удаляются и не редактируются.
-- Генерируемые столбцы + UNIQUE: не более одной цены на утверждении и не более одной действующей утверждённой на дверь.
CREATE TABLE door_prices (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    door_id          BIGINT UNSIGNED NOT NULL,
    price            DECIMAL(14,2) NOT NULL,
    status           ENUM('pending','approved','rejected','superseded','cancelled') NOT NULL DEFAULT 'pending',
    proposed_by      BIGINT UNSIGNED NOT NULL,
    proposed_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by      BIGINT UNSIGNED NULL,
    reviewed_at      DATETIME NULL,
    reject_reason    TEXT NULL,
    pending_door_id  BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status = 'pending' THEN door_id ELSE NULL END
    ) STORED,
    approved_door_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status = 'approved' THEN door_id ELSE NULL END
    ) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_price_pending_door (pending_door_id),
    UNIQUE KEY uq_price_approved_door (approved_door_id),
    KEY idx_price_door (door_id, id),
    KEY idx_price_status (status, proposed_at),
    CONSTRAINT chk_price_positive CHECK (price > 0),
    CONSTRAINT fk_price_door FOREIGN KEY (door_id) REFERENCES doors (id),
    CONSTRAINT fk_price_proposed_by FOREIGN KEY (proposed_by) REFERENCES users (id),
    CONSTRAINT fk_price_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Продажи. Цена фиксируется снимком из утверждённой цены (sale_price) и вводится не клиентом, а берётся сервером.
-- После отмены (voided_at) запись остаётся, а дверь можно продать заново.
CREATE TABLE door_sales (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    door_id               BIGINT UNSIGNED NOT NULL,
    price_id              BIGINT UNSIGNED NOT NULL,
    sale_price            DECIMAL(14,2) NOT NULL,
    buyer                 VARCHAR(190) NULL,
    payment_method        VARCHAR(40) NOT NULL,
    comment               TEXT NULL,
    sold_by               BIGINT UNSIGNED NOT NULL,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    voided_at             DATETIME NULL,
    voided_by             BIGINT UNSIGNED NULL,
    void_reason           TEXT NULL,
    active_unique_door_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN voided_at IS NULL THEN door_id ELSE NULL END
    ) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sale_active_door (active_unique_door_id),
    KEY idx_sales_created (created_at),
    KEY idx_sales_seller (sold_by, created_at),
    CONSTRAINT chk_sale_price CHECK (sale_price > 0),
    CONSTRAINT fk_sale_door FOREIGN KEY (door_id) REFERENCES doors (id),
    CONSTRAINT fk_sale_price FOREIGN KEY (price_id) REFERENCES door_prices (id),
    CONSTRAINT fk_sale_sold_by FOREIGN KEY (sold_by) REFERENCES users (id),
    CONSTRAINT fk_sale_voided_by FOREIGN KEY (voided_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Журнал перемещений и смен качества: только добавление записей, пишется системой (приёмка работы, ручная
-- корректировка директора, продажа, отмена продажи).
CREATE TABLE door_movements (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    door_id        BIGINT UNSIGNED NOT NULL,
    from_location  ENUM('production','main_warehouse','small_warehouse','sold') NOT NULL,
    to_location    ENUM('production','main_warehouse','small_warehouse','sold') NOT NULL,
    from_grade     ENUM('commercial','restored','substandard') NULL,
    to_grade       ENUM('commercial','restored','substandard') NULL,
    source         ENUM('work_accept','manual_correction','sale','sale_void') NOT NULL,
    work_record_id BIGINT UNSIGNED NULL,
    sale_id        BIGINT UNSIGNED NULL,
    reason         TEXT NULL,
    created_by     BIGINT UNSIGNED NOT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mov_door (door_id, id),
    KEY idx_mov_created (created_at),
    CONSTRAINT fk_mov_door FOREIGN KEY (door_id) REFERENCES doors (id),
    CONSTRAINT fk_mov_work FOREIGN KEY (work_record_id) REFERENCES work_records (id),
    CONSTRAINT fk_mov_sale FOREIGN KEY (sale_id) REFERENCES door_sales (id),
    CONSTRAINT fk_mov_created_by FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
