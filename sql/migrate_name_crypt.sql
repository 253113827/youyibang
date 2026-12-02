-- 姓名与身份证库内加密 + 盲索引（2026-12-03）
--
-- 为什么这两列是最后一块：病历、处方、手机号都加密之后，库里最明摆着的患者标识就是
-- 姓名和身份证号。姓名 + 诊断 = 这个人得了什么病；身份证号里有出生日期、性别、户籍地。
--
-- 加密会让一批 SQL 静默失效（口径见 lib/name.php 头注释）：
--   `name LIKE '%kw%'` 模糊检索一条都命中不了、`GROUP BY id_card` 把同一个人拆成 N 个、
--   `id_card<>''` 判空恒真、`ORDER BY name` 变成随机序、`WHERE name=?` 等值永不命中。
-- 所以这一层不是"把值换成密文"，而是**同时给三样东西**：密文本体、整值盲索引（撑等值/分组/判空）、
-- 子串盲索引（撑模糊检索）。缺一样就有一类功能静默坏掉。
--
-- 加密不是改值，是换类型/换长度（本项目第六例）：
--   密文形如 `enc:v1:<base64(iv16+tag+cipher)>`，姓名约 60~80 字符、18 位身份证约 90 字符，
--   `varchar(50)` / `varchar(20)` 装不下，写入会直接报 "Data too long for column 'name'"。
--   必须先 MODIFY 成 varchar(255)。
--
-- 幂等：可重复执行（列/表/索引均先判断再建）。存量明文由 scripts/name_backfill.php 迁移。
SET @db := DATABASE();

-- 1) 列宽：密文装不下原宽度。这一条不做，写入直接报错（不是"加密失败"，是"插不进去"）。
ALTER TABLE `patients` MODIFY COLUMN `name` varchar(255) NOT NULL COMMENT '姓名（AES-256-GCM 密文，见 lib/name.php）';
ALTER TABLE `patients` MODIFY COLUMN `id_card` varchar(255) DEFAULT '' COMMENT '身份证号（AES-256-GCM 密文，见 lib/name.php）';
-- 紧急联系人姓名同理：varchar(50) 装不下密文（这是同一类坑的第七例，写迁移脚本时才发现——
-- 姓名加密时没人想到"另一个人的名字"也在同一张表里）。
ALTER TABLE `patients` MODIFY COLUMN `contact_name` varchar(255) DEFAULT NULL COMMENT '紧急联系人（AES-256-GCM 密文）';

-- 2) 整值盲索引列（等值查档、重复建档分组、判空、三要素比对用）
SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `patients` ADD COLUMN `name_h` char(32) NOT NULL DEFAULT '''' COMMENT ''姓名盲索引（整值 HMAC，等值/分组/判空）''',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='patients' AND COLUMN_NAME='name_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `patients` ADD COLUMN `id_h` char(32) NOT NULL DEFAULT '''' COMMENT ''证件号盲索引（整值 HMAC，等值/查重/判空）''',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='patients' AND COLUMN_NAME='id_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `patients` ADD KEY `idx_name_h` (`name_h`)', 'DO 0') FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='patients' AND INDEX_NAME='idx_name_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `patients` ADD KEY `idx_id_h` (`id_h`)', 'DO 0') FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='patients' AND INDEX_NAME='idx_id_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3) 子串盲索引表。姓名记 1~6 字全部子串（单字也记——中文检索经常只输一个姓），
--    身份证记 4~18 位数字子串。短串查询走退化路径（全表解密过滤，见 name_search_ids）。
CREATE TABLE IF NOT EXISTS `name_idx` (
  `idx_hash` char(32) NOT NULL COMMENT '子串 HMAC（数据密钥派生，域分离 name-bidx-v1）',
  `patient_id` int(11) NOT NULL,
  `len` tinyint(4) NOT NULL DEFAULT '0' COMMENT '子串字数（1~6）',
  PRIMARY KEY (`idx_hash`,`patient_id`),
  KEY `pid` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='姓名子串盲索引：加密后仍可"输入任意片段"检索';

CREATE TABLE IF NOT EXISTS `id_idx` (
  `idx_hash` char(32) NOT NULL COMMENT '子串 HMAC（数据密钥派生，域分离 id-bidx-v1）',
  `patient_id` int(11) NOT NULL,
  `len` tinyint(4) NOT NULL DEFAULT '0' COMMENT '子串位数（4~18）',
  PRIMARY KEY (`idx_hash`,`patient_id`),
  KEY `pid` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='证件号子串盲索引：加密后仍可"输入任意 4 位以上片段"检索';
