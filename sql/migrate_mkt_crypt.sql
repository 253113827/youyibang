-- 营销名单（mkt_targets）姓名/号码/正文库内加密（2026-12-03）
--
-- 为什么这张表也要加密：它是"发出去的副本"——逐人留痕的姓名、号码、以及按模板渲染后的正文。
-- 主档（patients）锁上之后，这 959 行副本成了最容易翻的一摞：拿到库的人不用解任何密文，
-- 扫一眼就知道"这 959 个人是谁、电话多少、上次什么时候来看的、这次发给他什么话"。
-- 正文里的 {姓名} 占位符渲染后就是真名，所以只锁姓名列不锁正文等于没锁（正文里写着"张某某您好"）。
--
-- 这张表不需要盲索引：名单的判重键是 (campaign_id, patient_id)（唯一键 uk_camp_pid），
-- 没有一处 SQL 拿 name/phone/content 做等值或 LIKE 检索——检索全在 patients 那边做，
-- 名单只是"筛出来的人 + 发出去的什么"的留痕。所以只加密本体，不建 name_h/phone_h。
--
-- 加密不是改值，是换长度/换类型（本项目第九例）：name varchar(50)、phone varchar(20) 装不下密文；
-- content varchar(600) 装 600 字正文的密文（base64 后约 840 字符 + 前缀）也装不下，故换成 text。
--
-- 幂等：可重复执行。存量明文由 scripts/mkt_backfill.php 迁移。
ALTER TABLE `mkt_targets` MODIFY COLUMN `name` varchar(255) NOT NULL DEFAULT '' COMMENT '收件人姓名（AES-256-GCM 密文，见 lib/name.php）';
ALTER TABLE `mkt_targets` MODIFY COLUMN `phone` varchar(255) NOT NULL DEFAULT '' COMMENT '收件人电话（AES-256-GCM 密文，见 lib/phone.php）';
ALTER TABLE `mkt_targets` MODIFY COLUMN `content` text COMMENT '按模板渲染后的正文（密文；正文里含渲染出的姓名，只锁姓名列等于没锁）';
