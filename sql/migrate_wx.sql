/* 微诊所微信端（2026-12-01）
 * ABC 的「微诊所」是让患者在微信里自助查记录、看处方、收消息、看预约。
 * 本项目原先只有网页版自助查询：患者每次都要手动输姓名+电话+身份证，输错一个就查不到。
 * 微信端的核心是「不用反复填三要素」——诊所生成一条带签名的链接，患者点一次即可长期进自己的记录。
 *
 * 安全取舍：
 *  - 只存 sha256 哈希，明文只在生成时返回一次（与 api_keys 同一套）；
 *  - token 是 24 字节随机（48 hex），不含患者 id；
 *  - 有效期可配（默认 180 天、上限 365），撤销即时生效；
 *  - 记 last_used_at/use_cnt，诊所能看到链接最近用过没有；
 *  - 只授权读自己的记录，不授权改任何东西。 */

SET @db := DATABASE();

CREATE TABLE IF NOT EXISTS `wx_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `token_hash` char(64) NOT NULL COMMENT 'sha256(明文)，明文只在生成时返回一次',
  `patient_id` int(11) NOT NULL,
  `label` varchar(60) NOT NULL DEFAULT '' COMMENT '用途说明（谁发的、什么场景）',
  `expires_at` datetime NOT NULL,
  `revoked` tinyint(1) NOT NULL DEFAULT '0',
  `last_used_at` datetime DEFAULT NULL,
  `use_cnt` int(11) NOT NULL DEFAULT '0',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_hash` (`token_hash`),
  KEY `idx_pid` (`patient_id`,`id`),
  KEY `idx_exp` (`revoked`,`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='患者微信端访问凭证（只存哈希）';
