/* 理疗预约与执行单（2026-11-30）
 * 设计要点：
 * 1) 项目不另建字典表——理疗项目就是 procedure_dict 里 type='treat' 的行，
 *    只补时长/默认疗程两个字段，避免「两套项目口径」（收费用一个名字、理疗用另一个名字）。
 * 2) 预约与门诊叫号分开存（therapy_appointments），因为理疗是按项目时长占床/占人的资源预约，
 *    和门诊的「几点几分看诊」不是一回事；混在一张表里必然互相污染排期。
 * 3) 执行单是疗程卡（therapy_orders）+ 逐次留痕（therapy_logs），
 *    划扣和撤销都要能复算——「这 10 次用了几次」必须能逐笔数出来。
 * 幂等写法：MySQL 5.7 没有 ADD COLUMN IF NOT EXISTS，用 information_schema 判存在性再 PREPARE。 */

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='procedure_dict' AND COLUMN_NAME='duration_min');
SET @s := IF(@c=0, 'ALTER TABLE procedure_dict ADD COLUMN duration_min int(11) NOT NULL DEFAULT 30 COMMENT ''单次占用时长（分钟）''', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='procedure_dict' AND COLUMN_NAME='course_times');
SET @s := IF(@c=0, 'ALTER TABLE procedure_dict ADD COLUMN course_times int(11) NOT NULL DEFAULT 1 COMMENT ''默认疗程次数''', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='procedure_dict' AND COLUMN_NAME='therapy');
SET @s := IF(@c=0, 'ALTER TABLE procedure_dict ADD COLUMN therapy tinyint(1) NOT NULL DEFAULT 0 COMMENT ''是否可开理疗执行单''', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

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

/* 存量治疗类项目默认可开理疗单；牙科（补牙/洗牙）不属于理疗，排除掉。
 * 不按「type='treat' 全标」一刀切：牙科项目也是 treat，一刀切会让牙椅项目跑到理疗排期里。 */
UPDATE procedure_dict SET therapy=1 WHERE type='treat' AND name NOT LIKE '%补牙%' AND name NOT LIKE '%洗牙%';
UPDATE procedure_dict SET therapy=0 WHERE name LIKE '%补牙%' OR name LIKE '%洗牙%';

/* 时长与疗程按常见项目补默认值，其余保持 30 分钟/1 次 */
UPDATE procedure_dict SET duration_min=45 WHERE type='treat' AND duration_min=30 AND name LIKE '%针灸%';
UPDATE procedure_dict SET duration_min=30 WHERE type='treat' AND duration_min=30 AND name LIKE '%推拿%';
UPDATE procedure_dict SET duration_min=60 WHERE type='treat' AND duration_min=30 AND name LIKE '%艾灸%';
