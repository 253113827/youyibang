/* 营销触达（2026-12-01）
 * ABC 有「会员营销 / 短信群发 / 客户关怀」一档：选人群、发消息、看到店转化。
 * 本系统原先只有「随访任务」——一条一条打电话，没有"批量触达"和"效果归因"。
 * 这里补三件：人群筛选与预估 → 活动批量触达（多渠道队列）→ 触达后到店转化归因。
 *
 * 口径取舍：
 *  - 人群用聚合 SQL 算（按就诊次数/累计消费/末次就诊间隔/会员等级/标签筛），不把患者明细拉进 PHP 循环；
 *  - 渠道不假装直连网关：站内信立即送达（患者自助查询可读），短信/微信落"待发队列"，
 *    出口是「导出 CSV 交服务商」或「走 webhook 推给网关订阅方」，导出/推送后才标记已发；
 *  - 转化归因只认"触达之后"的就诊（sent_at 之后的 30 天内），不把触达前的消费算成活动效果。 */

SET @db := DATABASE();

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
