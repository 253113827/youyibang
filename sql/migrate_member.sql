-- 有医帮 - 会员储值/积分/卡项（2026-11-30）
-- 目标：把「老客户的钱」管起来——储值余额、消费返积分、积分兑换、卡项（套餐）次数核销。
-- 口径：余额与积分的变动规则、等级判定、积分折算的唯一来源在 lib/member.php；
--       本文件只建结构。所有金额变动必须留 member_logs 一笔，账本可复算。
-- 幂等：全部 IF NOT EXISTS / INSERT IGNORE，可反复执行。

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
  `kind` enum('open','recharge','consume','points_earn','points_redeem','adjust','freeze','unfreeze','close') NOT NULL,
  `amount` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '金额变动（负=减少）',
  `points_delta` int(11) NOT NULL DEFAULT '0' COMMENT '积分变动（负=减少）',
  `balance_after` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '变动后余额（账本复算用）',
  `points_after` int(11) NOT NULL DEFAULT '0' COMMENT '变动后积分',
  `method` varchar(20) DEFAULT '' COMMENT '支付方式（充值/消费时）',
  `ref` varchar(40) DEFAULT '' COMMENT '关联单号（如 PKG123）',
  `note` varchar(500) DEFAULT '',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_card` (`card_id`,`created_at`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_kind_time` (`kind`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员储值/积分流水（账本）';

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
  KEY `idx_pkg` (`package_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员持有卡项';

-- 积分规则参数（放既有 kv 表）：每消费 1 元返多少积分、多少积分抵 1 元
INSERT IGNORE INTO `appt_settings` (`k`, `v`) VALUES ('member_points_rate', '1.00');
INSERT IGNORE INTO `appt_settings` (`k`, `v`) VALUES ('member_points_value', '100');

-- 示例卡项（有则不动）
INSERT IGNORE INTO `member_packages` (`id`, `name`, `price`, `items`, `times`, `valid_days`, `active`) VALUES
 (1, '针灸调理 10 次卡', 880.00, '针灸（含留针、艾灸辅助）每次约 40 分钟', 10, 365, 1),
 (2, '推拿理疗 5 次卡', 480.00, '颈肩腰腿推拿，每次约 30 分钟', 5, 180, 1),
 (3, '中药代煎 20 付卡', 60.00, '代煎服务 20 付（不含药费）', 20, 365, 1);
