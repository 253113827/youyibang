-- 手机号库内加密与盲索引（2026-12-03）
-- 手机号被 6 处 SQL 拿去做 LIKE 模糊检索，直接加密会让"输入 138 出所有 138 开头"失效。
-- 口径见 lib/phone.php：号码本体 AES-256-GCM 入库 + 子串盲索引表支持模糊检索 + 整号盲索引列支持等值查重。
-- 幂等：可重复执行（列/表/索引均先判断再建）。
SET @db := DATABASE();

-- 1) 整号盲索引列（等值查重、微信登录、预约对档用）
SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `patients` ADD COLUMN `phone_h` char(32) NOT NULL DEFAULT '''' COMMENT ''手机号盲索引（整号 HMAC，等值/查重）''',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='patients' AND COLUMN_NAME='phone_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `patients` ADD KEY `idx_phone_h` (`phone_h`)', 'DO 0') FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='patients' AND INDEX_NAME='idx_phone_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2) 子串盲索引表（3~11 位数字子串的 HMAC，支撑 LIKE 语义的模糊检索）
CREATE TABLE IF NOT EXISTS `phone_idx` (
  `idx_hash` char(32) NOT NULL COMMENT '子串 HMAC（数据密钥派生，域分离 phone-bidx-v1）',
  `patient_id` int(11) NOT NULL,
  `len` tinyint(4) NOT NULL DEFAULT '0' COMMENT '子串位数（3~11）',
  PRIMARY KEY (`idx_hash`,`patient_id`),
  KEY `pid` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='手机号子串盲索引：加密后仍可"输入任意 3 位以上片段"检索';

-- 3) 列宽：密文（enc:v1: + base64(iv16+tag+密文)）约 60 字符，varchar(20) 装不下。
--    这一条不做，写入会直接报 "Data too long for column 'phone'"——加密不是"改个值"，是"换个长度"。
ALTER TABLE `patients` MODIFY COLUMN `phone` varchar(255) DEFAULT '' COMMENT '手机号（AES-256-GCM 密文，见 lib/phone.php）';
ALTER TABLE `patients` MODIFY COLUMN `contact_phone` varchar(255) DEFAULT NULL COMMENT '联系人电话（AES-256-GCM 密文）';
