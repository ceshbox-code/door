-- Модуль «Уведомления» (modules/notifications): запись о состоянии модуля. Таблицы уведомлений создала миграция 022 и не меняются.
-- Модуль включён сразу: поведение системы после обновления не меняется.
INSERT INTO modules (name, is_enabled, version) VALUES ('notifications', 1, '1.0.0')
    ON DUPLICATE KEY UPDATE name = name;
