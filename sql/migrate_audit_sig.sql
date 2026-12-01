/* 有医帮 - 审计行签名（HMAC，密钥不在库内）
 * 哈希链是"自己算自己的"：谁拿到库，改一行再把后面整段重算，链照样验得过。
 * 行签名把密钥挪到库外文件（/www/backup/yyb_keys/audit.key，0600），改行的人算不出 HMAC。
 * 本脚本只加列与指纹表，不签名存量行——存量行由 scripts/audit_sign_backfill.php 逐条补签
 * （补签要用同一份 payload 口径，放在脚本里做比放在 SQL 里做可控）。
 * 幂等：列已存在时 ALTER 会报错，用存储过程先查 information_schema 再决定加不加。 */

CREATE TABLE IF NOT EXISTS `audit_key_meta` (
  `id` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `key_fp` char(8) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP PROCEDURE IF EXISTS `yyb_add_audit_sig`;
DELIMITER $$
CREATE PROCEDURE `yyb_add_audit_sig`()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'row_sig'
  ) THEN
    ALTER TABLE `audit_logs` ADD COLUMN `row_sig` char(64) NOT NULL DEFAULT '' AFTER `row_hash`;
  END IF;
END$$
DELIMITER ;

CALL `yyb_add_audit_sig`();
DROP PROCEDURE IF EXISTS `yyb_add_audit_sig`;
