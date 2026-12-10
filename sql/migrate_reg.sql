/* 卫健监管对接（2026-12-01）
 * 两块：
 * 1) 电子病历规范补强 —— 病历的「建立/记录/修改/使用/保存/管理」六要素里，原先只有
 *    「归档」留了哈希链，修改过程、签名、查看使用都没留痕，归档后还能被覆盖。这里补：
 *    · emr_records 增 kind/uname/note —— 每次保存草稿也进同一条哈希链（修改留痕），
 *      归档记录 kind='commit'，与草稿版本可区分；
 *    · emr_access_logs —— 谁在什么时候 看了/改了/签了/归档了/修订了 哪份病历，
 *      含被拒绝的那次（拒改也要留痕，否则事后只看到「改不动」不知道为什么）。
 * 2) 卫健监管上报 —— 批次台账 + 上报留痕 + 对账差异。
 *    指标口径不落配置表，写死在 lib/reg.php 里（监管口径是国家定的，诊所不能自定）。
 * 幂等：加列走 information_schema 判断（MySQL 5.7 无 ADD COLUMN IF NOT EXISTS），
 *       建表 IF NOT EXISTS，可重复执行。 */

SET @db := DATABASE();

/* ---------- emr_records 扩展 ---------- */
SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE emr_records ADD COLUMN kind ENUM(''draft'',''commit'') NOT NULL DEFAULT ''commit'' COMMENT ''版本类型：draft=草稿修改留痕，commit=归档''','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='emr_records' AND COLUMN_NAME='kind');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE emr_records ADD COLUMN uname VARCHAR(50) NOT NULL DEFAULT '''' COMMENT ''操作人账号（哈希链里存账号快照，账号改名不影响历史归属）''','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='emr_records' AND COLUMN_NAME='uname');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE emr_records ADD COLUMN note VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''本次版本说明（如：修订原因）''','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='emr_records' AND COLUMN_NAME='note');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE emr_records ADD COLUMN visit_id INT NOT NULL DEFAULT 0 COMMENT ''关联就诊（病历多按就诊归档，便于监管口径统计）''','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='emr_records' AND COLUMN_NAME='visit_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* ---------- 病历使用留痕 ---------- */
CREATE TABLE IF NOT EXISTS `emr_access_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL DEFAULT 0,
  `action` varchar(24) NOT NULL COMMENT 'view/print/export/verify/save/commit/sign/revoke/reopen/reject',
  `ok` tinyint(1) NOT NULL DEFAULT '1' COMMENT '0=动作被拒（如归档后仍想改）',
  `msg` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_case` (`case_id`,`id`),
  KEY `idx_time` (`created_at`),
  KEY `idx_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='病历使用留痕（查看/修改/签名/归档/修订）';

/* ---------- 卫健监管上报批次 ---------- */
CREATE TABLE IF NOT EXISTS `reg_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_no` varchar(32) NOT NULL,
  `from_date` date NOT NULL,
  `to_date` date NOT NULL,
  `days` int(11) NOT NULL DEFAULT 0 COMMENT '覆盖天数',
  `metrics_json` mediumtext NOT NULL COMMENT '上报指标快照（上报当时的数，事后不随库变化）',
  `total_json` mediumtext COMMENT '区间合计快照',
  `status` enum('pending','reported','failed') NOT NULL DEFAULT 'pending',
  `receipt_no` varchar(40) NOT NULL DEFAULT '' COMMENT '平台回执号',
  `report_msg` varchar(255) NOT NULL DEFAULT '',
  `reported_at` datetime DEFAULT NULL,
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_batch_no` (`batch_no`),
  UNIQUE KEY `uk_range` (`from_date`,`to_date`),
  KEY `idx_status` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卫健监管上报批次（同区间只允许一条，失败可重报）';

CREATE TABLE IF NOT EXISTS `reg_report_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `report_id` int(11) NOT NULL DEFAULT 0,
  `ok` tinyint(1) NOT NULL DEFAULT '0',
  `msg` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_report` (`report_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卫健监管上报留痕（失败也留，便于追问平台拒收原因）';
