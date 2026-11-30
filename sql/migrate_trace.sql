/* 药品追溯码采集（2026-11-30）
 * 合规要求：医保/药监检查时要能按批次拿出「码级」记录，证明这批药从哪来、发到谁手上。
 * 表设计取向：
 * 1) trace_codes 一码一行，code 唯一——重复采集在库层就被挡（业务层也拦一次，给操作员明确提示）。
 * 2) 上报状态与上报留痕分开（trace_reports），上报失败要能查原因、能重报。
 * 3) 不建「码库字典」：码本身不是主数据，它属于某一次采集（药品+批次+环节），
 *    单独建码表会和库存批次脱节。 */

CREATE TABLE IF NOT EXISTS `trace_codes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL COMMENT '追溯码（归一化后，大写去分隔符）',
  `drug_id` int(11) NOT NULL DEFAULT 0,
  `drug_name` varchar(100) NOT NULL DEFAULT '' COMMENT '药品名快照',
  `spec` varchar(100) NOT NULL DEFAULT '',
  `batch_no` varchar(40) NOT NULL DEFAULT '' COMMENT '批次号（对应 stock_batches.batch_no）',
  `source` enum('stock_in','dispense','charge','manual') NOT NULL DEFAULT 'manual' COMMENT '采集环节',
  `ref_type` varchar(20) NOT NULL DEFAULT '' COMMENT '关联单据类型',
  `ref_id` int(11) NOT NULL DEFAULT 0 COMMENT '关联单据ID',
  `patient_id` int(11) NOT NULL DEFAULT 0,
  `status` enum('collected','reported','failed') NOT NULL DEFAULT 'collected',
  `reported_at` datetime DEFAULT NULL,
  `report_msg` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_drug_batch` (`drug_id`,`batch_no`),
  KEY `idx_status_time` (`status`,`created_at`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='药品追溯码采集台账（一码一行，唯一）';

CREATE TABLE IF NOT EXISTS `trace_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `cnt` int(11) NOT NULL DEFAULT 0 COMMENT '本次上报条数',
  `ok_cnt` int(11) NOT NULL DEFAULT 0,
  `fail_cnt` int(11) NOT NULL DEFAULT 0,
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='追溯码上报留痕';
