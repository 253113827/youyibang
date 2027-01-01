-- 有医帮 建表 SQL
CREATE DATABASE IF NOT EXISTS youyibang DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE youyibang;

-- ========== 完整表结构（38 张，从生产库 SHOW CREATE TABLE 导出） ==========
-- 说明：本段取代原先手写的 15 张旧表结构。旧结构缺 dental_chart/session_ver 等后来加的列，
-- 导致 clone 后建出的库还得再跑一串 migrate_*.sql 才能用。现在一次建全。
-- 全部 CREATE TABLE IF NOT EXISTS，可重复执行；既有库升级仍走 sql/migrate_*.sql。

-- ---------- appointments ----------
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

-- ---------- appt_settings ----------
CREATE TABLE IF NOT EXISTS `appt_settings` (
  `k` varchar(30) NOT NULL,
  `v` varchar(1000) DEFAULT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------- audit_logs ----------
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
  `prev_hash` char(64) NOT NULL DEFAULT '',
  `row_hash` char(64) NOT NULL DEFAULT '',
  `row_sig` char(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_uid` (`uid`,`created_at`),
  KEY `idx_action` (`action`),
  KEY `idx_target` (`target_type`,`target_id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_chain` (`row_hash`)
) ENGINE=InnoDB AUTO_INCREMENT=54 DEFAULT CHARSET=utf8mb4;

-- ---------- audit_chain_anchor（审计链尾锚，补哈希链查不出尾部删行的短板）----------
CREATE TABLE IF NOT EXISTS `audit_chain_anchor` (
  `id` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `last_id` bigint(20) unsigned NOT NULL DEFAULT '0',
  `last_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- audit_key_meta（审计行签名密钥指纹：判断密钥有没有被换过）----------
CREATE TABLE IF NOT EXISTS `audit_key_meta` (
  `id` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `key_fp` char(8) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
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

-- ---------- cashier_days ----------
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

-- ---------- charge_items ----------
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

-- ---------- charge_orders ----------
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

-- ---------- diag_dict ----------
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

-- ---------- dispense_items ----------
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

-- ---------- dispense_orders ----------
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

-- ---------- drug_dict ----------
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

-- ---------- emr_records ----------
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


-- ---------- followup_logs ----------
CREATE TABLE IF NOT EXISTS `followup_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `task_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL,
  `method` varchar(20) NOT NULL DEFAULT '电话' COMMENT '电话/微信/短信/到店/其他',
  `result` varchar(20) NOT NULL DEFAULT '' COMMENT '已联系/未接/空号/已预约/已到诊/拒绝/其他',
  `note` varchar(2560) NOT NULL DEFAULT '' COMMENT '随访备注（AES-256-GCM 密文）',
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

-- ---------- followup_scans ----------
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

-- ---------- followup_tasks ----------
CREATE TABLE IF NOT EXISTS `followup_tasks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `kind` varchar(20) NOT NULL COMMENT '分层类型 lost/risk/due/chronic/no_return/vip_lost',
  `reason` varchar(512) NOT NULL DEFAULT '' COMMENT '任务原因（自动生成时写明依据，AES-256-GCM 密文）',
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

-- ---------- herb_prices ----------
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

-- ---------- images ----------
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

-- ---------- import_batches ----------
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

-- ---------- import_rows ----------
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

-- ---------- messages ----------
CREATE TABLE IF NOT EXISTS `messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `case_id` int(11) NOT NULL,
  `role` enum('system','assistant','user') NOT NULL,
  `content` text NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `case_id` (`case_id`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=47 DEFAULT CHARSET=utf8mb4;

-- ---------- opd_records ----------
CREATE TABLE IF NOT EXISTS `opd_records` (
  `visit_id` int(11) NOT NULL,
  `chief_complaint` text,
  `present_illness` text,
  `allergy_history` text,
  `physical_exam` text,
  `inspection` text COMMENT '望诊:face/tongue_body/tongue_coat JSON',
  `diagnosis` text,
  `auxiliary_exam` text COMMENT '检查（JSON，AES-256-GCM 密文，见 lib/clinical.php）',
  `treatments` text COMMENT '治疗（JSON，AES-256-GCM 密文）',
  `notes` text,
  `tcm_checklist` text COMMENT '中医四诊勾选（问诊/舌象/面色/脉象；JSON，密文）',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `dental_chart` text COMMENT '牙位图（JSON，密文）',
  `dx_chronic` tinyint(1) NOT NULL DEFAULT '0' COMMENT '派生：诊断是否命中慢病关键词（明文算出，供人群筛选用；密文没法 REGEXP）',
  PRIMARY KEY (`visit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- acupoints ----------
-- 穴位字典：外治处方的「穴位或部位」此前是自由文本，同一条经的穴被写成多种写法，
-- 统计没法按穴聚合。这里只放标准穴位知识（归经/定位/主治/常用手法），种子见 sql/seed_acupoints.sql。
CREATE TABLE IF NOT EXISTS `acupoints` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(30) NOT NULL COMMENT '穴位名（标准名）',
  `code` varchar(16) NOT NULL DEFAULT '' COMMENT '国际代码，如 LI4/ST36',
  `meridian` varchar(30) NOT NULL DEFAULT '' COMMENT '归经',
  `location` varchar(255) NOT NULL DEFAULT '' COMMENT '定位',
  `indication` varchar(255) NOT NULL DEFAULT '' COMMENT '主治要点',
  `method` varchar(40) NOT NULL DEFAULT '' COMMENT '常用手法（针/灸/刺络/推拿等）',
  `map_pos` varchar(16) NOT NULL DEFAULT '' COMMENT '人体示意图坐标：F/B:横%,纵%（F 正面，B 背面；空=不画）',
  `is_extra` tinyint(1) NOT NULL DEFAULT '0' COMMENT '经外奇穴/阿是穴',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  KEY `idx_meridian` (`meridian`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- opd_templates ----------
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

-- ---------- patient_family ----------
CREATE TABLE IF NOT EXISTS `patient_family` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `member_id` int(11) NOT NULL,
  `relation` varchar(20) NOT NULL DEFAULT '其他',
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `note` varchar(1024) NOT NULL DEFAULT '' COMMENT '家属备注（AES-256-GCM 密文）',
  `uid` int(11) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_fam` (`patient_id`,`member_id`),
  KEY `idx_fam_pid` (`patient_id`),
  KEY `idx_fam_mid` (`member_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4;

-- ---------- patient_tag_links ----------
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

-- ---------- patient_tags ----------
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

-- ---------- patients ----------
CREATE TABLE IF NOT EXISTS `patients` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `gender` enum('男','女','未知') DEFAULT '未知',
  `age` varchar(10) DEFAULT '',
  `birthdate` date DEFAULT NULL,
  `phone` varchar(255) DEFAULT '' COMMENT '手机号（AES-256-GCM 密文，见 lib/phone.php）',
  `phone_h` char(32) NOT NULL DEFAULT '' COMMENT '手机号盲索引（整号 HMAC，等值/查重）',
  `id_card` varchar(20) DEFAULT NULL,
  `address` varchar(400) DEFAULT NULL COMMENT '住址（AES-256-GCM 密文，见 lib/crypt.php）',
  `archive_no` varchar(30) DEFAULT '',
  `allergy` varchar(768) DEFAULT '' COMMENT '过敏史（AES-256-GCM 密文）',
  `note` varchar(768) DEFAULT NULL COMMENT '备注（AES-256-GCM 密文）',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `is_deleted` tinyint(1) DEFAULT '0',
  `occupation` varchar(128) DEFAULT NULL COMMENT '职业（AES-256-GCM 密文）',
  `marital` enum('未婚','已婚','离异','丧偶','未知') DEFAULT '未知' COMMENT '婚育状况',
  `contact_name` varchar(255) DEFAULT NULL COMMENT '紧急联系人（AES-256-GCM 密文）',
  `contact_phone` varchar(255) DEFAULT NULL COMMENT '联系人电话（AES-256-GCM 密文）',
  `height` decimal(5,1) DEFAULT NULL COMMENT '身高cm',
  `weight` decimal(5,1) DEFAULT NULL COMMENT '体重kg',
  `blood_pressure` varchar(96) DEFAULT NULL COMMENT '血压（AES-256-GCM 密文）',
  `past_history` varchar(1400) DEFAULT NULL COMMENT '既往史（AES-256-GCM 密文）',
  `family_history` varchar(1400) DEFAULT NULL COMMENT '家族史（AES-256-GCM 密文）',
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
  KEY `idx_py_abbr` (`py_abbr`),
  KEY `idx_phone_h` (`phone_h`)
) ENGINE=InnoDB AUTO_INCREMENT=428 DEFAULT CHARSET=utf8mb4;

-- ---------- prescriptions ----------
CREATE TABLE IF NOT EXISTS `prescriptions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL,
  `type` enum('western','chinese','infusion','external') NOT NULL DEFAULT 'western',
  `items` text COMMENT '处方明细（JSON 数组，AES-256-GCM 密文，见 lib/rx_crypt.php）',
  `doses` int(11) DEFAULT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT '0.00',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `visit_id` (`visit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=57 DEFAULT CHARSET=utf8mb4;

-- ---------- procedure_dict ----------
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

-- ---------- records ----------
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

-- ---------- rx_rules ----------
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

-- ---------- rx_templates ----------
CREATE TABLE IF NOT EXISTS `rx_templates` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `doctor_id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `items` json DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `doctor_id` (`doctor_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4;

-- ---------- signatures ----------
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

-- ---------- stock_batches ----------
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

-- ---------- stock_moves ----------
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

-- ---------- users ----------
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

-- ---------- visit_images ----------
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

-- ---------- visit_recordings ----------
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

-- ---------- visits ----------
CREATE TABLE IF NOT EXISTS `visits` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `case_id` int(11) DEFAULT NULL,
  `doctor_id` int(11) NOT NULL DEFAULT '1',
  `doctor_name_snap` varchar(32) NOT NULL DEFAULT '' COMMENT '接诊医生姓名快照（写入时的名字，不随改名变化）',
  `status` enum('waiting','in_visit','done','cancelled') NOT NULL DEFAULT 'waiting',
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
  KEY `idx_pay_status` (`pay_status`,`registered_at`),
  KEY `idx_status_reg` (`status`,`registered_at`)
) ENGINE=InnoDB AUTO_INCREMENT=6531 DEFAULT CHARSET=utf8mb4;

-- ========== 初始字典数据与幂等补列（原有内容保留） ==========

INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT
'阿莫西林胶囊' AS name,'0.25g×24粒' AS spec,'华北制药' AS manufacturer,'western' AS type,'粒' AS unit,'口服' AS default_usage,'q8h' AS default_freq,15.80 AS price,500 AS stock) t
WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='阿莫西林胶囊');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '布洛芬缓释胶囊','0.3g×20粒','中美史克','western','粒','口服','q12h',22.50,300) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='布洛芬缓释胶囊');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '对乙酰氨基酚片','0.5g×16片','西南药业','western','片','口服','q8h',8.60,400) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='对乙酰氨基酚片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '头孢克肟分散片','50mg×12片','广州白云山','western','片','口服','q12h',26.00,200) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='头孢克肟分散片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '阿奇霉素片','0.25g×6片','辉瑞','western','片','口服','qd',38.00,150) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='阿奇霉素片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '奥美拉唑肠溶胶囊','20mg×14粒','阿斯利康','western','粒','口服','qd',29.90,250) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='奥美拉唑肠溶胶囊');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '雷贝拉唑钠肠溶片','10mg×7片','济诺','western','片','口服','qd',32.00,180) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='雷贝拉唑钠肠溶片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '铝碳酸镁咀嚼片','0.5g×20片','拜耳','western','片','咀嚼','qid',25.00,220) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='铝碳酸镁咀嚼片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '多潘立酮片','10mg×30片','西安杨森','western','片','口服','tid',18.50,260) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='多潘立酮片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '蒙脱石散','3g×10袋','博福-益普生','western','袋','冲服','tid',16.80,300) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='蒙脱石散');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '双歧杆菌三联活菌胶囊','210mg×24粒','海斯制药','western','粒','口服','tid',39.00,200) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='双歧杆菌三联活菌胶囊');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '氨氯地平片','5mg×28片','辉瑞','western','片','口服','qd',42.00,180) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='氨氯地平片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '硝苯地平控释片','30mg×7片','拜新同','western','片','口服','qd',36.00,150) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='硝苯地平控释片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '美托洛尔缓释片','47.5mg×7片','阿斯利康','western','片','口服','qd',33.00,120) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='美托洛尔缓释片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '阿托伐他汀钙片','20mg×7片','辉瑞','western','片','口服','qn',48.00,140) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='阿托伐他汀钙片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '二甲双胍缓释片','0.5g×30片','中美华东','western','片','口服','bid',21.00,300) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='二甲双胍缓释片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '格列美脲片','2mg×15片','赛诺菲','western','片','口服','qd',35.00,100) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='格列美脲片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '氯雷他定片','10mg×6片','上海先灵','western','片','口服','qd',19.90,350) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='氯雷他定片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '西替利嗪滴剂','10ml','UCB','western','瓶','口服','qd',36.00,120) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='西替利嗪滴剂');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '氨溴索口服溶液','100ml','上海勃林格','western','瓶','口服','tid',23.50,260) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='氨溴索口服溶液');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '复方甘草片','100片','太极集团','western','片','口服','tid',9.50,300) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='复方甘草片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '连花清瘟胶囊','0.35g×24粒','以岭药业','western','粒','口服','tid',13.80,500) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='连花清瘟胶囊');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '板蓝根颗粒','10g×20袋','白云山','western','袋','冲服','tid',11.00,400) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='板蓝根颗粒');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '开塞露','20ml','信谊','western','支','外用','prn',2.50,600) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='开塞露');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '左氧氟沙星片','0.5g×7片','第一三共','western','片','口服','qd',28.00,160) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='左氧氟沙星片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '甲钴胺片','0.5mg×100片','卫材','western','片','口服','tid',25.00,180) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='甲钴胺片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '维生素C片','0.1g×100片','华中医药','western','片','口服','tid',6.00,500) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='维生素C片');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '地塞米松磷酸钠注射液','5mg×1支','遂成药业','western','支','肌注','qd',3.20,200) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='地塞米松磷酸钠注射液');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '0.9%氯化钠注射液','250ml','科伦药业','western','瓶','静滴','qd',4.50,300) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='0.9%氯化钠注射液');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '阿莫西林克拉维酸钾分散片','0.375g×10片','华北制药','western','片','口服','q8h',34.00,150) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='阿莫西林克拉维酸钾分散片');

-- 20 种常用中药
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '金银花','10g/袋','安国药材','chinese','g','煎服','qd',0.12,1000) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='金银花');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '连翘','10g/袋','安国药材','chinese','g','煎服','qd',0.10,1000) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='连翘');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '甘草','10g/袋','安国药材','chinese','g','煎服','qd',0.08,1000) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='甘草');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '黄芪','10g/袋','内蒙黄芪','chinese','g','煎服','qd',0.15,1000) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='黄芪');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '当归','10g/袋','岷县当归','chinese','g','煎服','qd',0.20,800) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='当归');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '党参','10g/袋','山西党参','chinese','g','煎服','qd',0.16,800) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='党参');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '白术','10g/袋','浙江白术','chinese','g','煎服','qd',0.14,800) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='白术');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '茯苓','10g/袋','云南茯苓','chinese','g','煎服','qd',0.12,1000) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='茯苓');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '半夏','10g/袋','甘肃半夏','chinese','g','煎服','qd',0.18,600) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='半夏');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '陈皮','10g/袋','新会陈皮','chinese','g','煎服','qd',0.10,800) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='陈皮');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '川芎','10g/袋','四川川芎','chinese','g','煎服','qd',0.15,600) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='川芎');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '白芍','10g/袋','亳州白芍','chinese','g','煎服','qd',0.13,800) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='白芍');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '熟地黄','10g/袋','怀庆地黄','chinese','g','煎服','qd',0.17,600) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='熟地黄');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '麦冬','10g/袋','浙八味','chinese','g','煎服','qd',0.22,500) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='麦冬');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '黄芩','10g/袋','河北黄芩','chinese','g','煎服','qd',0.14,700) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='黄芩');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '板蓝根','10g/袋','安国药材','chinese','g','煎服','qd',0.09,800) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='板蓝根');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '薄荷','10g/袋','亳州薄荷','chinese','g','煎服','qd',0.11,500) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='薄荷');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '桔梗','10g/袋','亳州桔梗','chinese','g','煎服','qd',0.12,600) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='桔梗');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '丹参','10g/袋','山东丹参','chinese','g','煎服','qd',0.13,700) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='丹参');
INSERT INTO drug_dict (name,spec,manufacturer,type,unit,default_usage,default_freq,price,stock) SELECT * FROM (SELECT '酸枣仁','10g/袋','邢台酸枣仁','chinese','g','煎服','qd',0.30,400) t WHERE NOT EXISTS (SELECT 1 FROM drug_dict WHERE name='酸枣仁');

-- 10 项诊疗/检查项目
INSERT INTO procedure_dict (name,type,price) SELECT '血常规','exam',25.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='血常规');
INSERT INTO procedure_dict (name,type,price) SELECT '尿常规','exam',18.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='尿常规');
INSERT INTO procedure_dict (name,type,price) SELECT '心电图','exam',35.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='心电图');
INSERT INTO procedure_dict (name,type,price) SELECT '胸部X光片','exam',120.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='胸部X光片');
INSERT INTO procedure_dict (name,type,price) SELECT '血糖检测','exam',15.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='血糖检测');
INSERT INTO procedure_dict (name,type,price) SELECT '肝功能检查','exam',85.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='肝功能检查');
INSERT INTO procedure_dict (name,type,price) SELECT '针灸治疗','treat',60.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='针灸治疗');
INSERT INTO procedure_dict (name,type,price) SELECT '拔罐','treat',40.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='拔罐');
INSERT INTO procedure_dict (name,type,price) SELECT '补牙','treat',280.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='补牙');
INSERT INTO procedure_dict (name,type,price) SELECT '洗牙','treat',150.00 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM procedure_dict WHERE name='洗牙');

-- 诊断字典（数据来源：OpenHIS 开源诊所系统 xt_zd 表，GPL-3.0，
-- gitee.com/tntlinking-opensource/openhis-clinic DB/md_yzs.sql，36,202 条；
-- 经 extract_diag.py 抽取为 diag_dict.sql 后导入，商用前需确认 GPL 数据边界）
CREATE TABLE IF NOT EXISTS diag_dict (
  id INT AUTO_INCREMENT PRIMARY KEY,
  zd_code VARCHAR(50) NOT NULL,
  name VARCHAR(200) DEFAULT '' COMMENT '西医病名',
  name_tcm VARCHAR(200) DEFAULT '' COMMENT '中医病名',
  icd_code VARCHAR(50) DEFAULT '',
  category VARCHAR(20) DEFAULT '' COMMENT 'WM/TCM',
  INDEX (name), INDEX (name_tcm), INDEX (zd_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='诊断字典（来源 OpenHIS xt_zd, GPL-3.0）';

-- ========== v2: 门诊接诊工作台升级（中医四诊勾选面板） ==========
-- opd_records 增加 tcm_checklist(JSON) 列（MariaDB/MySQL 通用条件写法）
SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records' AND COLUMN_NAME = 'tcm_checklist');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE opd_records ADD COLUMN tcm_checklist JSON NULL COMMENT ''中医四诊勾选（问诊/舌象/面色/脉象）'' AFTER notes',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;

-- ========== v3: 代煎与快递（2026-11-30） ==========
-- 饮片处方收款后进入代煎流程并支持快递发货登记；口径见 lib/decoction.php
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
  `receiver` varchar(128) DEFAULT '' COMMENT '收件人（AES-256-GCM 密文，见 lib/crypt.php）',
  `receiver_phone` varchar(128) DEFAULT '' COMMENT '收件人电话（AES-256-GCM 密文）',
  `address` varchar(400) DEFAULT '' COMMENT '收件地址（AES-256-GCM 密文）',
  `express_co` varchar(40) DEFAULT '' COMMENT '快递公司',
  `express_no` varchar(40) DEFAULT '' COMMENT '快递单号',
  `remark` varchar(768) DEFAULT '' COMMENT '备注（AES-256-GCM 密文）',
  `cancel_reason` varchar(400) DEFAULT '' COMMENT '作废原因（AES-256-GCM 密文）',
  `created_uid` int(11) DEFAULT '0',
  `created_username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `ready_at` datetime DEFAULT NULL,
  `shipped_at` datetime DEFAULT NULL,
  `done_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_visit` (`visit_id`) COMMENT '一次就诊一张代煎单，重开走复活已作废单',
  KEY `idx_status` (`status`),
  KEY `idx_express` (`express_required`,`status`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='代煎单';

CREATE TABLE IF NOT EXISTS `decoction_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `action` varchar(30) NOT NULL COMMENT 'create/status/ship/cancel/edit',
  `from_status` varchar(20) DEFAULT NULL,
  `to_status` varchar(20) DEFAULT NULL,
  `note` varchar(500) DEFAULT '',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='代煎流转留痕';

INSERT IGNORE INTO appt_settings (k,v) VALUES ('decoction_unit_fee','3.00');

-- ========== v4: 会员储值/积分/卡项（2026-11-30） ==========
-- 口径见 lib/member.php：余额变动必须锁行 + 记流水，账本可复算
CREATE TABLE IF NOT EXISTS `member_cards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `card_no` varchar(24) NOT NULL COMMENT '卡号（M+患者ID，一人一卡）',
  `level` enum('normal','silver','gold','diamond') NOT NULL DEFAULT 'normal' COMMENT '按累计充值自动判定',
  `balance` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '储值余额',
  `points` int(11) NOT NULL DEFAULT '0' COMMENT '积分',
  `total_recharge` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '累计充值',
  `total_consume` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '累计消费（含卡项）',
  `status` enum('active','frozen','closed') NOT NULL DEFAULT 'active',
  `opened_at` datetime DEFAULT NULL,
  `remark` varchar(200) DEFAULT '',
  `created_uid` int(11) DEFAULT '0',
  `created_username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_patient` (`patient_id`) COMMENT '一人一卡',
  UNIQUE KEY `uk_cardno` (`card_no`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员储值卡';

CREATE TABLE IF NOT EXISTS `member_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `card_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `kind` enum('open','recharge','consume','points_earn','points_redeem','adjust','freeze','unfreeze','close','refund','pkg_refund','pkg_extend','reissue') NOT NULL,
  `amount` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '金额变动（负=减少）',
  `points_delta` int(11) NOT NULL DEFAULT '0' COMMENT '积分变动（负=减少）',
  `balance_after` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '变动后余额（账本复算用）',
  `points_after` int(11) NOT NULL DEFAULT '0' COMMENT '变动后积分',
  `method` varchar(20) DEFAULT '' COMMENT '支付方式（充值/消费时）',
  `ref` varchar(40) DEFAULT '' COMMENT '关联单号（如 PKG123）',
  `note` varchar(2560) DEFAULT '' COMMENT '流水备注（AES-256-GCM 密文）',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_card` (`card_id`,`created_at`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_kind_time` (`kind`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员储值/积分流水（账本）';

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


CREATE TABLE IF NOT EXISTS `member_packages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL COMMENT '卡项名称',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `items` varchar(500) DEFAULT '' COMMENT '包含内容说明（项目/次数）',
  `times` int(11) NOT NULL DEFAULT '1' COMMENT '总次数',
  `valid_days` int(11) NOT NULL DEFAULT '365' COMMENT '有效期天数',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_active` (`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卡项（套餐）字典';

CREATE TABLE IF NOT EXISTS `member_package_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `package_id` int(11) NOT NULL,
  `name` varchar(80) NOT NULL COMMENT '购买时的卡项名快照',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '购买时价格快照',
  `times_total` int(11) NOT NULL DEFAULT '1',
  `times_used` int(11) NOT NULL DEFAULT '0',
  `valid_until` date DEFAULT NULL,
  `status` enum('active','used','expired','refunded') NOT NULL DEFAULT 'active',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient` (`patient_id`,`status`),
  KEY `idx_pkg` (`package_id`),
  KEY `idx_status_until` (`status`,`valid_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员持有卡项';

CREATE TABLE IF NOT EXISTS `member_pkg_uses` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `times_after` int(11) NOT NULL DEFAULT '0' COMMENT '本次核销后的已用次数',
  `note` varchar(200) DEFAULT '',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`,`created_at`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卡项核销明细';

INSERT IGNORE INTO appt_settings (k,v) VALUES ('member_points_rate','1.00');
INSERT IGNORE INTO appt_settings (k,v) VALUES ('member_points_value','100');
INSERT IGNORE INTO member_packages (id,name,price,items,times,valid_days,active) VALUES
 (1,'针灸调理 10 次卡',880.00,'针灸（含留针、艾灸辅助）每次约 40 分钟',10,365,1),
 (2,'推拿理疗 5 次卡',480.00,'颈肩腰腿推拿，每次约 30 分钟',5,180,1),
 (3,'中药代煎 20 付卡',60.00,'代煎服务 20 付（不含药费）',20,365,1);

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
  KEY `idx_therapist` (`appt_date`,`therapist`),
  KEY `idx_status_date` (`status`,`appt_date`)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='业务事件订阅';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='回调投递留痕';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='开放 API 密钥';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='经营日报留档';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI 舌诊结构化记录';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='检验项目字典（参考区间与危急值）';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='检验结果（结构化，含异常标记）';

-- 检验项目字典种子（常见成人项目与参考区间；危急值按临床常用阈值）
INSERT IGNORE INTO lab_items (code,name,unit,ref_low,ref_high,ref_text,crit_low,crit_high,category) VALUES
('WBC','白细胞计数','×10^9/L',4.000,10.000,'成人 4.0-10.0',2.000,30.000,'血常规'),
('NEUT','中性粒细胞百分比','%',40.000,75.000,'成人 40-75',NULL,NULL,'血常规'),
('RBC','红细胞计数','×10^12/L',4.000,5.500,'成人 4.0-5.5',NULL,NULL,'血常规'),
('HGB','血红蛋白','g/L',120.000,160.000,'成人 120-160',70.000,NULL,'血常规'),
('PLT','血小板计数','×10^9/L',100.000,300.000,'成人 100-300',30.000,1000.000,'血常规'),
('ALT','丙氨酸氨基转移酶','U/L',7.000,40.000,'成人 7-40',NULL,NULL,'生化'),
('AST','天门冬氨酸氨基转移酶','U/L',13.000,35.000,'成人 13-35',NULL,NULL,'生化'),
('CR','肌酐','μmol/L',44.000,106.000,'成人 44-106',NULL,NULL,'生化'),
('BUN','尿素氮','mmol/L',2.900,8.200,'成人 2.9-8.2',NULL,NULL,'生化'),
('UA','尿酸','μmol/L',150.000,420.000,'成人 150-420',NULL,NULL,'生化'),
('TC','总胆固醇','mmol/L',NULL,5.200,'成人 <5.2',NULL,NULL,'血脂'),
('TG','甘油三酯','mmol/L',NULL,1.700,'成人 <1.7',NULL,NULL,'血脂'),
('LDL','低密度脂蛋白胆固醇','mmol/L',NULL,3.400,'成人 <3.4',NULL,NULL,'血脂'),
('HDL','高密度脂蛋白胆固醇','mmol/L',1.000,NULL,'成人 >1.0',NULL,NULL,'血脂'),
('GLU','空腹血糖','mmol/L',3.900,6.100,'成人 3.9-6.1',2.800,16.700,'血糖'),
('HBA1C','糖化血红蛋白','%',4.000,6.000,'成人 4.0-6.0',NULL,NULL,'血糖'),
('CRP','C 反应蛋白','mg/L',NULL,10.000,'成人 <10',NULL,NULL,'炎症'),
('ESR','红细胞沉降率','mm/h',NULL,20.000,'成人 <20',NULL,NULL,'炎症'),
('TSH','促甲状腺激素','mIU/L',0.270,4.200,'成人 0.27-4.2',NULL,NULL,'内分泌'),
('K','血钾','mmol/L',3.500,5.300,'成人 3.5-5.3',2.500,6.500,'电解质'),
('NA','血钠','mmol/L',137.000,147.000,'成人 137-147',120.000,160.000,'电解质');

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

INSERT IGNORE INTO mkt_rules (kind,`on`,days_before,channel,template,note) VALUES
('birthday',1,7,'inbox','{姓名}您好，您的生日快到了，祝您生日快乐！本月到店可享一份节气养生茶饮，{机构} 恭候您。','按出生日期提前 7 天发；估算生日（历史导入按年龄推的）也发，文案不写岁数'),
('sleep_wake',1,90,'sms','{姓名}您好，您已 {间隔天数} 天没来调理了，最近身体还好吗？{机构} 可为您预约一次复诊，回复本条即可。','90 天未就诊视为需要唤醒'),
('lost_winback',1,180,'sms','{姓名}您好，好久不见，距上次来诊已 {间隔天数} 天。{机构} 为您保留了一份复诊关怀，随时可以回来看看。','180 天未就诊视为流失，挽回成本最高');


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

INSERT IGNORE INTO comm_rules (kind,role,rate,tier_json,note) VALUES
('reg','doctor',5.000,'','挂号费提成 5%'),
('herb','doctor',8.000,'[{"from":0,"rate":8},{"from":20000,"rate":10}]','中药费 8%，单月中药业绩 2 万以上按 10%（阶梯）'),
('drug','doctor',5.000,'','西药费提成 5%'),
('treat','doctor',10.000,'','治疗费提成 10%'),
('all','cashier',2.000,'','收费员按实收金额 2%');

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

-- ---------- login_logs ----------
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

-- ---------- sec_config ----------
CREATE TABLE IF NOT EXISTS `sec_config` (
  `k` varchar(40) NOT NULL,
  `v` varchar(255) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='安全基线配置';

-- ---------- sec_patrol ----------
-- 安全巡检台账：制度 4.1 要求"巡检记录留存、异常项写明处置结论"，此前系统里没有记录处。
-- 一条记录 = 机器采集的实况（items_json）+ 人的处置结论与签收；两者缺一记录不成立。
CREATE TABLE IF NOT EXISTS `sec_patrol` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patrol_date` date NOT NULL,
  `kind` enum('daily','weekly') NOT NULL DEFAULT 'daily',
  `items_json` text COMMENT '逐项实况：k/st(ok/warn/bad/manual)/detail',
  `abnormal_cnt` int(11) NOT NULL DEFAULT '0',
  `conclusion` varchar(500) NOT NULL DEFAULT '' COMMENT '处置结论（有异常时必须写）',
  `signed_uid` int(11) NOT NULL DEFAULT '0',
  `signed_username` varchar(40) NOT NULL DEFAULT '',
  `signed_at` datetime DEFAULT NULL,
  `auto` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1=机器采集 0=人工录入',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_date_kind` (`patrol_date`,`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='安全巡检台账（每日/每周，含异常处置结论与签收）';

-- ---------- pw_history ----------
CREATE TABLE IF NOT EXISTS `pw_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `uid` int(11) NOT NULL DEFAULT '0',
  `pw_hash` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_uid_time` (`uid`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='历史口令（只存 hash，用于"不得重复使用"校验）';

-- ========== v4: 病历自由文本库内加密（2026-12-02） ==========
-- 派生列：明文诊断算出"是否命中慢病关键词"，供 lib/followup.php 的慢病失访人群筛选。
-- 诊断列本身加密之后 SQL 不能再 REGEXP，所以把判断结果落成列。口径见 lib/clinical.php。
SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records' AND COLUMN_NAME = 'dx_chronic');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE opd_records ADD COLUMN dx_chronic tinyint(1) NOT NULL DEFAULT 0 COMMENT ''派生：诊断是否命中慢病关键词（明文算出，供人群筛选用；密文没法 REGEXP）'' AFTER dental_chart',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;

-- ========== v5: 手机号库内加密与盲索引（2026-12-03） ==========
-- 手机号是库里除病历之外最明摆着的患者标识，且有 6 处 LIKE 模糊检索依赖它。
-- 口径见 lib/phone.php：号码本体密文入库 + 整号盲索引列（等值/查重）+ 子串盲索引表（模糊检索）。
CREATE TABLE IF NOT EXISTS `phone_idx` (
  `idx_hash` char(32) NOT NULL COMMENT '子串 HMAC（数据密钥派生，域分离 phone-bidx-v1）',
  `patient_id` int(11) NOT NULL,
  `len` tinyint(4) NOT NULL DEFAULT '0' COMMENT '子串位数（3~11）',
  PRIMARY KEY (`idx_hash`,`patient_id`),
  KEY `pid` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='手机号子串盲索引：加密后仍可"输入任意 3 位以上片段"检索';

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND COLUMN_NAME = 'phone_h');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE patients ADD COLUMN phone_h char(32) NOT NULL DEFAULT '''' COMMENT ''手机号盲索引（整号 HMAC，等值/查重）'' AFTER phone',
  'SELECT 1');
PREPARE _st2 FROM @ddl; EXECUTE _st2; DEALLOCATE PREPARE _st2;

-- 密文约 60 字符，varchar(20) 装不下：不加宽会在写入时报 "Data too long for column 'phone'"
ALTER TABLE patients MODIFY COLUMN phone varchar(255) DEFAULT '' COMMENT '手机号（AES-256-GCM 密文，见 lib/phone.php）';
ALTER TABLE patients MODIFY COLUMN contact_phone varchar(255) DEFAULT NULL COMMENT '联系人电话（AES-256-GCM 密文）';

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND INDEX_NAME = 'idx_phone_h');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE patients ADD KEY idx_phone_h (phone_h)', 'SELECT 1');
PREPARE _st3 FROM @ddl; EXECUTE _st3; DEALLOCATE PREPARE _st3;

-- ========== v6: 病历结构化列库内加密（2026-12-03） ==========
-- 望诊/检查/治疗/四诊勾选/牙位图五列同样是"病情本身"（脸色、舌质、做了什么检查、哪颗牙坏了），
-- 只锁主诉诊断不锁它们，等于把诊断贴了一半在门上。口径见 lib/clinical.php 与 docs/architecture.md 第四十七章。
-- 关键前提：这几列原先是 MySQL `json` 类型，`json` 列校验内容合法性，密文 `enc:v1:…` 不是合法 JSON，
-- 写入报 "Invalid JSON text"。所以加密不是"改值"而是"换类型"——必须先换成 text（幂等判断 DATA_TYPE）。
SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'auxiliary_exam' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0, 'ALTER TABLE opd_records MODIFY COLUMN auxiliary_exam text NULL COMMENT ''检查（JSON，AES-256-GCM 密文）''', 'SELECT 1');
PREPARE _st6a FROM @ddl; EXECUTE _st6a; DEALLOCATE PREPARE _st6a;

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'treatments' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0, 'ALTER TABLE opd_records MODIFY COLUMN treatments text NULL COMMENT ''治疗（JSON，AES-256-GCM 密文）''', 'SELECT 1');
PREPARE _st6b FROM @ddl; EXECUTE _st6b; DEALLOCATE PREPARE _st6b;

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'tcm_checklist' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0, 'ALTER TABLE opd_records MODIFY COLUMN tcm_checklist text NULL COMMENT ''中医四诊勾选（JSON，密文）''', 'SELECT 1');
PREPARE _st6c FROM @ddl; EXECUTE _st6c; DEALLOCATE PREPARE _st6c;

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'dental_chart' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0, 'ALTER TABLE opd_records MODIFY COLUMN dental_chart text NULL COMMENT ''牙位图（JSON，密文）''', 'SELECT 1');
PREPARE _st6d FROM @ddl; EXECUTE _st6d; DEALLOCATE PREPARE _st6d;

-- ========== v7: 处方明细库内加密（2026-12-03） ==========
-- 「开了什么药」本身就泄露病情（抗抑郁药、抗病毒药、降糖药、避孕药），拿到库的人不用看病历，
-- 看一张处方就知道这个人大概怎么了。口径见 lib/rx_crypt.php 与 docs/architecture.md 第四十八章。
-- 剂量 doses 与金额 total 保持明文：total 要参与 SUM 汇总（工作汇总/日报/收费统计），
-- 加密会让聚合失效，而金额本身不泄露病情。
-- 关键前提：items 原先是 MySQL `json` 类型，json 列校验内容合法性，密文不是合法 JSON，
-- 写入报 "Invalid JSON text"。加密不是改值而是换类型——必须先换成 text（幂等判断 DATA_TYPE）。
-- 注意 rx_templates.items（医生模板）与 member_packages.items（卡项说明）不动。
SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions'
    AND COLUMN_NAME = 'items' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0, 'ALTER TABLE prescriptions MODIFY COLUMN items text NULL COMMENT ''处方明细（JSON 数组，AES-256-GCM 密文）''', 'SELECT 1');
PREPARE _st7 FROM @ddl; EXECUTE _st7; DEALLOCATE PREPARE _st7;

-- ========== v8: 审计记录内容禁改（2026-12-03） ==========
-- 哈希链与行签名是"事后查得出"，不是"当场改不动"。数据库层再加一道：audit_logs 的内容列
-- 一律拒绝 UPDATE，改内容只能靠"再写一行"来表达（审计只增不改）。
-- 允许改的只有 prev_hash / row_hash / row_sig 三列（链与签名的维护列，回填脚本要修正它们；
-- 它们不改"事实"，只改"事实的凭据形态"）。
-- 维护逃逸：会话变量 @yyb_audit_allow=1 时放行内容修改（默认关闭——默认拒绝才是这道约束的意义）。
-- 注意：DELIMITER 是 mysql 客户端指令，本文件要用 mysql 客户端跑（PDO 不认），
-- 且需要 log_bin_trust_function_creators=1（MySQL 开 binlog 时建触发器要求，已在 /etc/my.cnf 配置）。
DELIMITER $$
DROP TRIGGER IF EXISTS audit_logs_immutable_upd $$
CREATE TRIGGER audit_logs_immutable_upd BEFORE UPDATE ON audit_logs FOR EACH ROW
BEGIN
  IF (@yyb_audit_allow IS NULL OR @yyb_audit_allow = 0) THEN
    IF NOT (NEW.uid        <=> OLD.uid)
    OR NOT (NEW.username   <=> OLD.username)
    OR NOT (NEW.role       <=> OLD.role)
    OR NOT (NEW.action     <=> OLD.action)
    OR NOT (NEW.target_type<=> OLD.target_type)
    OR NOT (NEW.target_id  <=> OLD.target_id)
    OR NOT (NEW.visit_id   <=> OLD.visit_id)
    OR NOT (NEW.patient_id <=> OLD.patient_id)
    OR NOT (NEW.summary    <=> OLD.summary)
    OR NOT (NEW.before_json<=> OLD.before_json)
    OR NOT (NEW.after_json <=> OLD.after_json)
    OR NOT (NEW.diff_json  <=> OLD.diff_json)
    OR NOT (NEW.ip         <=> OLD.ip)
    OR NOT (NEW.created_at <=> OLD.created_at) THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'audit_logs 只增不改：内容列被改动（维护脚本请先 SET @yyb_audit_allow=1）';
    END IF;
  END IF;
END $$
DELIMITER ;

-- ========== v9: 姓名与身份证库内加密（2026-12-03） ==========
-- 病历、处方、手机号加密之后，库里最明摆着的患者标识就是姓名和身份证号。
-- 姓名 + 诊断 = 这个人得了什么病；身份证号里有出生日期、性别、户籍地。
-- 口径见 lib/name.php 与 docs/architecture.md 第五十一章。
--
-- 加密会让一批 SQL **静默失效**（不报错、结果错）：`name LIKE '%kw%'` 一条都命中不了、
-- `GROUP BY id_card` 因 AES-GCM 每次 IV 不同把同一个人拆成 N 个、`id_card<>''` 判空恒真、
-- `ORDER BY name` 变成随机序、`WHERE name=?` 等值永不命中。所以本块给三样东西：
-- 密文本体（varchar(255) 装得下）+ 整值盲索引（name_h/id_h，撑等值/分组/判空）+
-- 子串盲索引表（name_idx/id_idx，撑模糊检索）。
-- 加密不是改值而是换长度（本项目第六例）：原 varchar(50)/varchar(20) 装不下 60~90 字符的密文，
-- 不改长度会直接报 "Data too long for column 'name'"。
ALTER TABLE patients MODIFY COLUMN name varchar(255) NOT NULL COMMENT '姓名（AES-256-GCM 密文，见 lib/name.php）';
ALTER TABLE patients MODIFY COLUMN id_card varchar(255) DEFAULT '' COMMENT '身份证号（AES-256-GCM 密文，见 lib/name.php）';
ALTER TABLE patients MODIFY COLUMN contact_name varchar(255) DEFAULT NULL COMMENT '紧急联系人（AES-256-GCM 密文）';

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND COLUMN_NAME = 'name_h');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE patients ADD COLUMN name_h char(32) NOT NULL DEFAULT '''' COMMENT ''姓名盲索引（整值 HMAC，等值/分组/判空）''',
  'SELECT 1');
PREPARE _st9a FROM @ddl; EXECUTE _st9a; DEALLOCATE PREPARE _st9a;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND COLUMN_NAME = 'id_h');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE patients ADD COLUMN id_h char(32) NOT NULL DEFAULT '''' COMMENT ''证件号盲索引（整值 HMAC，等值/查重/判空）''',
  'SELECT 1');
PREPARE _st9b FROM @ddl; EXECUTE _st9b; DEALLOCATE PREPARE _st9b;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND INDEX_NAME = 'idx_name_h');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE patients ADD KEY idx_name_h (name_h)', 'SELECT 1');
PREPARE _st9c FROM @ddl; EXECUTE _st9c; DEALLOCATE PREPARE _st9c;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patients' AND INDEX_NAME = 'idx_id_h');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE patients ADD KEY idx_id_h (id_h)', 'SELECT 1');
PREPARE _st9d FROM @ddl; EXECUTE _st9d; DEALLOCATE PREPARE _st9d;

CREATE TABLE IF NOT EXISTS name_idx (
  idx_hash char(32) NOT NULL COMMENT '子串 HMAC（数据密钥派生，域分离 name-bidx-v1）',
  patient_id int(11) NOT NULL,
  len tinyint(4) NOT NULL DEFAULT '0' COMMENT '子串字数（1~6）',
  PRIMARY KEY (idx_hash, patient_id),
  KEY pid (patient_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='姓名子串盲索引：加密后仍可"输入任意片段"检索';

CREATE TABLE IF NOT EXISTS id_idx (
  idx_hash char(32) NOT NULL COMMENT '子串 HMAC（数据密钥派生，域分离 id-bidx-v1）',
  patient_id int(11) NOT NULL,
  len tinyint(4) NOT NULL DEFAULT '0' COMMENT '子串位数（4~18）',
  PRIMARY KEY (idx_hash, patient_id),
  KEY pid (patient_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='证件号子串盲索引：加密后仍可"输入任意 4 位以上片段"检索';

-- ========== v10: 预约/叫号表库内加密（2026-12-03） ==========
-- 这张表一直按"当日工作单、加密会拖垮当日排队的等值比对"的取舍留明文，但它并没有当日清理：
-- 实测 48 条预约里最早一条在 3 周前，姓名与号码长期躺在库里。病历、处方、姓名、号码都锁上之后，
-- 这张表成了唯一还敞着的一摞纸——拿到库的人翻一眼就知道"谁约过号、电话多少、身份证多少"。
--
-- 前序的取舍现在能改，靠的是盲索引：这张表没有 patient_id（只有 name/phone/id_card 的副本），
-- 所有检索都是等值（同人同日去重、查历史预约、微信端查我的预约），整值 HMAC 列就能撑住。
-- 它**不需要**子串索引表：预约列表里没有"输入 138 出所有 138 开头"这类模糊检索，
-- 所以只建 name_h/phone_h/id_h，不建 name_idx/phone_idx 那样的子串表。
-- 口径见 lib/name.php、lib/phone.php 与 docs/architecture.md 第五十三章。
--
-- 加密不是改值而是换长度（本项目第八例）：原 name varchar(50)、phone varchar(20)、
-- id_card varchar(20) 装不下 60~90 字符的密文，不改长度会直接报 "Data too long for column 'name'"。
ALTER TABLE appointments MODIFY COLUMN name varchar(255) NOT NULL DEFAULT '' COMMENT '预约人姓名（AES-256-GCM 密文，见 lib/name.php）';
ALTER TABLE appointments MODIFY COLUMN phone varchar(255) NOT NULL DEFAULT '' COMMENT '预约人电话（AES-256-GCM 密文，见 lib/phone.php）';
ALTER TABLE appointments MODIFY COLUMN id_card varchar(255) DEFAULT '' COMMENT '身份证号（AES-256-GCM 密文，见 lib/name.php）';

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = 'name_h');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE appointments ADD COLUMN name_h char(32) NOT NULL DEFAULT '''' COMMENT ''姓名盲索引（整值 HMAC，等值比对）''',
  'SELECT 1');
PREPARE _st10a FROM @ddl; EXECUTE _st10a; DEALLOCATE PREPARE _st10a;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = 'phone_h');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE appointments ADD COLUMN phone_h char(32) NOT NULL DEFAULT '''' COMMENT ''电话盲索引（整值 HMAC，等值比对）''',
  'SELECT 1');
PREPARE _st10b FROM @ddl; EXECUTE _st10b; DEALLOCATE PREPARE _st10b;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = 'id_h');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE appointments ADD COLUMN id_h char(32) NOT NULL DEFAULT '''' COMMENT ''证件号盲索引（整值 HMAC，等值/判空）''',
  'SELECT 1');
PREPARE _st10c FROM @ddl; EXECUTE _st10c; DEALLOCATE PREPARE _st10c;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND INDEX_NAME = 'idx_appt_name_h');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE appointments ADD KEY idx_appt_name_h (name_h)', 'SELECT 1');
PREPARE _st10d FROM @ddl; EXECUTE _st10d; DEALLOCATE PREPARE _st10d;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND INDEX_NAME = 'idx_appt_phone_h');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE appointments ADD KEY idx_appt_phone_h (phone_h)', 'SELECT 1');
PREPARE _st10e FROM @ddl; EXECUTE _st10e; DEALLOCATE PREPARE _st10e;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND INDEX_NAME = 'idx_appt_id_h');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE appointments ADD KEY idx_appt_id_h (id_h)', 'SELECT 1');
PREPARE _st10f FROM @ddl; EXECUTE _st10f; DEALLOCATE PREPARE _st10f;

