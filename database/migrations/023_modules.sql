-- Модули системы: включённое состояние хранится в БД, код модулей лежит в папках modules/ (встроенные) и modules-ext/ (добавленные).
-- Только добавление таблицы: существующие данные не изменяются и не удаляются.
-- Перед применением на рабочей базе сделайте резервную копию БД (откат миграций не предусмотрен).

CREATE TABLE IF NOT EXISTS modules (
    name        VARCHAR(40)     NOT NULL,
    is_enabled  TINYINT(1)      NOT NULL DEFAULT 0,
    version     VARCHAR(20)     NULL,
    updated_by  BIGINT UNSIGNED NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (name),
    CONSTRAINT fk_modules_user FOREIGN KEY (updated_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Встроенный модуль «Резервные копии» включён сразу: поведение системы после обновления не меняется.
INSERT INTO modules (name, is_enabled, version) VALUES ('backups', 1, '1.0.0')
    ON DUPLICATE KEY UPDATE name = name;
