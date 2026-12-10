/* 医保合规（2026-11-30）
 * 定点机构的三件硬事：品种对码（贯标）、结算前合规校验（防拒付）、结算上报与日对账（防稽核）。
 * 表设计取向：
 * 1) insurance_catalog 是「品种↔医保码」的一对一映射，两条唯一键（品种唯一、码唯一）双向防串账。
 * 2) insurance_settlements 一收费单一行（uk_order），金额按合规扫描结果落库，不取前端传值。
 * 3) 上报留痕单独一张（insurance_report_logs），失败可查原因、可重报。 */

CREATE TABLE IF NOT EXISTS `insurance_catalog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` enum('reg','herb','drug','infusion','treat','exam','other') NOT NULL DEFAULT 'other' COMMENT '品种类型（与 charge_items.kind 对齐）',
  `ref_id` int(11) NOT NULL DEFAULT 0 COMMENT '本系统品种ID（drug_dict/procedure_dict）',
  `ins_code` varchar(30) NOT NULL COMMENT '医保编码（贯标码）',
  `ins_name` varchar(120) NOT NULL DEFAULT '' COMMENT '医保目录名称',
  `price_limit` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '目录限价（0=不限价）',
  `self_pay_ratio` decimal(6,4) NOT NULL DEFAULT '0.0000' COMMENT '自费比例（0.2=自费20%）',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_kind_ref` (`kind`,`ref_id`),
  UNIQUE KEY `uk_code` (`ins_code`),
  KEY `idx_kind` (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='医保目录对码（品种↔医保编码一对一）';

CREATE TABLE IF NOT EXISTS `insurance_settlements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `charge_order_id` int(11) NOT NULL COMMENT '收费单（一张单只能结算一次）',
  `patient_id` int(11) NOT NULL DEFAULT 0,
  `total` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '收费单总额',
  `insurance_pay` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '医保支付',
  `self_pay` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '个人自付',
  `status` enum('pending','settled','failed') NOT NULL DEFAULT 'pending',
  `settle_no` varchar(40) NOT NULL DEFAULT '' COMMENT '医保结算流水号（上报成功回填）',
  `reported_at` datetime DEFAULT NULL,
  `report_msg` varchar(255) NOT NULL DEFAULT '',
  `note` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order` (`charge_order_id`),
  KEY `idx_status_time` (`status`,`created_at`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='医保结算记录（一收费单一行）';

CREATE TABLE IF NOT EXISTS `insurance_report_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `settlement_id` int(11) NOT NULL,
  `ok` tinyint(1) NOT NULL DEFAULT 0,
  `msg` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_settle` (`settlement_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='医保上报留痕';
