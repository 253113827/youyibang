-- 拼音简拼搜索（路线图项）：patients 增加简拼字段
-- MySQL 5.7 无 ADD COLUMN IF NOT EXISTS，用 information_schema 判断后动态执行，可重复运行
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND COLUMN_NAME = 'py_abbr');
SET @s := IF(@c = 0, 'ALTER TABLE patients ADD COLUMN py_abbr VARCHAR(32) NULL', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @i := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND INDEX_NAME = 'idx_py_abbr');
SET @s2 := IF(@i = 0, 'ALTER TABLE patients ADD INDEX idx_py_abbr (py_abbr)', 'SELECT 1');
PREPARE st2 FROM @s2; EXECUTE st2; DEALLOCATE PREPARE st2;
