-- Модуль «Модели дверей» (modules/doormodels).
CREATE TABLE door_models (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, name VARCHAR(190) NOT NULL,
    PRIMARY KEY (id), UNIQUE KEY uq_door_models_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE door_model_codes (
    barcode VARCHAR(64) NOT NULL, model_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (barcode),
    CONSTRAINT fk_dmc_model FOREIGN KEY (model_id) REFERENCES door_models (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE door_barcodes (
    door_id BIGINT UNSIGNED NOT NULL, barcode VARCHAR(64) NOT NULL,
    scanned_by BIGINT UNSIGNED NOT NULL, scanned_at DATETIME NOT NULL,
    PRIMARY KEY (door_id), KEY idx_door_barcodes_code (barcode),
    CONSTRAINT fk_db_door FOREIGN KEY (door_id) REFERENCES doors (id),
    CONSTRAINT fk_db_user FOREIGN KEY (scanned_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO modules (name, is_enabled, version) VALUES ('doormodels', 1, '1.0.0')
    ON DUPLICATE KEY UPDATE name = name;
