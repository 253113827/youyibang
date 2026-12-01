-- 有医帮 · 等保（网络安全等级保护 2.0 二级）技术层面补齐
-- 2026-12-01
--
-- 为什么建这三张表：
--  1) login_logs：等保要求"审计记录覆盖每个用户的重要安全事件"，登录成功/失败是最基本的
--     一类。原先系统只有业务审计（audit_logs），谁在什么时候登录失败过、从哪个 IP 试的、
--     试了几次被锁，一概查不到——被暴力猜密码时没有任何痕迹。
--  2) sec_config：密码策略/锁定阈值/闲置超时/审计留存期这些是"可配置的安全基线"，
--     写死在代码里改一次要发版，放配置表才能按等级保护测评意见调整。
--  3) pw_history：等保要求"口令定期更换且不能重复使用历史口令"。只存 hash 不存明文，
--     校验时用 password_verify 逐条比对。

CREATE TABLE IF NOT EXISTS login_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(50) NOT NULL DEFAULT '' COMMENT '登录名（失败时也记，含不存在的账号）',
  uid INT NOT NULL DEFAULT 0 COMMENT '匹配到的用户 id，0=账号不存在',
  role VARCHAR(20) NOT NULL DEFAULT '' COMMENT '登录时角色快照',
  ok TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=成功 0=失败',
  reason VARCHAR(60) NOT NULL DEFAULT '' COMMENT '失败原因/成功留空',
  ip VARCHAR(45) NOT NULL DEFAULT '' COMMENT '来源 IP（含 IPv6）',
  ua VARCHAR(200) NOT NULL DEFAULT '' COMMENT '浏览器标识',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user_time (username, created_at),
  KEY idx_time (created_at),
  KEY idx_ip (ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='登录审计（成功/失败/锁定）';

CREATE TABLE IF NOT EXISTS sec_config (
  k VARCHAR(40) NOT NULL,
  v VARCHAR(255) NOT NULL DEFAULT '',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='安全基线配置';

CREATE TABLE IF NOT EXISTS pw_history (
  id INT NOT NULL AUTO_INCREMENT,
  uid INT NOT NULL DEFAULT 0,
  pw_hash VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_uid_time (uid, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='历史口令（只存 hash，用于"不得重复使用"校验）';

-- 口令有效期需要"最近一次改密时间"。原 users 表只有 last_login_at，判不出"多久没换口令"。
-- MySQL 5.7 没有 ADD COLUMN IF NOT EXISTS，用 information_schema 判一次再决定执行。
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='password_changed_at');
SET @s := IF(@c=0,
  'ALTER TABLE users ADD COLUMN password_changed_at DATETIME NULL COMMENT ''最近一次改密时间'' AFTER password',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 存量账号的改密时间回填为创建时间（不是"今天"，避免一上线所有账号都算刚改过、永远不过期）
UPDATE users SET password_changed_at = created_at WHERE password_changed_at IS NULL AND created_at IS NOT NULL;

INSERT INTO sec_config (k, v) VALUES
  ('pw_min_len', '8'),
  ('pw_classes', '3'),
  ('pw_expire_days', '90'),
  ('pw_history_n', '5'),
  ('login_fail_max', '5'),
  ('login_lock_min', '15'),
  ('idle_timeout_min', '30'),
  ('audit_keep_days', '180')
ON DUPLICATE KEY UPDATE k = k;
