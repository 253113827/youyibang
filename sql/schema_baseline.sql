/* 有医帮 - 数据库结构基线（从生产库 SHOW CREATE TABLE 导出）
 * 用途：新环境从零建库。既有库升级走 sql/migrate_*.sql，本文件不重复执行。
 * 生成方式：逐表 SHOW CREATE TABLE，DDL 改写为 CREATE TABLE IF NOT EXISTS 以保证可重复执行。
 * 注意：只有结构、无数据；初始标签等字典数据由 migrate_tags_family.sql 等迁移负责。 */

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

/* ---------- appointments ---------- */
CREATE TABLE IF NOT EXISTS `appointments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `gender` enum('男','女','未知') DEFAULT '未知',
  `age` varchar(10) DEFAULT '',
  `phone` varchar(20) NOT NULL,
  `id_card` varchar(20) DEFAULT '',
  `dept` varchar(30) DEFAULT '中医科',
  `doctor` varchar(30) DEFAULT '',
  `visit_date` date NOT NULL,
  `time_period` varchar(10) DEFAULT '上午',
  `time_slot` varchar(10) DEFAULT '',
  `queue_no` int(11) NOT NULL DEFAULT '0',
  `status` enum('pending','called','in_visit','done','cancelled','noshow') DEFAULT 'pending',
  `source` varchar(10) DEFAULT '网上',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `called_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `reg_fee` decimal(8,2) NOT NULL DEFAULT '10.00',
  `visit_id` int(11) DEFAULT NULL COMMENT '关联就诊ID（appt_walkin 接诊后写回，供「完成」走 finish_visit）',
  `call_cnt` int(11) NOT NULL DEFAULT '0',
  `noshow_cnt` int(11) NOT NULL DEFAULT '0',
  `requeue_cnt` int(11) NOT NULL DEFAULT '0',
  `noshow_at` datetime DEFAULT NULL,
  `priority` tinyint(4) NOT NULL DEFAULT '0',
  `queue_note` varchar(120) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_date` (`visit_date`),
  KEY `idx_phone` (`phone`),
  KEY `idx_status` (`status`),
  KEY `idx_queue` (`visit_date`,`status`,`priority`,`queue_no`)
) ENGINE=InnoDB AUTO_INCREMENT=76 DEFAULT CHARSET=utf8mb4;

/* ---------- appt_settings ---------- */
CREATE TABLE IF NOT EXISTS `appt_settings` (
  `k` varchar(30) NOT NULL,
  `v` varchar(1000) DEFAULT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

/* ---------- audit_logs ---------- */
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) NOT NULL DEFAULT '0',
  `username` varchar(50) NOT NULL DEFAULT '',
  `role` varchar(20) NOT NULL DEFAULT '',
  `action` varchar(40) NOT NULL,
  `target_type` varchar(30) NOT NULL DEFAULT '',
  `target_id` varchar(40) NOT NULL DEFAULT '',
  `visit_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL DEFAULT '0',
  `summary` varchar(255) NOT NULL DEFAULT '',
  `before_json` mediumtext,
  `after_json` mediumtext,
  `diff_json` mediumtext,
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_uid` (`uid`,`created_at`),
  KEY `idx_action` (`action`),
  KEY `idx_target` (`target_type`,`target_id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB AUTO_INCREMENT=54 DEFAULT CHARSET=utf8mb4;

/* ---------- cases ---------- */
CREATE TABLE IF NOT EXISTS `cases` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL DEFAULT '1',
  `patient_name` varchar(50) NOT NULL,
  `gender` enum('男','女','未知') DEFAULT '未知',
  `age` varchar(10) DEFAULT '',
  `chief_complaint` varchar(500) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `is_deleted` tinyint(1) DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4;

