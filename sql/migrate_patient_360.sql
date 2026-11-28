-- 有医帮：门诊用户管理（患者 360 档案）数据结构扩展
-- 2026-11-28
-- 说明：patients 补齐完整档案字段；visits 补齐就诊类型与费用明细字段。

ALTER TABLE patients ADD COLUMN occupation VARCHAR(50) NULL COMMENT '职业';
ALTER TABLE patients ADD COLUMN marital ENUM('未婚','已婚','离异','丧偶','未知') DEFAULT '未知' COMMENT '婚育状况';
ALTER TABLE patients ADD COLUMN contact_name VARCHAR(50) NULL COMMENT '紧急联系人';
ALTER TABLE patients ADD COLUMN contact_phone VARCHAR(20) NULL COMMENT '联系人电话';
ALTER TABLE patients ADD COLUMN height DECIMAL(5,1) NULL COMMENT '身高cm';
ALTER TABLE patients ADD COLUMN weight DECIMAL(5,1) NULL COMMENT '体重kg';
ALTER TABLE patients ADD COLUMN blood_pressure VARCHAR(20) NULL COMMENT '血压';
ALTER TABLE patients ADD COLUMN past_history VARCHAR(1000) NULL COMMENT '既往史';
ALTER TABLE patients ADD COLUMN family_history VARCHAR(1000) NULL COMMENT '家族史';
ALTER TABLE patients ADD COLUMN source VARCHAR(50) NULL COMMENT '来源渠道';
ALTER TABLE patients ADD COLUMN tags VARCHAR(200) NULL COMMENT '标签';
ALTER TABLE patients ADD COLUMN member_level VARCHAR(20) DEFAULT '普通' COMMENT '会员等级';
ALTER TABLE patients ADD COLUMN member_card VARCHAR(30) NULL COMMENT '会员卡号';
ALTER TABLE patients ADD COLUMN first_visit_at DATETIME NULL COMMENT '首次就诊';
ALTER TABLE patients ADD COLUMN last_visit_at DATETIME NULL COMMENT '末次就诊';
ALTER TABLE patients ADD COLUMN birthdate_est TINYINT(1) DEFAULT 0 COMMENT '出生日期是否为推算值';

ALTER TABLE visits ADD COLUMN visit_type ENUM('初诊','复诊','未知') DEFAULT '未知' COMMENT '初复诊';
ALTER TABLE visits ADD COLUMN herb_fee DECIMAL(8,2) DEFAULT 0.00 COMMENT '草药费';
ALTER TABLE visits ADD COLUMN treat_fee DECIMAL(8,2) DEFAULT 0.00 COMMENT '治疗费';
ALTER TABLE visits ADD COLUMN drug_fee DECIMAL(8,2) DEFAULT 0.00 COMMENT '西成药费';
ALTER TABLE visits ADD COLUMN total_fee DECIMAL(8,2) DEFAULT 0.00 COMMENT '费用合计';
ALTER TABLE visits ADD COLUMN clinic_name VARCHAR(80) NULL COMMENT '门店';
ALTER TABLE visits ADD COLUMN clinic_id INT NULL COMMENT '门店ID';
ALTER TABLE visits ADD COLUMN source VARCHAR(20) DEFAULT 'opd' COMMENT '数据来源 opd/his';
ALTER TABLE visits ADD INDEX idx_patient_date (patient_id, registered_at);
ALTER TABLE visits ADD INDEX idx_source (source);
