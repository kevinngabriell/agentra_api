-- =============================================================================
-- Agentra v2.3.0: task assignee and list index (CODE_REVIEW_2026-12-22: AM-36)
-- =============================================================================
-- tasks.assigned_to: user_id (app_user) yang menerima tugas. NULL = belum ditugaskan (terlihat di perusahaan).
-- Index untuk daftar per penerima dan pagination per status/tanggal jatuh tempo.
-- Re-runnable: kolom dan index hanya ditambah bila belum ada. Jalankan di schema APP, lalu deploy API.
-- =============================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'tasks' AND column_name = 'assigned_to') = 0,
    'ALTER TABLE `tasks` ADD COLUMN `assigned_to` VARCHAR(64) NULL AFTER `created_by`', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'tasks' AND index_name = 'idx_tasks_assignee') = 0,
    'ALTER TABLE `tasks` ADD KEY `idx_tasks_assignee` (`company_id`, `assigned_to`, `status`, `due_date`)', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'tasks' AND index_name = 'idx_tasks_company_status_due') = 0,
    'ALTER TABLE `tasks` ADD KEY `idx_tasks_company_status_due` (`company_id`, `status`, `due_date`)', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;
