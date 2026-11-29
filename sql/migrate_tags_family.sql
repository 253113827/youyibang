/* 有医帮 - 患者标签与家庭档案（阶段二第 4 项）
 * 1) patient_tags      标签字典（名称唯一，分类、颜色、备注）
 * 2) patient_tag_links 患者-标签关联（唯一约束防重复打标）
 * 3) patient_family    家庭关系（一条记录表示「甲 的 某关系 是 乙」）
 * 兼容：patients.tags 字段保留为展示缓存，打标/去标时由关联表重写，避免两套口径分叉。
 * 幂等：建表用 IF NOT EXISTS，初始标签用 ON DUPLICATE KEY UPDATE。 */

/* ---------- 标签字典 ---------- */
CREATE TABLE IF NOT EXISTS patient_tags (
    id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(30) NOT NULL,
    category VARCHAR(20) NOT NULL DEFAULT '自定义',
    color VARCHAR(20) NOT NULL DEFAULT '',
    note VARCHAR(120) NOT NULL DEFAULT '',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_tag_name (name),
    KEY idx_tag_cat (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ---------- 患者-标签关联 ---------- */
CREATE TABLE IF NOT EXISTS patient_tag_links (
    id INT NOT NULL AUTO_INCREMENT,
    patient_id INT NOT NULL,
    tag_id INT NOT NULL,
    uid INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_pt (patient_id, tag_id),
    KEY idx_pt_tag (tag_id),
    KEY idx_pt_pid (patient_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ---------- 家庭关系 ---------- */
CREATE TABLE IF NOT EXISTS patient_family (
    id INT NOT NULL AUTO_INCREMENT,
    patient_id INT NOT NULL,
    member_id INT NOT NULL,
    relation VARCHAR(20) NOT NULL DEFAULT '其他',
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    note VARCHAR(100) NOT NULL DEFAULT '',
    uid INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_fam (patient_id, member_id),
    KEY idx_fam_pid (patient_id),
    KEY idx_fam_mid (member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ---------- 初始标签 ---------- */
INSERT INTO patient_tags (name, category, color, note) VALUES
 ('慢病管理', '慢病', '#e53935', '长期随访、需定期复诊'),
 ('高血压', '慢病', '#e53935', ''),
 ('糖尿病', '慢病', '#e53935', ''),
 ('长期复诊', '复诊', '#ef6c00', '复诊频次高'),
 ('高价值', '价值', '#8e24aa', '累计消费较高'),
 ('待回访', '服务', '#1565c0', '治疗后需回访'),
 ('转介绍', '来源', '#00897b', '由他人介绍到诊'),
 ('家庭共用', '家庭', '#5e35b1', '同一家庭共用联系人'),
 ('儿童', '人群', '#43a047', ''),
 ('高龄', '人群', '#6d4c41', '70 岁以上'),
 ('孕产', '人群', '#d81b60', '孕期/产后'),
 ('药物过敏', '安全', '#c62828', '有明确过敏史，开方前必看')
ON DUPLICATE KEY UPDATE category = VALUES(category), color = VALUES(color), note = VALUES(note);