/* ---------- cashier_days ---------- */
CREATE TABLE IF NOT EXISTS `cashier_days` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `day` date NOT NULL,
  `orders_cnt` int(11) NOT NULL DEFAULT '0',
  `amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `refund_cnt` int(11) NOT NULL DEFAULT '0',
  `refund_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `by_method` json DEFAULT NULL,
  `operator` varchar(40) DEFAULT '',
  `closed_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_day` (`day`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4;

/* ---------- charge_items ---------- */
CREATE TABLE IF NOT EXISTS `charge_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `kind` enum('reg','herb','drug','infusion','treat','exam','other') NOT NULL DEFAULT 'other',
  `ref_id` int(11) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `spec` varchar(120) DEFAULT '',
  `qty` decimal(10,2) NOT NULL DEFAULT '1.00',
  `unit_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '单价，保留 4 位以匹配饮片计价口径',
  `amount` decimal(10,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=61 DEFAULT CHARSET=utf8mb4;

/* ---------- charge_orders ---------- */
CREATE TABLE IF NOT EXISTS `charge_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_no` varchar(24) NOT NULL,
  `visit_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT '0.00',
  `paid` decimal(10,2) NOT NULL DEFAULT '0.00',
  `change_amt` decimal(10,2) NOT NULL DEFAULT '0.00',
  `status` enum('pending','paid','refunded','void') NOT NULL DEFAULT 'pending',
  `pay_method` enum('cash','wechat','alipay','card','insurance','other') DEFAULT NULL,
  `operator` varchar(40) DEFAULT '',
  `paid_at` datetime DEFAULT NULL,
  `refund_at` datetime DEFAULT NULL,
  `refund_reason` varchar(200) DEFAULT '',
  `remark` varchar(200) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_status_time` (`status`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4;

/* ---------- diag_dict ---------- */
CREATE TABLE IF NOT EXISTS `diag_dict` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `zd_code` varchar(50) NOT NULL,
  `name` varchar(200) DEFAULT '' COMMENT '西医病名',
  `name_tcm` varchar(200) DEFAULT '' COMMENT '中医病名',
  `icd_code` varchar(50) DEFAULT '',
  `category` varchar(20) DEFAULT '' COMMENT 'WM/TCM',
  PRIMARY KEY (`id`),
  KEY `name` (`name`),
  KEY `name_tcm` (`name_tcm`),
  KEY `zd_code` (`zd_code`)
) ENGINE=InnoDB AUTO_INCREMENT=36203 DEFAULT CHARSET=utf8mb4 COMMENT='诊断字典（来源 OpenHIS xt_zd, GPL-3.0）';

/* ---------- dispense_items ---------- */
CREATE TABLE IF NOT EXISTS `dispense_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `prescription_id` int(11) DEFAULT NULL,
  `drug_id` int(11) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `spec` varchar(120) DEFAULT '',
  `qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `unit` varchar(20) DEFAULT '',
  `returned_qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `batch_json` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4;

/* ---------- dispense_orders ---------- */
CREATE TABLE IF NOT EXISTS `dispense_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `charge_order_id` int(11) DEFAULT NULL,
  `status` enum('pending','issued','returned') NOT NULL DEFAULT 'pending',
  `operator` varchar(40) DEFAULT '',
  `issued_at` datetime DEFAULT NULL,
  `returned_at` datetime DEFAULT NULL,
  `return_reason` varchar(200) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_status_time` (`status`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4;

/* ---------- drug_dict ---------- */
CREATE TABLE IF NOT EXISTS `drug_dict` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `spec` varchar(100) DEFAULT '',
  `manufacturer` varchar(100) DEFAULT '',
  `type` enum('western','chinese') NOT NULL DEFAULT 'western',
  `unit` varchar(20) DEFAULT '',
  `default_usage` varchar(100) DEFAULT '口服',
  `default_freq` varchar(20) DEFAULT 'qd',
  `price` decimal(8,2) NOT NULL DEFAULT '0.00',
  `stock` decimal(10,2) NOT NULL DEFAULT '0.00',
  `min_stock` decimal(10,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`id`),
  KEY `name` (`name`),
  KEY `idx_stock` (`stock`)
) ENGINE=InnoDB AUTO_INCREMENT=52 DEFAULT CHARSET=utf8mb4;

/* ---------- emr_records ---------- */
CREATE TABLE IF NOT EXISTS `emr_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL,
  `visit_id` int(11) NOT NULL DEFAULT '0' COMMENT '关联就诊（便于按监管口径统计）',
  `uid` int(11) NOT NULL,
  `uname` varchar(50) NOT NULL DEFAULT '' COMMENT '操作人账号快照',
  `content_md` longtext NOT NULL,
  `content_hash` char(64) NOT NULL COMMENT 'SHA256(content_md|prev_hash)',
  `prev_hash` char(64) NOT NULL COMMENT '上一条 hash，首条为 EMR_SEED 种子',
  `kind` enum('draft','commit') NOT NULL DEFAULT 'commit' COMMENT 'draft=草稿修改留痕，commit=归档',
  `note` varchar(255) NOT NULL DEFAULT '' COMMENT '本次版本说明',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `case_id` (`case_id`,`id`),
  KEY `idx_kind` (`kind`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4;
-- ---------- emr_access_logs ----------
CREATE TABLE IF NOT EXISTS `emr_access_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL DEFAULT '0',
  `action` varchar(24) NOT NULL COMMENT 'view/print/export/verify/save/commit/sign/revoke/reopen/reject',
  `ok` tinyint(1) NOT NULL DEFAULT '1' COMMENT '0=动作被拒',
  `msg` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_case` (`case_id`,`id`),
  KEY `idx_time` (`created_at`),
  KEY `idx_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='病历使用留痕（查看/修改/签名/归档/修订）';

-- ---------- reg_reports ----------
CREATE TABLE IF NOT EXISTS `reg_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_no` varchar(32) NOT NULL,
  `from_date` date NOT NULL,
  `to_date` date NOT NULL,
  `days` int(11) NOT NULL DEFAULT '0',
  `metrics_json` mediumtext NOT NULL COMMENT '上报指标快照',
  `total_json` mediumtext COMMENT '区间合计快照',
  `status` enum('pending','reported','failed') NOT NULL DEFAULT 'pending',
  `receipt_no` varchar(40) NOT NULL DEFAULT '' COMMENT '平台回执号',
  `report_msg` varchar(255) NOT NULL DEFAULT '',
  `reported_at` datetime DEFAULT NULL,
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_batch_no` (`batch_no`),
  UNIQUE KEY `uk_range` (`from_date`,`to_date`),
  KEY `idx_status` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卫健监管上报批次';

-- ---------- reg_report_logs ----------
CREATE TABLE IF NOT EXISTS `reg_report_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `report_id` int(11) NOT NULL DEFAULT '0',
  `ok` tinyint(1) NOT NULL DEFAULT '0',
  `msg` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_report` (`report_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卫健监管上报留痕';

-- ---------- drug_kb（药品说明书知识库）----------
CREATE TABLE IF NOT EXISTS `drug_kb` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL COMMENT '药品名',
  `spec` varchar(80) NOT NULL DEFAULT '—' COMMENT '规格（说明书按规格写）',
  `category` enum('western','patent','herb','other') NOT NULL DEFAULT 'western' COMMENT '西药/中成药/饮片/其他',
  `manufacturer` varchar(80) NOT NULL DEFAULT '',
  `indications` text NOT NULL COMMENT '适应症/功能主治',
  `dosage` text,
  `contraindications` text COMMENT '禁忌',
  `adverse` text COMMENT '不良反应',
  `interactions` text COMMENT '药物相互作用',
  `precautions` text COMMENT '注意事项',
  `storage` varchar(255) NOT NULL DEFAULT '' COMMENT '贮藏',
  `source` varchar(120) NOT NULL DEFAULT '' COMMENT '来源（说明书/药监局/厂商）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name_spec` (`name`,`spec`),
  KEY `idx_cat` (`category`,`active`),
  KEY `idx_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='药品说明书知识库';

-- ---------- clinics（连锁门店档案）----------
CREATE TABLE IF NOT EXISTS `clinics` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL COMMENT '门店编码（监管上报与对账用，唯一）',
  `name` varchar(80) NOT NULL COMMENT '门店全称',
  `short_name` varchar(30) NOT NULL DEFAULT '' COMMENT '简称（导航/单据抬头用）',
  `kind` enum('direct','franchise') NOT NULL DEFAULT 'direct' COMMENT '直营/加盟',
  `license_no` varchar(50) NOT NULL DEFAULT '' COMMENT '医疗机构执业许可证号',
  `org_code` varchar(40) NOT NULL DEFAULT '' COMMENT '医保/监管机构代码',
  `address` varchar(200) NOT NULL DEFAULT '',
  `phone` varchar(30) NOT NULL DEFAULT '',
  `manager` varchar(50) NOT NULL DEFAULT '' COMMENT '负责人',
  `open_date` date DEFAULT NULL COMMENT '开业日期',
  `status` enum('active','suspended','closed') NOT NULL DEFAULT 'active' COMMENT '营业/停业/关店',
  `note` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='连锁门店档案';


/* ---------- followup_logs ---------- */
CREATE TABLE IF NOT EXISTS `followup_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `task_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL,
  `method` varchar(20) NOT NULL DEFAULT '电话' COMMENT '电话/微信/短信/到店/其他',
  `result` varchar(20) NOT NULL DEFAULT '' COMMENT '已联系/未接/空号/已预约/已到诊/拒绝/其他',
  `note` varchar(500) NOT NULL DEFAULT '',
  `next_date` date DEFAULT NULL COMMENT '约定下次联系或就诊日期',
  `auto` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否系统自动写入（到诊闭环）',
  `uid` int(11) NOT NULL DEFAULT '0',
  `username` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tid` (`task_id`),
  KEY `idx_pid` (`patient_id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4;

/* ---------- followup_scans ---------- */
CREATE TABLE IF NOT EXISTS `followup_scans` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch` varchar(20) NOT NULL,
  `uid` int(11) NOT NULL DEFAULT '0',
  `username` varchar(50) NOT NULL DEFAULT '',
  `created_cnt` int(11) NOT NULL DEFAULT '0',
  `skipped_cnt` int(11) NOT NULL DEFAULT '0',
  `layer_json` text,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_batch` (`batch`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4;

/* ---------- followup_tasks ---------- */
CREATE TABLE IF NOT EXISTS `followup_tasks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `kind` varchar(20) NOT NULL COMMENT '分层类型 lost/risk/due/chronic/no_return/vip_lost',
  `reason` varchar(200) NOT NULL DEFAULT '' COMMENT '触发原因（自动生成时写明依据）',
  `due_date` date DEFAULT NULL COMMENT '应随访日期',
  `status` varchar(20) NOT NULL DEFAULT 'pending' COMMENT 'pending/contacted/booked/arrived/lost/closed',
  `assignee_uid` int(11) NOT NULL DEFAULT '0',
  `batch` varchar(20) NOT NULL DEFAULT '',
  `open_key` varchar(40) DEFAULT NULL COMMENT '未关闭任务的去重键 pid-kind',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_open` (`open_key`),
  KEY `idx_status` (`status`),
  KEY `idx_pid` (`patient_id`),
  KEY `idx_kind` (`kind`),
  KEY `idx_due` (`due_date`)
) ENGINE=InnoDB AUTO_INCREMENT=1126 DEFAULT CHARSET=utf8mb4;

/* ---------- herb_prices ---------- */
CREATE TABLE IF NOT EXISTS `herb_prices` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `supplier` varchar(50) NOT NULL DEFAULT '',
  `name` varchar(100) NOT NULL,
  `price` decimal(10,4) DEFAULT '0.0000',
  `unit` varchar(10) DEFAULT '克',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_supplier_name` (`supplier`,`name`),
  KEY `idx_name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=19438 DEFAULT CHARSET=utf8mb4;

/* ---------- images ---------- */
CREATE TABLE IF NOT EXISTS `images` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL,
  `path` varchar(255) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT '其他',
  `ai_result` text,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `case_id` (`case_id`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4;

/* ---------- import_batches ---------- */
CREATE TABLE IF NOT EXISTS `import_batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `filename` varchar(255) NOT NULL,
  `file_sha` varchar(64) DEFAULT NULL,
  `file_size` int(11) DEFAULT NULL,
  `sheet` varchar(120) DEFAULT NULL,
  `headers_json` json DEFAULT NULL,
  `mapping_json` json DEFAULT NULL,
  `rows_total` int(11) DEFAULT '0',
  `rows_new` int(11) DEFAULT '0',
  `rows_dup` int(11) DEFAULT '0',
  `rows_invalid` int(11) DEFAULT '0',
  `rows_extra` int(11) DEFAULT '0',
  `fee_new` decimal(14,2) DEFAULT '0.00',
  `new_patients` int(11) DEFAULT '0',
  `status` varchar(20) DEFAULT 'done',
  `note` text,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `finished_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sha` (`file_sha`),
  KEY `idx_time` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4;

/* ---------- import_rows ---------- */
CREATE TABLE IF NOT EXISTS `import_rows` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `batch_id` int(11) NOT NULL,
  `row_no` int(11) DEFAULT NULL,
  `fingerprint` varchar(64) DEFAULT NULL,
  `status` varchar(16) DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `patient_id` int(11) DEFAULT NULL,
  `visit_id` int(11) DEFAULT NULL,
  `raw_json` json DEFAULT NULL,
  `extra_json` json DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batch` (`batch_id`),
  KEY `idx_fp` (`fingerprint`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=6473 DEFAULT CHARSET=utf8mb4;

/* ---------- messages ---------- */
CREATE TABLE IF NOT EXISTS `messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL,
  `role` enum('system','assistant','user') NOT NULL,
  `content` text NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `case_id` (`case_id`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=47 DEFAULT CHARSET=utf8mb4;

/* ---------- opd_records ---------- */
CREATE TABLE IF NOT EXISTS `opd_records` (
  `visit_id` int(11) NOT NULL,
  `chief_complaint` text,
  `present_illness` text,
  `allergy_history` text,
  `physical_exam` text,
  `inspection` text COMMENT '望诊:face/tongue_body/tongue_coat JSON',
  `diagnosis` text,
  `auxiliary_exam` json DEFAULT NULL,
  `treatments` json DEFAULT NULL,
  `notes` text,
  `tcm_checklist` json DEFAULT NULL COMMENT '中医四诊勾选（问诊/舌象/面色/脉象）',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `dental_chart` json DEFAULT NULL,
  PRIMARY KEY (`visit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ---------- opd_templates ---------- */
CREATE TABLE IF NOT EXISTS `opd_templates` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doctor_id` int(11) NOT NULL DEFAULT '1',
  `name` varchar(80) NOT NULL,
  `category` varchar(40) NOT NULL DEFAULT '',
  `chief_complaint` text,
  `present_illness` text,
  `physical_exam` text,
  `inspection` mediumtext,
  `diagnosis` text,
  `notes` text,
  `rx_items` mediumtext,
  `aux` mediumtext,
  `treatments` mediumtext,
  `use_cnt` int(11) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_doc_cat` (`doctor_id`,`category`),
  KEY `idx_name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4;

/* ---------- patient_family ---------- */
CREATE TABLE IF NOT EXISTS `patient_family` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `member_id` int(11) NOT NULL,
  `relation` varchar(20) NOT NULL DEFAULT '其他',
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `note` varchar(100) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_fam` (`patient_id`,`member_id`),
  KEY `idx_fam_pid` (`patient_id`),
  KEY `idx_fam_mid` (`member_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4;

/* ---------- patient_tag_links ---------- */
CREATE TABLE IF NOT EXISTS `patient_tag_links` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `tag_id` int(11) NOT NULL,
  `uid` int(11) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pt` (`patient_id`,`tag_id`),
  KEY `idx_pt_tag` (`tag_id`),
  KEY `idx_pt_pid` (`patient_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4;

/* ---------- patient_tags ---------- */
CREATE TABLE IF NOT EXISTS `patient_tags` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(30) NOT NULL,
  `category` varchar(20) NOT NULL DEFAULT '自定义',
  `color` varchar(20) NOT NULL DEFAULT '',
  `note` varchar(120) NOT NULL DEFAULT '',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tag_name` (`name`),
  KEY `idx_tag_cat` (`category`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4;

/* ---------- patients ---------- */
CREATE TABLE IF NOT EXISTS `patients` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `gender` enum('男','女','未知') DEFAULT '未知',
  `age` varchar(10) DEFAULT '',
  `birthdate` date DEFAULT NULL,
  `phone` varchar(20) DEFAULT '',
  `id_card` varchar(20) DEFAULT NULL,
  `address` varchar(200) DEFAULT NULL,
  `archive_no` varchar(30) DEFAULT '',
  `allergy` varchar(500) DEFAULT '',
  `note` varchar(500) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `is_deleted` tinyint(1) DEFAULT '0',
  `occupation` varchar(50) DEFAULT NULL COMMENT '职业',
  `marital` enum('未婚','已婚','离异','丧偶','未知') DEFAULT '未知' COMMENT '婚育状况',
  `contact_name` varchar(50) DEFAULT NULL COMMENT '紧急联系人',
  `contact_phone` varchar(20) DEFAULT NULL COMMENT '联系人电话',
  `height` decimal(5,1) DEFAULT NULL COMMENT '身高cm',
  `weight` decimal(5,1) DEFAULT NULL COMMENT '体重kg',
  `blood_pressure` varchar(20) DEFAULT NULL COMMENT '血压',
  `past_history` varchar(1000) DEFAULT NULL COMMENT '既往史',
  `family_history` varchar(1000) DEFAULT NULL COMMENT '家族史',
  `source` varchar(50) DEFAULT NULL COMMENT '来源渠道',
  `tags` varchar(200) DEFAULT NULL COMMENT '标签',
  `clinic_id` int(11) NOT NULL DEFAULT '0' COMMENT '建档门店',
  `member_level` varchar(20) DEFAULT '普通' COMMENT '会员等级',
  `member_card` varchar(30) DEFAULT NULL COMMENT '会员卡号',
  `first_visit_at` datetime DEFAULT NULL COMMENT '首次就诊',
  `last_visit_at` datetime DEFAULT NULL COMMENT '末次就诊',
  `birthdate_est` tinyint(1) DEFAULT '0' COMMENT '出生日期是否为推算值',
  `py_abbr` varchar(32) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `name` (`name`),
  KEY `idx_py_abbr` (`py_abbr`)
) ENGINE=InnoDB AUTO_INCREMENT=428 DEFAULT CHARSET=utf8mb4;

/* ---------- prescriptions ---------- */
CREATE TABLE IF NOT EXISTS `prescriptions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL,
  `type` enum('western','chinese','infusion','external') NOT NULL DEFAULT 'western',
  `items` json DEFAULT NULL,
  `doses` int(11) DEFAULT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT '0.00',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `visit_id` (`visit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=57 DEFAULT CHARSET=utf8mb4;

/* ---------- procedure_dict ---------- */
CREATE TABLE IF NOT EXISTS `procedure_dict` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `type` enum('exam','treat','material') NOT NULL DEFAULT 'exam',
  `price` decimal(8,2) NOT NULL DEFAULT '0.00',
  `duration_min` int(11) NOT NULL DEFAULT 30 COMMENT '单次占用时长（分钟），理疗排期用',
  `course_times` int(11) NOT NULL DEFAULT 1 COMMENT '默认疗程次数',
  `therapy` tinyint(1) NOT NULL DEFAULT 0 COMMENT '是否可开理疗执行单',
  PRIMARY KEY (`id`),
  KEY `name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4;

/* ---------- records ---------- */
CREATE TABLE IF NOT EXISTS `records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL,
  `content_md` longtext,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `is_signed` tinyint(4) NOT NULL DEFAULT '0',
  `archived` tinyint(4) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `case_id` (`case_id`)
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4;

/* ---------- rx_rules ---------- */
CREATE TABLE IF NOT EXISTS `rx_rules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(48) NOT NULL,
  `kind` enum('pair','limit','pregnancy','special') NOT NULL,
  `level` enum('block','warn') NOT NULL DEFAULT 'warn',
  `title` varchar(120) NOT NULL,
  `terms_a` text NOT NULL,
  `terms_b` text,
  `max_dose` decimal(10,2) DEFAULT NULL,
  `dose_unit` varchar(10) NOT NULL DEFAULT 'g',
  `cond_json` varchar(255) DEFAULT NULL,
  `note` text,
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_kind` (`kind`,`active`)
) ENGINE=InnoDB AUTO_INCREMENT=33 DEFAULT CHARSET=utf8mb4;

/* ---------- rx_templates ---------- */
CREATE TABLE IF NOT EXISTS `rx_templates` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `doctor_id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `items` json DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `doctor_id` (`doctor_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4;

/* ---------- signatures ---------- */
CREATE TABLE IF NOT EXISTS `signatures` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL,
  `uid` int(11) NOT NULL,
  `signer_name` varchar(50) NOT NULL,
  `sign_path` varchar(255) NOT NULL,
  `snapshot_json` text COMMENT '签名时校验结果快照(errors/warnings)',
  `content_hash` char(64) NOT NULL COMMENT 'SHA256(病历全文|时间戳|uid)',
  `signed_at` datetime NOT NULL,
  `revoked` tinyint(4) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `case_id` (`case_id`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4;

/* ---------- stock_batches ---------- */
CREATE TABLE IF NOT EXISTS `stock_batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `drug_id` int(11) NOT NULL,
  `batch_no` varchar(40) NOT NULL DEFAULT '',
  `supplier` varchar(60) DEFAULT '',
  `qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `remain` decimal(10,2) NOT NULL DEFAULT '0.00',
  `cost_price` decimal(10,4) NOT NULL DEFAULT '0.0000',
  `expire_date` date DEFAULT NULL,
  `in_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `operator` varchar(40) DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_drug_remain` (`drug_id`,`remain`),
  KEY `idx_expire` (`expire_date`)
) ENGINE=InnoDB AUTO_INCREMENT=68 DEFAULT CHARSET=utf8mb4;

/* ---------- stock_moves ---------- */
CREATE TABLE IF NOT EXISTS `stock_moves` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `drug_id` int(11) NOT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `type` enum('in','dispense','dispense_return','use','loss','adjust','return_supplier') NOT NULL,
  `qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `before_stock` decimal(10,2) NOT NULL DEFAULT '0.00',
  `after_stock` decimal(10,2) NOT NULL DEFAULT '0.00',
  `ref_type` varchar(20) DEFAULT '',
  `ref_id` int(11) DEFAULT NULL,
  `note` varchar(200) DEFAULT '',
  `operator` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_drug_time` (`drug_id`,`created_at`),
  KEY `idx_ref` (`ref_type`,`ref_id`),
  KEY `idx_type_time` (`type`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=82 DEFAULT CHARSET=utf8mb4;

/* ---------- users ---------- */
CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `password_changed_at` datetime DEFAULT NULL COMMENT '最近一次改密时间（口令有效期判定）',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `role` enum('admin','doctor','cashier','pharmacy','assistant') NOT NULL DEFAULT 'doctor',
  `real_name` varchar(50) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `last_login_at` datetime DEFAULT NULL,
  `session_ver` int(11) NOT NULL DEFAULT '0' COMMENT '会话版本号，递增即踢掉既有会话',
  `clinic_id` int(11) NOT NULL DEFAULT '0' COMMENT '归属门店（0=未归属）',
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4;

/* ---------- visit_images ---------- */
CREATE TABLE IF NOT EXISTS `visit_images` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL,
  `path` varchar(255) NOT NULL,
  `type` varchar(20) DEFAULT '化验单',
  `ai_result` text,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vid` (`visit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4;

/* ---------- visit_recordings ---------- */
CREATE TABLE IF NOT EXISTS `visit_recordings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `duration_sec` int(11) DEFAULT '0',
  `transcript` mediumtext,
  `segments` mediumtext,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visit` (`visit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=33 DEFAULT CHARSET=utf8mb4;

/* ---------- visits ---------- */
CREATE TABLE IF NOT EXISTS `visits` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `case_id` int(11) DEFAULT NULL,
  `doctor_id` int(11) NOT NULL DEFAULT '1',
  `status` enum('waiting','in_visit','done') NOT NULL DEFAULT 'waiting',
  `reg_fee` decimal(8,2) NOT NULL DEFAULT '0.00',
  `registered_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `finished_at` datetime DEFAULT NULL,
  `visit_type` enum('初诊','复诊','未知') DEFAULT '未知' COMMENT '初复诊',
  `herb_fee` decimal(8,2) DEFAULT '0.00' COMMENT '草药费',
  `treat_fee` decimal(8,2) DEFAULT '0.00' COMMENT '治疗费',
  `drug_fee` decimal(8,2) DEFAULT '0.00' COMMENT '西成药费',
  `total_fee` decimal(8,2) DEFAULT '0.00' COMMENT '费用合计',
  `clinic_name` varchar(80) DEFAULT NULL COMMENT '门店',
  `clinic_id` int(11) DEFAULT NULL COMMENT '门店ID',
  `source` varchar(20) DEFAULT 'opd' COMMENT '数据来源 opd/his',
  `extra_json` json DEFAULT NULL,
  `pay_status` enum('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid',
  PRIMARY KEY (`id`),
  KEY `doctor_id` (`doctor_id`,`status`,`registered_at`),
  KEY `idx_patient_date` (`patient_id`,`registered_at`),
  KEY `idx_source` (`source`),
  KEY `idx_pay_status` (`pay_status`,`registered_at`)
) ENGINE=InnoDB AUTO_INCREMENT=6531 DEFAULT CHARSET=utf8mb4;

-- ---------- decoction_orders ----------
CREATE TABLE IF NOT EXISTS `decoction_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL COMMENT '来源就诊',
  `patient_id` int(11) NOT NULL,
  `rx_id` int(11) DEFAULT NULL COMMENT '饮片处方ID',
  `packs` int(11) NOT NULL DEFAULT '1' COMMENT '付数',
  `method` varchar(60) DEFAULT '' COMMENT '煎法说明（先煎/后下/包煎等）',
  `urgency` enum('normal','urgent') NOT NULL DEFAULT 'normal' COMMENT '普通/加急',
  `status` enum('pending','soaking','decocting','packing','ready','shipped','done','cancelled') NOT NULL DEFAULT 'pending',
  `fee` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '代煎费',
  `express_required` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=需快递 0=自取',
  `receiver` varchar(40) DEFAULT '' COMMENT '收件人',
  `receiver_phone` varchar(20) DEFAULT '',
  `address` varchar(255) DEFAULT '',
  `express_co` varchar(40) DEFAULT '' COMMENT '快递公司',
  `express_no` varchar(40) DEFAULT '' COMMENT '快递单号',
  `remark` varchar(500) DEFAULT '',
  `cancel_reason` varchar(200) DEFAULT '' COMMENT '作废原因',
  `created_uid` int(11) DEFAULT '0',
  `created_username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `ready_at` datetime DEFAULT NULL,
  `shipped_at` datetime DEFAULT NULL,
  `done_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_visit` (`visit_id`),
  KEY `idx_status` (`status`),
  KEY `idx_express` (`express_required`,`status`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- decoction_logs ----------
CREATE TABLE IF NOT EXISTS `decoction_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `action` varchar(30) NOT NULL,
  `from_status` varchar(20) DEFAULT NULL,
  `to_status` varchar(20) DEFAULT NULL,
  `note` varchar(500) DEFAULT '',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- member_cards ----------
CREATE TABLE IF NOT EXISTS `member_cards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `card_no` varchar(24) NOT NULL,
  `level` enum('normal','silver','gold','diamond') NOT NULL DEFAULT 'normal',
  `balance` decimal(12,2) NOT NULL DEFAULT '0.00',
  `points` int(11) NOT NULL DEFAULT '0',
  `total_recharge` decimal(12,2) NOT NULL DEFAULT '0.00',
  `total_consume` decimal(12,2) NOT NULL DEFAULT '0.00',
  `status` enum('active','frozen','closed') NOT NULL DEFAULT 'active',
  `opened_at` datetime DEFAULT NULL,
  `remark` varchar(200) DEFAULT '',
  `created_uid` int(11) DEFAULT '0',
  `created_username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_patient` (`patient_id`),
  UNIQUE KEY `uk_cardno` (`card_no`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- member_logs ----------
CREATE TABLE IF NOT EXISTS `member_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `card_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `kind` enum('open','recharge','consume','points_earn','points_redeem','adjust','freeze','unfreeze','close') NOT NULL,
  `amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `points_delta` int(11) NOT NULL DEFAULT '0',
  `balance_after` decimal(12,2) NOT NULL DEFAULT '0.00',
  `points_after` int(11) NOT NULL DEFAULT '0',
  `method` varchar(20) DEFAULT '',
  `ref` varchar(40) DEFAULT '',
  `note` varchar(500) DEFAULT '',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_card` (`card_id`,`created_at`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_kind_time` (`kind`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- therapy_appointments ----------
CREATE TABLE IF NOT EXISTS `therapy_appointments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `procedure_id` int(11) NOT NULL DEFAULT 0,
  `procedure_name` varchar(100) NOT NULL COMMENT '项目名快照（项目改名不影响历史预约）',
  `duration_min` int(11) NOT NULL DEFAULT 30,
  `appt_date` date NOT NULL,
  `appt_time` time NOT NULL,
  `end_time` time NOT NULL COMMENT '按项目时长自动算出的结束时间，用于排期冲突检测',
  `therapist` varchar(50) NOT NULL DEFAULT '' COMMENT '执行人（护士/理疗师姓名，不强制绑定账号）',
  `status` enum('booked','arrived','in_progress','done','no_show','cancelled') NOT NULL DEFAULT 'booked',
  `order_id` int(11) NOT NULL DEFAULT 0 COMMENT '关联执行单（划扣时回填）',
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_by` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_date` (`appt_date`,`status`),
  KEY `idx_therapist` (`appt_date`,`therapist`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='理疗预约（按项目时长排期，与门诊叫号分开）';

-- ---------- therapy_orders ----------
CREATE TABLE IF NOT EXISTS `therapy_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `procedure_id` int(11) NOT NULL DEFAULT 0,
  `procedure_name` varchar(100) NOT NULL,
  `total_times` int(11) NOT NULL DEFAULT 1,
  `used_times` int(11) NOT NULL DEFAULT 0,
  `valid_until` date DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '开单金额（疗程收费快照）',
  `status` enum('active','used','expired','void') NOT NULL DEFAULT 'active',
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_by` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient` (`patient_id`,`status`),
  KEY `idx_proc` (`procedure_id`),
  KEY `idx_valid` (`valid_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='理疗执行单（疗程卡：总次数/已用次数）';

-- ---------- therapy_logs ----------
CREATE TABLE IF NOT EXISTS `therapy_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL DEFAULT 0,
  `appt_id` int(11) NOT NULL DEFAULT 0,
  `action` enum('create','execute','revoke','void','expire') NOT NULL,
  `seq` int(11) NOT NULL DEFAULT 0 COMMENT '第几次执行（撤销后序号不复用，留空号）',
  `used_after` int(11) NOT NULL DEFAULT 0 COMMENT '本次动作后的已用次数，可逐笔复算',
  `therapist` varchar(50) NOT NULL DEFAULT '',
  `note` varchar(255) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`,`id`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='理疗执行留痕（划扣/撤销/作废，逐笔可复算）';

-- ---------- trace_codes ----------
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

-- ---------- trace_reports ----------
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

-- ---------- insurance_catalog ----------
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

-- ---------- insurance_settlements ----------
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

-- ---------- insurance_report_logs ----------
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
-- ---------- rx_check_logs ----------
CREATE TABLE IF NOT EXISTS `rx_check_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL DEFAULT 0,
  `patient_id` int(11) NOT NULL DEFAULT 0,
  `items_cnt` int(11) NOT NULL DEFAULT 0 COMMENT '本次审核的药材味数',
  `stop_cnt` int(11) NOT NULL DEFAULT 0 COMMENT '必须看一眼的项数（禁忌/超量/过敏/缺量）',
  `warn_cnt` int(11) NOT NULL DEFAULT 0 COMMENT '提示项数（煎法/妊娠/重复/单位/儿童）',
  `detail` text COMMENT 'stop 项明细（JSON）',
  `uid` int(11) NOT NULL DEFAULT 0,
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='处方审核留痕（规则命中明细）';


-- ---------- member_packages ----------
CREATE TABLE IF NOT EXISTS `member_packages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `items` varchar(500) DEFAULT '',
  `times` int(11) NOT NULL DEFAULT '1',
  `valid_days` int(11) NOT NULL DEFAULT '365',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_active` (`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- member_package_orders ----------
CREATE TABLE IF NOT EXISTS `member_package_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `package_id` int(11) NOT NULL,
  `name` varchar(80) NOT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `times_total` int(11) NOT NULL DEFAULT '1',
  `times_used` int(11) NOT NULL DEFAULT '0',
  `valid_until` date DEFAULT NULL,
  `status` enum('active','used','expired','refunded') NOT NULL DEFAULT 'active',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient` (`patient_id`,`status`),
  KEY `idx_pkg` (`package_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- webhook_subs ----------
CREATE TABLE IF NOT EXISTS `webhook_subs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `event` varchar(40) NOT NULL COMMENT '事件名（* 表示全部）',
  `url` varchar(255) NOT NULL COMMENT '回调地址',
  `secret` varchar(64) NOT NULL DEFAULT '' COMMENT '签名密钥（HMAC-SHA256）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `note` varchar(120) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_event` (`event`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- webhook_deliveries ----------
CREATE TABLE IF NOT EXISTS `webhook_deliveries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `sub_id` int(11) NOT NULL DEFAULT '0',
  `event` varchar(40) NOT NULL DEFAULT '',
  `payload` text NOT NULL,
  `status` enum('pending','retry','ok','failed') NOT NULL DEFAULT 'pending',
  `http_code` int(11) NOT NULL DEFAULT '0',
  `resp` varchar(500) NOT NULL DEFAULT '',
  `attempts` int(11) NOT NULL DEFAULT '0',
  `next_retry_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `delivered_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`,`next_retry_at`),
  KEY `idx_sub` (`sub_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- api_keys ----------
CREATE TABLE IF NOT EXISTS `api_keys` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL DEFAULT '',
  `prefix` varchar(12) NOT NULL COMMENT '密钥前缀（明文可见，用于定位）',
  `secret_hash` varchar(64) NOT NULL COMMENT 'sha256(secret)，明文不落库',
  `scopes` varchar(120) NOT NULL DEFAULT '' COMMENT '访问范围（逗号分隔）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `call_cnt` int(11) NOT NULL DEFAULT '0',
  `last_used_at` datetime DEFAULT NULL,
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_prefix` (`prefix`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- daily_reports ----------
CREATE TABLE IF NOT EXISTS `daily_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL COMMENT '日报所属日期（每天一份）',
  `payload` mediumtext NOT NULL COMMENT '生成时刻的完整日报数据（JSON）',
  `text` text NOT NULL COMMENT '纯文本摘要（推送正文）',
  `pushed_at` datetime DEFAULT NULL COMMENT '最近一次推送时间',
  `push_ok` tinyint(1) NOT NULL DEFAULT '0' COMMENT '最近一次推送是否成功',
  `push_msg` varchar(200) NOT NULL DEFAULT '' COMMENT '推送结果说明（失败原因/投递条数）',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- tongue_dx ----------
CREATE TABLE IF NOT EXISTS `tongue_dx` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL DEFAULT '0',
  `image_path` varchar(255) NOT NULL DEFAULT '' COMMENT '舌象照片相对路径',
  `ai_raw` text COMMENT 'AI 原始输出（留痕，便于复核）',
  `tongue_body` varchar(30) NOT NULL DEFAULT '' COMMENT '舌质（淡红/红/绛/淡白/紫暗…）',
  `tongue_coat` varchar(30) NOT NULL DEFAULT '' COMMENT '舌苔（薄白/白腻/黄腻/少苔…）',
  `coat_color` varchar(20) NOT NULL DEFAULT '' COMMENT '苔色（白/黄/灰黑）',
  `tongue_shape` varchar(30) NOT NULL DEFAULT '' COMMENT '舌形（胖大/齿痕/瘦薄/裂纹…）',
  `moisture` varchar(20) NOT NULL DEFAULT '' COMMENT '润燥（润/燥/滑）',
  `vessels` varchar(30) NOT NULL DEFAULT '' COMMENT '舌下络脉（正常/迂曲/紫暗怒张）',
  `features` varchar(500) NOT NULL DEFAULT '' COMMENT '特征要点（顿号分隔）',
  `syndrome` varchar(80) NOT NULL DEFAULT '' COMMENT '证型倾向',
  `syndrome_reason` varchar(300) NOT NULL DEFAULT '' COMMENT '判断依据',
  `confidence` varchar(20) NOT NULL DEFAULT '' COMMENT '把握度（较可能/可能/需结合四诊）',
  `doctor_note` varchar(300) NOT NULL DEFAULT '' COMMENT '医生修正说明',
  `adopted` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否已写入病历',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_pid` (`patient_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- lab_items ----------
CREATE TABLE IF NOT EXISTS `lab_items` (
  `code` varchar(20) NOT NULL COMMENT '项目编码（WBC/HGB/ALT…）',
  `name` varchar(60) NOT NULL COMMENT '项目名称',
  `unit` varchar(20) NOT NULL DEFAULT '' COMMENT '单位',
  `ref_low` decimal(12,3) DEFAULT NULL COMMENT '参考下限',
  `ref_high` decimal(12,3) DEFAULT NULL COMMENT '参考上限',
  `ref_text` varchar(80) NOT NULL DEFAULT '' COMMENT '参考区间文本（展示用，含性别/年龄说明）',
  `crit_low` decimal(12,3) DEFAULT NULL COMMENT '危急值下限',
  `crit_high` decimal(12,3) DEFAULT NULL COMMENT '危急值上限',
  `category` varchar(20) NOT NULL DEFAULT '常规' COMMENT '类别（血常规/生化/血脂/血糖/炎症/电解质…）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`code`),
  KEY `idx_cat` (`category`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- lab_results ----------
CREATE TABLE IF NOT EXISTS `lab_results` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL DEFAULT '0',
  `lab_name` varchar(60) NOT NULL DEFAULT '' COMMENT '检验单名称（如 血常规）',
  `item_code` varchar(20) NOT NULL DEFAULT '',
  `item_name` varchar(60) NOT NULL DEFAULT '',
  `value` decimal(12,3) DEFAULT NULL,
  `value_text` varchar(40) NOT NULL DEFAULT '' COMMENT '定性结果（阴性/阳性）或原样文本',
  `unit` varchar(20) NOT NULL DEFAULT '',
  `ref_text` varchar(80) NOT NULL DEFAULT '' COMMENT '当时的参考区间快照（字典改了历史仍可解释）',
  `flag` enum('normal','high','low','crit_high','crit_low') NOT NULL DEFAULT 'normal',
  `tested_at` date DEFAULT NULL,
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_pid` (`patient_id`,`tested_at`),
  KEY `idx_flag` (`flag`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS=1;

/* ---------- mkt_campaigns / mkt_targets / mkt_rules（营销触达，2026-12-01）---------- */
CREATE TABLE IF NOT EXISTS `mkt_campaigns` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL DEFAULT '',
  `channel` enum('inbox','sms','wechat','phone') NOT NULL DEFAULT 'inbox' COMMENT '渠道：站内信/短信/微信/电话回访',
  `template` varchar(500) NOT NULL DEFAULT '' COMMENT '文案模板，支持 {姓名}{末次就诊}{间隔天数}{机构}{会员等级}{累计消费}',
  `audience_json` varchar(1000) NOT NULL DEFAULT '{}' COMMENT '人群筛选条件',
  `status` enum('draft','running','sent','done','canceled') NOT NULL DEFAULT 'draft',
  `auto` tinyint(1) NOT NULL DEFAULT '0' COMMENT '自动关怀活动（按规则生成）',
  `rule_kind` varchar(20) NOT NULL DEFAULT '' COMMENT '自动活动的规则来源',
  `planned_cnt` int(11) NOT NULL DEFAULT '0' COMMENT '筛选命中人数',
  `rendered_cnt` int(11) NOT NULL DEFAULT '0' COMMENT '生成目标条数',
  `sent_cnt` int(11) NOT NULL DEFAULT '0',
  `failed_cnt` int(11) NOT NULL DEFAULT '0',
  `arrived_cnt` int(11) NOT NULL DEFAULT '0' COMMENT '触达后到店人数',
  `revenue` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '触达后到店消费合计',
  `cost` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '触达成本（短信按条填，站内信记 0）',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='营销触达活动';

CREATE TABLE IF NOT EXISTS `mkt_targets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `campaign_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL DEFAULT '0',
  `name` varchar(50) NOT NULL DEFAULT '',
  `phone` varchar(20) NOT NULL DEFAULT '',
  `content` varchar(600) NOT NULL DEFAULT '' COMMENT '按模板渲染后的正文（逐人留痕，便于复核发了什么）',
  `status` enum('queued','sent','failed','skipped','arrived') NOT NULL DEFAULT 'queued',
  `sent_at` datetime DEFAULT NULL,
  `read_at` datetime DEFAULT NULL COMMENT '站内信已读时间',
  `error` varchar(200) NOT NULL DEFAULT '',
  `arrived_at` datetime DEFAULT NULL,
  `arrived_visit_id` int(11) NOT NULL DEFAULT '0',
  `arrived_fee` decimal(12,2) NOT NULL DEFAULT '0.00',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_camp_pid` (`campaign_id`,`patient_id`),
  KEY `idx_pid` (`patient_id`,`id`),
  KEY `idx_status` (`campaign_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='营销触达目标（逐人留痕）';

CREATE TABLE IF NOT EXISTS `mkt_rules` (
  `kind` varchar(20) NOT NULL COMMENT 'birthday 生日关怀 / sleep_wake 沉睡唤醒 / lost_winback 流失挽回',
  `on` tinyint(1) NOT NULL DEFAULT '1',
  `days_before` int(11) NOT NULL DEFAULT '7' COMMENT '提前/阈值天数',
  `channel` enum('inbox','sms','wechat','phone') NOT NULL DEFAULT 'inbox',
  `template` varchar(500) NOT NULL DEFAULT '',
  `note` varchar(200) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='自动关怀规则';


/* ===== 业绩提成（2026-12-01）===== */
CREATE TABLE IF NOT EXISTS `comm_rules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` enum('reg','herb','drug','infusion','treat','exam','other','all') NOT NULL DEFAULT 'all' COMMENT '项目类别；all 表示整单',
  `role` enum('doctor','cashier') NOT NULL DEFAULT 'doctor' COMMENT '计提角色：接诊医生/收费员',
  `rate` decimal(6,3) NOT NULL DEFAULT '0.000' COMMENT '固定比例（百分比，如 8.000 = 8%）',
  `tier_json` varchar(500) NOT NULL DEFAULT '' COMMENT '阶梯：[{"from":0,"rate":8},{"from":20000,"rate":10}]，配了则优先于固定比例',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `note` varchar(200) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_kind_role` (`kind`,`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='提成规则（项目×角色×比例/阶梯）';
CREATE TABLE IF NOT EXISTS `comm_settlements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `period` varchar(7) NOT NULL COMMENT '期间 YYYY-MM',
  `status` enum('draft','reviewed','paid','void') NOT NULL DEFAULT 'draft',
  `basis_total` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '提成基数合计',
  `refund_total` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '退费冲减合计',
  `amount_total` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '提成金额合计',
  `person_cnt` int(11) NOT NULL DEFAULT '0',
  `detail_cnt` int(11) NOT NULL DEFAULT '0',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `reviewed_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_period` (`period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='月度提成结算单';
CREATE TABLE IF NOT EXISTS `comm_details` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `settlement_id` int(11) NOT NULL DEFAULT '0',
  `period` varchar(7) NOT NULL DEFAULT '',
  `role` enum('doctor','cashier') NOT NULL DEFAULT 'doctor',
  `person_id` int(11) NOT NULL DEFAULT '0' COMMENT '医生取 users.id；收费员取 0（收费单只记了名字）',
  `person_name` varchar(50) NOT NULL DEFAULT '',
  `kind` varchar(10) NOT NULL DEFAULT '' COMMENT 'reg/herb/drug/infusion/treat/exam/other',
  `basis` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '基数（已扣退费）',
  `refund_basis` decimal(12,2) NOT NULL DEFAULT '0.00',
  `rate` decimal(6,3) NOT NULL DEFAULT '0.000' COMMENT '实际适用比例',
  `amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `cnt` int(11) NOT NULL DEFAULT '0' COMMENT '涉及就诊/收费单数',
  `note` varchar(200) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_settle` (`settlement_id`,`person_name`),
  KEY `idx_period` (`period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='提成明细（逐人逐项目）';

/* ===== 微诊所微信端（2026-12-01）===== */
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

/* ===== 等保（网络安全等级保护 2.0 二级，2026-12-01）===== */
CREATE TABLE IF NOT EXISTS `login_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL DEFAULT '' COMMENT '登录名（失败时也记，含不存在的账号）',
  `uid` int(11) NOT NULL DEFAULT '0' COMMENT '匹配到的用户 id，0=账号不存在',
  `role` varchar(20) NOT NULL DEFAULT '' COMMENT '登录时角色快照',
  `ok` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=成功 0=失败',
  `reason` varchar(60) NOT NULL DEFAULT '' COMMENT '失败原因/成功留空',
  `ip` varchar(45) NOT NULL DEFAULT '' COMMENT '来源 IP（含 IPv6）',
  `ua` varchar(200) NOT NULL DEFAULT '' COMMENT '浏览器标识',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_time` (`username`,`created_at`),
  KEY `idx_time` (`created_at`),
  KEY `idx_ip` (`ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='登录审计（成功/失败/锁定）';

CREATE TABLE IF NOT EXISTS `sec_config` (
  `k` varchar(40) NOT NULL,
  `v` varchar(255) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='安全基线配置';

CREATE TABLE IF NOT EXISTS `pw_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `uid` int(11) NOT NULL DEFAULT '0',
  `pw_hash` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_uid_time` (`uid`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='历史口令（只存 hash，用于"不得重复使用"校验）';
