-- 安全巡检台账（2026-12-02）
-- 制度 4.1 写着"巡检记录留存、异常项写明处置结论"，此前系统里没有地方记——记录只在运维脑子里。
-- 口径见 lib/patrol.php：机器采集实况 + 人的处置结论与签收，两者缺一这条记录不成立。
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
