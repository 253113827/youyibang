-- 牙科牙位图（路线图项）：opd_records 增加牙位记录字段
-- MySQL 5.7 无 ADD COLUMN IF NOT EXISTS，用 information_schema 判断后动态执行，可重复运行
-- 字段存 FDI 牙位→状态映射（如 {"teeth":{"16":"missing","26":"caries"}}），不存展示文本，
-- 便于后续按状态统计（缺牙数、龋齿数）与导出
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records' AND COLUMN_NAME = 'dental_chart');
SET @s := IF(@c = 0, 'ALTER TABLE opd_records ADD COLUMN dental_chart JSON NULL', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
