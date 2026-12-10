/* 有医帮 - 权限与审计（阶段二第 5 项）
 * 1) users 增 role/real_name/active/last_login_at —— 支持多账号与角色矩阵
 * 2) audit_logs —— 操作留痕：谁、什么时间、对哪张病历/处方/单据、前后值、差异、IP
 * 幂等：列/索引均用 information_schema 判断后 PREPARE 执行（MySQL 5.7 无 ADD COLUMN IF NOT EXISTS）。 */

/* ---------- users 扩展 ---------- */
SET @db := DATABASE();

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE users ADD COLUMN role ENUM(\'admin\',\'doctor\',\'cashier\',\'pharmacy\',\'assistant\') NOT NULL DEFAULT \'doctor\'','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='users' AND COLUMN_NAME='role');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE users ADD COLUMN real_name VARCHAR(50) NULL','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='users' AND COLUMN_NAME='real_name');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE users ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='users' AND COLUMN_NAME='active');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='users' AND COLUMN_NAME='last_login_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* 现有唯一账号升级为管理员（幂等） */
UPDATE users SET role='admin', real_name=IFNULL(NULLIF(real_name,''),'管理员') WHERE id=1;

/* ---------- 审计日志 ---------- */
CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uid INT NOT NULL DEFAULT 0,
    username VARCHAR(50) NOT NULL DEFAULT '',
    role VARCHAR(20) NOT NULL DEFAULT '',
    action VARCHAR(40) NOT NULL,
    target_type VARCHAR(30) NOT NULL DEFAULT '',
    target_id VARCHAR(40) NOT NULL DEFAULT '',
    visit_id INT NOT NULL DEFAULT 0,
    patient_id INT NOT NULL DEFAULT 0,
    summary VARCHAR(255) NOT NULL DEFAULT '',
    before_json MEDIUMTEXT NULL,
    after_json MEDIUMTEXT NULL,
    diff_json MEDIUMTEXT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_created (created_at),
    KEY idx_uid (uid, created_at),
    KEY idx_action (action),
    KEY idx_target (target_type, target_id),
    KEY idx_visit (visit_id),
    KEY idx_patient (patient_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
