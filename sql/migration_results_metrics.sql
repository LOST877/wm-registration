-- Миграция: результаты теста FTP (отдельная колонка metrics, laps не используется)
-- Для гонки с протоколом кругов metrics остаётся NULL.

ALTER TABLE race_results
  ADD COLUMN metrics JSON NULL AFTER laps;
