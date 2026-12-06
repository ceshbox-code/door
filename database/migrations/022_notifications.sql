-- ТЗ 2.3: уведомления пользователей (внутри приложения и push на устройство).
-- Только добавление таблиц: существующие данные не изменяются и не удаляются.
-- Перед применением на рабочей базе сделайте резервную копию БД (откат миграций не предусмотрен).

-- Уведомления. Создаются системой при событиях (приёмка, цены, продажи, выплаты), адресованы одному пользователю.
CREATE TABLE notifications (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NOT NULL,
    type        VARCHAR(40) NOT NULL,
    title       VARCHAR(190) NOT NULL,
    body        VARCHAR(500) NOT NULL DEFAULT '',
    link        VARCHAR(120) NOT NULL DEFAULT '',
    entity_type VARCHAR(40) NULL,
    entity_id   BIGINT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at     DATETIME NULL,
    pushed_at   DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_notif_user (user_id, read_at, id),
    KEY idx_notif_created (created_at),
    CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Подписки устройств на push (адрес push-службы браузера и ключи шифрования). Одно устройство — одна запись.
CREATE TABLE push_subscriptions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         BIGINT UNSIGNED NOT NULL,
    endpoint        VARCHAR(600) NOT NULL,
    endpoint_hash   CHAR(64) NOT NULL,
    p256dh          VARCHAR(120) NOT NULL,
    auth            VARCHAR(40) NOT NULL,
    user_agent      VARCHAR(190) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_success_at DATETIME NULL,
    failures        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_push_endpoint (endpoint_hash),
    KEY idx_push_user (user_id),
    CONSTRAINT fk_push_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ключи VAPID сервера (создаются автоматически при первом включении push). Одна запись.
CREATE TABLE push_vapid (
    id          TINYINT UNSIGNED NOT NULL,
    public_key  VARCHAR(120) NOT NULL,
    private_pem TEXT NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
