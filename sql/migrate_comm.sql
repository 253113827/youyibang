/* 业绩提成（2026-12-01）
 * ABC 有「业绩提成」一档：按项目/人员设提成比例（含阶梯），按月核算到人、审核发放。
 * 本项目原先只有业绩报表（收入多少），没有"这笔收入里谁该拿多少"——提成一直靠 Excel 手算。
 *
 * 口径取舍：
 *  - 提成基数与业绩报表同一来源（visits 的已完成就诊费用构成 reg/herb/drug/treat），
 *    这样提成基数合计能和报表收入逐项对账，不会出现"报表 8.4 万、提成基数 9.1 万"这种没人解释得清的事；
 *  - 医生按就诊归属医生（visits.doctor_id）计提，收费员按收费单（charge_orders.operator）计提——
 *    历史数据几乎没有收费单（2026-11 之前只有 1 张），所以收费员提成早期为 0 属正常，不是算错了；
 *  - 退费冲减：就诊 pay_status='refunded' 的费用从原归属人身上扣掉，收费单 status='refunded' 同理；
 *  - 阶梯（tier_json）按"同一人在本期间该项目上的毛额基数"取档（如中药费单月 5.5 万 → 取 10% 档），
 *    配了阶梯就按阶梯，没配才用固定比例。 */

SET @db := DATABASE();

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
