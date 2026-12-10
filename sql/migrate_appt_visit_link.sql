-- 有医帮：预约 → 就诊关联字段（修复「面板完成」只改预约、留下悬空 waiting 就诊的口径缺陷）
-- 2026-11-28
-- 目标库：youyibang
-- 说明：appointments 增加 visit_id，appt_walkin 接诊建 visit 后写回该预约；
--       面板「完成」据此改走 finish_visit（同时结束就诊与预约）。
-- 可重复执行：先查 information_schema 判断列是否存在，已存在则跳过。

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'appointments'
    AND COLUMN_NAME = 'visit_id'
);

SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE appointments ADD COLUMN visit_id INT NULL COMMENT ''关联就诊ID（appt_walkin 接诊后写回，供「完成」走 finish_visit）''',
  'SELECT ''appointments.visit_id 已存在，跳过'' AS migration_note');

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
