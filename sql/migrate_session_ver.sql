-- 会话版本号（路线图项）：users 增加 session_ver，用于让改密/重置密码/强制下线
-- 立即踢掉其他设备上的既有会话。
-- MySQL 5.7 无 ADD COLUMN IF NOT EXISTS，用 information_schema 判断后动态执行，可重复运行。
-- 口径：登录时把库里的 session_ver 写进会话，每次会话复核比对；不一致即判会话过期。
--       改密/重置/强制下线把该账号 session_ver+1，旧会话的 sver 就落后了。
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'session_ver');
SET @s := IF(@c = 0, 'ALTER TABLE users ADD COLUMN session_ver INT NOT NULL DEFAULT 0 COMMENT ''会话版本号，递增即踢掉既有会话''', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
