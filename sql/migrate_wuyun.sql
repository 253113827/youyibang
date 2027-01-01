/* 五运六气/八字排盘测算记录（留档 + 复开自动读取最近一次）
 * 需求：点击「开始测算」后保存出生信息与排盘结果；同一患者再打开直接显示上次测算内容；
 *       重新测算则新增一条，历史记录保留可回看（不覆盖旧结果，避免"排错了也不知道原来是什么"）。
 * 做法：整份 pan（含五运六气）JSON 落库留档，读取时直接渲染快照，不重算——流年盘以测算当日为准，
 *       多年后回看仍是当时的结论。表结构幂等（IF NOT EXISTS），db.sql 同步。 */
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
