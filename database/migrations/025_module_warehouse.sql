-- Модуль «Склад и продажи» (modules/warehouse): запись о состоянии модуля. Таблицы склада, цен и продаж создала миграция 021 и не меняются.
-- Модуль включён сразу: поведение системы после обновления не меняется.
INSERT INTO modules (name, is_enabled, version) VALUES ('warehouse', 1, '1.0.0')
    ON DUPLICATE KEY UPDATE name = name;
