-- 预约/叫号表（appointments）姓名与号码库内加密 + 盲索引（2026-12-03）
--
-- 为什么这张表也要加密：它是"当日工作单"，一直按"加密会拖垮当日排队的等值比对"的取舍留着明文。
-- 但实测它并没有当日清理——最早一条是 3 周前的预约（2026-11-13），48 份姓名与号码长期躺在库里。
-- 病历、处方、姓名、号码都锁上之后，这张表成了唯一还敞着的一摞纸：拿到库的人翻一眼就知道
-- "哪些人约过号、电话是多少、身份证号多少"，而且这些人的病历早就锁上了，反而对不上。
--
-- 前序的取舍为什么现在能改：这张表没有 patient_id（只有 name/phone/id_card 的副本），
-- 所以等值比对（同人同日去重、查历史预约、微信端查我的预约）全靠 name+phone 两列。
-- 直接加密会让这些比对永不命中——但那正是盲索引能撑住的：整值 HMAC 列（name_h/phone_h）
-- 撑等值比对，密文本体撑展示（读侧取数层白名单只认列名 name/phone/id_card，
-- 同一份密文会自动解密，所以二十余处读点一行都不用改）。
--
-- 这张表不需要子串索引：没有"输入 138 出所有 138 开头"这类模糊检索，
-- 只有等值与展示，所以只建整值索引列，不建 name_idx/phone_idx 那样的子串表。
--
-- 加密不是改值，是换长度（本项目第八例）：name varchar(50)、phone varchar(20)、
-- id_card varchar(20) 装不下 60~90 字符的密文，必须先 MODIFY 成 varchar(255)。
--
-- 幂等：可重复执行。存量明文由 scripts/appt_backfill.php 迁移。
SET @db := DATABASE();

-- 1) 列宽：密文装不下原宽度。不做这一条，写入直接报 "Data too long for column 'name'"。
ALTER TABLE `appointments` MODIFY COLUMN `name` varchar(255) NOT NULL DEFAULT '' COMMENT '预约人姓名（AES-256-GCM 密文，见 lib/name.php）';
ALTER TABLE `appointments` MODIFY COLUMN `phone` varchar(255) NOT NULL DEFAULT '' COMMENT '预约人电话（AES-256-GCM 密文，见 lib/phone.php）';
ALTER TABLE `appointments` MODIFY COLUMN `id_card` varchar(255) DEFAULT '' COMMENT '身份证号（AES-256-GCM 密文，见 lib/name.php）';

-- 2) 整值盲索引列（同人同日去重、查历史预约、微信端查我的预约、判空用）
SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `appointments` ADD COLUMN `name_h` char(32) NOT NULL DEFAULT '''' COMMENT ''姓名盲索引（整值 HMAC，等值比对）''',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='name_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `appointments` ADD COLUMN `phone_h` char(32) NOT NULL DEFAULT '''' COMMENT ''电话盲索引（整值 HMAC，等值比对）''',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='phone_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `appointments` ADD COLUMN `id_h` char(32) NOT NULL DEFAULT '''' COMMENT ''证件号盲索引（整值 HMAC，等值比对/判空）''',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='id_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `appointments` ADD KEY `idx_appt_name_h` (`name_h`)', 'DO 0') FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND INDEX_NAME='idx_appt_name_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `appointments` ADD KEY `idx_appt_phone_h` (`phone_h`)', 'DO 0') FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND INDEX_NAME='idx_appt_phone_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `appointments` ADD KEY `idx_appt_id_h` (`id_h`)', 'DO 0') FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND INDEX_NAME='idx_appt_id_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
