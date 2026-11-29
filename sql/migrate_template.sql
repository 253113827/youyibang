/* 有医帮 - 病历与处方模板体系（阶段二第 1 项）
 * 一份模板 = 病历要点（主诉/现病史/体格检查/望诊/诊断/注意事项）+ 处方/辅助检查/治疗项目。
 * 应用模板时填充接诊表单，不直接写库，避免覆盖医生正在编辑的内容。
 * 脚本可重复执行（MySQL 5.7 无 CREATE TABLE IF NOT EXISTS 之外的 DDL 幂等语法，
 * 但 CREATE TABLE IF NOT EXISTS 本身幂等，故整段可反复执行）。 */

CREATE TABLE IF NOT EXISTS opd_templates (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    doctor_id INT NOT NULL DEFAULT 1,
    name VARCHAR(80) NOT NULL,
    category VARCHAR(40) NOT NULL DEFAULT '',
    chief_complaint TEXT,
    present_illness TEXT,
    physical_exam TEXT,
    inspection MEDIUMTEXT,
    diagnosis TEXT,
    notes TEXT,
    rx_items MEDIUMTEXT,
    aux MEDIUMTEXT,
    treatments MEDIUMTEXT,
    use_cnt INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_doc_cat (doctor_id, category),
    KEY idx_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
