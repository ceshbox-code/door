-- ТЗ 2.3: приёмка дверей менеджером. Только добавление: существующие данные не изменяются.
-- review_manager_id — менеджер, назначенный мастером на приёмку работы с дверью.
-- NULL — работу принимает только директор (все прежние работы, работы без двери, нет активных менеджеров).
-- Директор может принять любую работу независимо от этого поля.
ALTER TABLE work_records
    ADD COLUMN review_manager_id BIGINT UNSIGNED NULL AFTER door_grade,
    ADD KEY idx_wr_manager_review (review_manager_id, review_status),
    ADD CONSTRAINT fk_wr_review_manager FOREIGN KEY (review_manager_id) REFERENCES users (id);
