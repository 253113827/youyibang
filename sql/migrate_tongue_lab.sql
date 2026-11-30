/* AI 舌诊结构化 + 检验结构化（2026-12-01）
 * ABC 有「AI 舌诊」和「检验结构化」两档：
 *  - 舌诊：拍舌象照片，AI 给出舌质/舌苔/舌形等特征与证型倾向，医生确认后写入病历；
 *  - 检验：化验单按项目录入结果，按参考区间自动判高低与危急值，异常项汇总成摘要进病历。
 * 本系统原先只有「舌质/舌苔两个自由文本输入框」和「化验单当图片存一句 AI 文本」，没有结构、没法判读、没法回看趋势。 */

SET @db := DATABASE();

CREATE TABLE IF NOT EXISTS `tongue_dx` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL DEFAULT '0',
  `image_path` varchar(255) NOT NULL DEFAULT '' COMMENT '舌象照片相对路径',
  `ai_raw` text COMMENT 'AI 原始输出（留痕，便于复核）',
  `tongue_body` varchar(30) NOT NULL DEFAULT '' COMMENT '舌质（淡红/红/绛/淡白/紫暗…）',
  `tongue_coat` varchar(30) NOT NULL DEFAULT '' COMMENT '舌苔（薄白/白腻/黄腻/少苔…）',
  `coat_color` varchar(20) NOT NULL DEFAULT '' COMMENT '苔色（白/黄/灰黑）',
  `tongue_shape` varchar(30) NOT NULL DEFAULT '' COMMENT '舌形（胖大/齿痕/瘦薄/裂纹…）',
  `moisture` varchar(20) NOT NULL DEFAULT '' COMMENT '润燥（润/燥/滑）',
  `vessels` varchar(30) NOT NULL DEFAULT '' COMMENT '舌下络脉（正常/迂曲/紫暗怒张）',
  `features` varchar(500) NOT NULL DEFAULT '' COMMENT '特征要点（顿号分隔）',
  `syndrome` varchar(80) NOT NULL DEFAULT '' COMMENT '证型倾向',
  `syndrome_reason` varchar(300) NOT NULL DEFAULT '' COMMENT '判断依据',
  `confidence` varchar(20) NOT NULL DEFAULT '' COMMENT '把握度（较可能/可能/需结合四诊）',
  `doctor_note` varchar(300) NOT NULL DEFAULT '' COMMENT '医生修正说明',
  `adopted` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否已写入病历',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_pid` (`patient_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI 舌诊结构化记录';

CREATE TABLE IF NOT EXISTS `lab_items` (
  `code` varchar(20) NOT NULL COMMENT '项目编码（WBC/HGB/ALT…）',
  `name` varchar(60) NOT NULL COMMENT '项目名称',
  `unit` varchar(20) NOT NULL DEFAULT '' COMMENT '单位',
  `ref_low` decimal(12,3) DEFAULT NULL COMMENT '参考下限',
  `ref_high` decimal(12,3) DEFAULT NULL COMMENT '参考上限',
  `ref_text` varchar(80) NOT NULL DEFAULT '' COMMENT '参考区间文本（展示用，含性别/年龄说明）',
  `crit_low` decimal(12,3) DEFAULT NULL COMMENT '危急值下限',
  `crit_high` decimal(12,3) DEFAULT NULL COMMENT '危急值上限',
  `category` varchar(20) NOT NULL DEFAULT '常规' COMMENT '类别（血常规/生化/血脂/血糖/炎症/电解质…）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`code`),
  KEY `idx_cat` (`category`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='检验项目字典（参考区间与危急值）';

CREATE TABLE IF NOT EXISTS `lab_results` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `visit_id` int(11) NOT NULL DEFAULT '0',
  `patient_id` int(11) NOT NULL DEFAULT '0',
  `lab_name` varchar(60) NOT NULL DEFAULT '' COMMENT '检验单名称（如 血常规）',
  `item_code` varchar(20) NOT NULL DEFAULT '',
  `item_name` varchar(60) NOT NULL DEFAULT '',
  `value` decimal(12,3) DEFAULT NULL,
  `value_text` varchar(40) NOT NULL DEFAULT '' COMMENT '定性结果（阴性/阳性）或原样文本',
  `unit` varchar(20) NOT NULL DEFAULT '',
  `ref_text` varchar(80) NOT NULL DEFAULT '' COMMENT '当时的参考区间快照（字典改了历史仍可解释）',
  `flag` enum('normal','high','low','crit_high','crit_low') NOT NULL DEFAULT 'normal',
  `tested_at` date DEFAULT NULL,
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visit` (`visit_id`),
  KEY `idx_pid` (`patient_id`,`tested_at`),
  KEY `idx_flag` (`flag`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='检验结果（结构化，含异常标记）';

INSERT IGNORE INTO lab_items (code,name,unit,ref_low,ref_high,ref_text,crit_low,crit_high,category) VALUES
('WBC','白细胞计数','×10^9/L',4.000,10.000,'成人 4.0-10.0',2.000,30.000,'血常规'),
('NEUT','中性粒细胞百分比','%',40.000,75.000,'成人 40-75',NULL,NULL,'血常规'),
('RBC','红细胞计数','×10^12/L',4.000,5.500,'成人 4.0-5.5',NULL,NULL,'血常规'),
('HGB','血红蛋白','g/L',120.000,160.000,'成人 120-160',70.000,NULL,'血常规'),
('PLT','血小板计数','×10^9/L',100.000,300.000,'成人 100-300',30.000,1000.000,'血常规'),
('ALT','丙氨酸氨基转移酶','U/L',7.000,40.000,'成人 7-40',NULL,NULL,'生化'),
('AST','天门冬氨酸氨基转移酶','U/L',13.000,35.000,'成人 13-35',NULL,NULL,'生化'),
('CR','肌酐','μmol/L',44.000,106.000,'成人 44-106',NULL,NULL,'生化'),
('BUN','尿素氮','mmol/L',2.900,8.200,'成人 2.9-8.2',NULL,NULL,'生化'),
('UA','尿酸','μmol/L',150.000,420.000,'成人 150-420',NULL,NULL,'生化'),
('TC','总胆固醇','mmol/L',NULL,5.200,'成人 <5.2',NULL,NULL,'血脂'),
('TG','甘油三酯','mmol/L',NULL,1.700,'成人 <1.7',NULL,NULL,'血脂'),
('LDL','低密度脂蛋白胆固醇','mmol/L',NULL,3.400,'成人 <3.4',NULL,NULL,'血脂'),
('HDL','高密度脂蛋白胆固醇','mmol/L',1.000,NULL,'成人 >1.0',NULL,NULL,'血脂'),
('GLU','空腹血糖','mmol/L',3.900,6.100,'成人 3.9-6.1',2.800,16.700,'血糖'),
('HBA1C','糖化血红蛋白','%',4.000,6.000,'成人 4.0-6.0',NULL,NULL,'血糖'),
('CRP','C 反应蛋白','mg/L',NULL,10.000,'成人 <10',NULL,NULL,'炎症'),
('ESR','红细胞沉降率','mm/h',NULL,20.000,'成人 <20',NULL,NULL,'炎症'),
('TSH','促甲状腺激素','mIU/L',0.270,4.200,'成人 0.27-4.2',NULL,NULL,'内分泌'),
('K','血钾','mmol/L',3.500,5.300,'成人 3.5-5.3',2.500,6.500,'电解质'),
('NA','血钠','mmol/L',137.000,147.000,'成人 137-147',120.000,160.000,'电解质');