-- ========== v11: 营销名单库内加密（2026-12-03） ==========
-- 营销名单（mkt_targets）是"发出去的副本"：逐人留痕的姓名、号码，以及按模板渲染后的正文。
-- 主档锁上之后，这 959 行副本成了最容易翻的一摞——不用解任何密文就知道"这些人是谁、电话多少、
-- 发给他什么话"。正文里的 {姓名} 渲染后就是真名，所以只锁姓名列不锁正文等于没锁。
-- 口径见 lib/mkt.php 与 docs/architecture.md 第五十四章。
--
-- 这张表不建盲索引：判重键是 (campaign_id, patient_id)（唯一键 uk_camp_pid），没有一处 SQL 拿
-- 这三列做等值或 LIKE 检索——检索全在 patients 那边做，名单只是留痕。所以只加密本体。
-- 加密不是改值，是换长度/换类型（本项目第九例）：name varchar(50)、phone varchar(20) 装不下密文，
-- content varchar(600) 装 600 字正文的密文（base64 约 840 字符 + 前缀）也装不下，故换 text。
ALTER TABLE mkt_targets MODIFY COLUMN name varchar(255) NOT NULL DEFAULT '' COMMENT '收件人姓名（AES-256-GCM 密文，见 lib/name.php）';
ALTER TABLE mkt_targets MODIFY COLUMN phone varchar(255) NOT NULL DEFAULT '' COMMENT '收件人电话（AES-256-GCM 密文，见 lib/phone.php）';
ALTER TABLE mkt_targets MODIFY COLUMN content text COMMENT '按模板渲染后的正文（密文；正文里含渲染出的姓名，只锁姓名列等于没锁）';

