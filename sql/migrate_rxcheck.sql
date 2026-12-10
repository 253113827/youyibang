/* 处方审核留痕（2026-12-01）
 * 一张审核记录一行：哪次就诊、多少味药、几项必须看一眼（stop）、几项提示（warn）、明细。
 * 明细只存 stop 项（warn 太多会把日志刷满），存 JSON 便于回看当时提示了什么。
 * 目的不是拦人，而是出事时能回答「当时系统提示过吗、医生看到没有」。 */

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
