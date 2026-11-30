/* 连锁多门店（2026-12-01）
 * ABC 有「连锁门店/多机构」一档：总部看各店数据、各店独立接诊收费。
 * 本项目原先只有 visits.clinic_name/clinic_id 两个从 HIS 导入时顺手写进去的字段，
 * 既没有门店档案表，也没有任何代码按门店过滤——多店数据全混在一起，等于没有多店。
 * 本轮建门店档案 + 归属字段 + 默认门店回填（历史数据归到本店，不产生"无主"数据）。 */

SET @db := DATABASE();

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

/* users.clinic_id：人员归属门店。没有归属的人只能看本店（admin 例外，可切任意店） */
SET @s := (SELECT IF(COUNT(*)=0,
    'ALTER TABLE users ADD COLUMN clinic_id int(11) NOT NULL DEFAULT 0 COMMENT ''归属门店（0=未归属）''',
    'SELECT 1')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='users' AND COLUMN_NAME='clinic_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* patients.clinic_id：患者是门店的资产，建档门店必须记下来（跨店就诊时才知道是谁的客户） */
SET @s := (SELECT IF(COUNT(*)=0,
    'ALTER TABLE patients ADD COLUMN clinic_id int(11) NOT NULL DEFAULT 0 COMMENT ''建档门店''',
    'SELECT 1')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='patients' AND COLUMN_NAME='clinic_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* visits.clinic_id 早已存在（HIS 导入时写入），这里只补索引：按门店+日期查队列/统计是高频路径 */
SET @s := (SELECT IF(COUNT(*)=0,
    'ALTER TABLE visits ADD INDEX idx_clinic_date (clinic_id, registered_at)',
    'SELECT 1')
  FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='visits' AND INDEX_NAME='idx_clinic_date');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* 默认门店：本店。历史数据一律归到它，避免出现 clinic_id=0 的"无主"数据（按门店过滤时会被漏掉） */
INSERT INTO `clinics` (`code`, `name`, `short_name`, `kind`, `license_no`, `org_code`, `status`, `note`)
SELECT 'YYB-001', '有医帮中医门诊（总店）', '总店', 'direct', '', 'YYB-CLINIC-001', 'active', '迁移时自动建的本店'
WHERE NOT EXISTS (SELECT 1 FROM `clinics`);

/* 历史导入数据里已经带着外部门店 id（HIS 的门店编号）与门店名：
 * 不能一律塞到本店——那会把别的门店的 3000 多条历史就诊"搬"到本店来，按门店过滤时就串店了。
 * 这里按原 id 补建门店档案（编码用 HIS-xxxx 标明来源），保留原始归属。 */
INSERT INTO `clinics` (`id`, `code`, `name`, `short_name`, `kind`, `status`, `note`)
SELECT v.clinic_id, CONCAT('HIS-', LPAD(v.clinic_id, 4, '0')), MAX(v.clinic_name), '', 'direct', 'active', '迁移自历史导入数据（保留原门店 id）'
FROM `visits` v
WHERE v.clinic_id > 0 AND v.clinic_name IS NOT NULL AND v.clinic_name <> ''
  AND NOT EXISTS (SELECT 1 FROM `clinics` c WHERE c.id = v.clinic_id)
GROUP BY v.clinic_id;

UPDATE `patients` SET `clinic_id`=1 WHERE `clinic_id`=0 OR `clinic_id` IS NULL;
UPDATE `visits`   SET `clinic_id`=1 WHERE `clinic_id`=0 OR `clinic_id` IS NULL;

/* 患者归属：历史患者没有建档门店信息，按「最近一次就诊的门店」归属——
 * 这是唯一能推断的依据；不推的话所有患者都会挂在本店，按门店查患者等于没过滤。 */
UPDATE `patients` p
JOIN (SELECT v.patient_id, SUBSTRING_INDEX(GROUP_CONCAT(v.clinic_id ORDER BY v.registered_at DESC, v.id DESC), ',', 1) cid
      FROM `visits` v WHERE v.clinic_id > 0 GROUP BY v.patient_id) x ON x.patient_id = p.id
SET p.clinic_id = x.cid;
UPDATE `users`    SET `clinic_id`=1 WHERE `clinic_id`=0 OR `clinic_id` IS NULL;