-- ========== v12: 会员卡项全生命周期（2026-12-02） ==========
-- 补齐四类缺失动作：余额退款、卡项退卡退款、卡项延期、会员注销前置校验，另加卡项字典维护。
-- 这些事件都要进会员流水（钱账必须可复算），所以先给 kind 补三个枚举值。
-- 为什么不塞进 adjust：adjust 是纠错工具，"今日消费/今日充值"按 kind 聚合，
-- 退款和延期混进 adjust 会让对账口径说不清；枚举值不够时加值比借道更诚实。
-- 口径见 lib/member.php 与 docs/architecture.md 第五十五章。
ALTER TABLE member_logs MODIFY `kind`
  enum('open','recharge','consume','points_earn','points_redeem','adjust','freeze','unfreeze','close','refund','pkg_refund','pkg_extend') NOT NULL;

-- ========== v13: 会员卡维护（核销明细 / 挂失补卡 / 等级手工调整）（2026-12-02） ==========
-- 核销明细此前只在审计日志里，柜台对"这张卡哪天用掉几次"翻不动；单建一张明细表。
-- 换卡号是卡本身动作，流水类型补 reissue（混进 adjust 会让消费/充值口径解释不清）。
-- 口径见 lib/member.php 与 docs/architecture.md 第五十七章。
CREATE TABLE IF NOT EXISTS `member_pkg_uses` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `times_after` int(11) NOT NULL DEFAULT '0' COMMENT '本次核销后的已用次数',
  `note` varchar(200) DEFAULT '',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`,`created_at`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卡项核销明细';

ALTER TABLE member_logs MODIFY `kind`
  enum('open','recharge','consume','points_earn','points_redeem','adjust','freeze','unfreeze','close','refund','pkg_refund','pkg_extend','reissue') NOT NULL;

-- ========== v14: 五运六气/排盘测算记录（2027-01-01） ==========
-- 测算过的出生信息与排盘结果留档：同一患者再打开自动读取最近一次，重新测算新增一条、旧记录保留可回看。
-- 口径见 lib/ 无（api.php 的 wuyun_save/wuyun_list/wuyun_get 三接口）与 docs/architecture.md 第八十四章。
CREATE TABLE IF NOT EXISTS `wuyun_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL DEFAULT '0',
  `birth` char(10) NOT NULL DEFAULT '' COMMENT '出生日期（按 cal 指定历法）',
  `cal` enum('lunar','solar') NOT NULL DEFAULT 'lunar' COMMENT '历法：lunar 农历 / solar 公历',
  `hour_idx` varchar(3) NOT NULL DEFAULT '' COMMENT '时辰序号 0~12（空=时辰未知）',
  `place` varchar(50) NOT NULL DEFAULT '' COMMENT '出生地点（城市名）',
  `solar` char(10) NOT NULL DEFAULT '' COMMENT '换算后公历日期',
  `clock` char(5) NOT NULL DEFAULT '' COMMENT '排盘钟表时间 HH:MM',
  `lon` decimal(6,2) NOT NULL DEFAULT '120.00' COMMENT '经度（真太阳时）',
  `sex` enum('male','female') NOT NULL DEFAULT 'male',
  `pan_json` longtext NOT NULL COMMENT '排盘完整结果（四柱/大运/流年/五运六气），历史快照不再重算',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient` (`patient_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='五运六气/八字排盘测算记录';
