/* 经营日报（2026-12-01）
 * 日报是"每天该看的数字"，所以要留档：每天一份，可回看、可补发。
 * 口径数字不落死值，只落生成那一刻的完整载荷（payload），
 * 之后库里有修正（补录病历、退费）也能从载荷看出"当时报的是多少"，不会和今天的数字混淆。 */

SET @db := DATABASE();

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

INSERT IGNORE INTO appt_settings (k,v) VALUES ('daily_push_on','0');
INSERT IGNORE INTO appt_settings (k,v) VALUES ('daily_push_time','08:30');
INSERT IGNORE INTO appt_settings (k,v) VALUES ('daily_push_note','');
