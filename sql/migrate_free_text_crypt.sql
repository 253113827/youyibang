-- 患者档案自由文本 + 代煎收件信息库内加密（2026-12-04）
--
-- 为什么这一批此前一直敞着：前几批加密的都是"有检索/比对依赖"的列——手机号要 LIKE 前缀、
-- 姓名要子串检索、证件号要等值比对，所以加密时得同时补盲索引、改判据，成本高、先做。
-- 这一批相反：过敏史/既往史/家族史/血压/职业/住址/备注、代煎收件人/号码/地址/备注/作废原因
-- 一共十二列，没有任何 SQL 运算依赖（不参与 LIKE/ORDER BY/GROUP BY/聚合），加密不改变
-- 任何查询语义，属于"顺手就该锁上、却一直敞着"的部分。
--
-- 泄露形态很直白：拿到库的人不用解任何密文就知道"这个人是青霉素过敏、糖尿病十年、
-- 住在某某小区 3 栋 201"，以及"代煎的药寄给谁、号码多少"。病历早就锁上了，反倒是
-- 这几句最常被翻看的话敞着。
--
-- 加密不是改值，是换长度（本项目第九例）：密文长度 = 7 + base64(28 + 明文字节)。
-- 原宽度装不下，不做这一条，写入直接报 "Data too long for column"——实测迁移脚本
-- 在 blood_pressure/occupation/receiver/receiver_phone 四列上就是被这个卡住的。
-- 列宽按"该列原宽度全部填满"的最坏情况算，留出余量：
--   20 字 → 71 字节，取 96；40/50 字 → 99/111，取 128；200 字 → 311，取 400；
--   500 字 → 711，取 768；1000 字 → 1379，取 1400。
--
-- 幂等：MODIFY COLUMN 本身可重复执行，复跑无副作用。存量明文由
-- scripts/free_text_backfill.php 迁移（幂等，已带 enc:v1: 前缀的行跳过）。
SET @db := DATABASE();

-- 1) 患者档案七列
ALTER TABLE `patients` MODIFY COLUMN `allergy` varchar(768) DEFAULT '' COMMENT '过敏史（AES-256-GCM 密文，见 lib/crypt.php）';
ALTER TABLE `patients` MODIFY COLUMN `past_history` varchar(1400) DEFAULT NULL COMMENT '既往史（AES-256-GCM 密文）';
ALTER TABLE `patients` MODIFY COLUMN `family_history` varchar(1400) DEFAULT NULL COMMENT '家族史（AES-256-GCM 密文）';
ALTER TABLE `patients` MODIFY COLUMN `blood_pressure` varchar(96) DEFAULT NULL COMMENT '血压（AES-256-GCM 密文）';
ALTER TABLE `patients` MODIFY COLUMN `occupation` varchar(128) DEFAULT NULL COMMENT '职业（AES-256-GCM 密文）';
ALTER TABLE `patients` MODIFY COLUMN `address` varchar(400) DEFAULT NULL COMMENT '住址（AES-256-GCM 密文）';
ALTER TABLE `patients` MODIFY COLUMN `note` varchar(768) DEFAULT NULL COMMENT '备注（AES-256-GCM 密文）';

-- 2) 代煎收件信息五列（快递面单上那一套）
ALTER TABLE `decoction_orders` MODIFY COLUMN `receiver` varchar(128) DEFAULT '' COMMENT '收件人（AES-256-GCM 密文）';
ALTER TABLE `decoction_orders` MODIFY COLUMN `receiver_phone` varchar(128) DEFAULT '' COMMENT '收件人电话（AES-256-GCM 密文）';
ALTER TABLE `decoction_orders` MODIFY COLUMN `address` varchar(400) DEFAULT '' COMMENT '收件地址（AES-256-GCM 密文）';
ALTER TABLE `decoction_orders` MODIFY COLUMN `remark` varchar(768) DEFAULT '' COMMENT '备注（AES-256-GCM 密文）';
ALTER TABLE `decoction_orders` MODIFY COLUMN `cancel_reason` varchar(400) DEFAULT '' COMMENT '作废原因（AES-256-GCM 密文）';
