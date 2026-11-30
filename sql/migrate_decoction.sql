-- 有医帮 - 代煎与快递（2026-11-30）
-- 目标：饮片处方收款后进入代煎流程（浸泡→煎制→包装→待取/待发→发货→完成），
--       并支持快递发货登记与全程留痕。
-- 口径：状态机、代煎费、发货校验的唯一来源在 lib/decoction.php，本文件只建结构。
-- 幂等：全部 IF NOT EXISTS；可反复执行。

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

-- 代煎单价（元/付）：放既有 kv 表，避免为单个数值再开配置表
INSERT IGNORE INTO `appt_settings` (`k`, `v`) VALUES ('decoction_unit_fee', '3.00');
