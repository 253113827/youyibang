/* 有医帮 - 客户自动分析与随访（客户维护）闭环
 * 背景：此前客户维度只有「沉睡患者列表」与「复诊周期统计」两个静态视图，
 *       没有任务、没有触达动作、没有记录、没有闭环——客户维护全靠医生记忆。
 * 本迁移建三张表，构成「自动分层 → 生成随访任务 → 记录触达 → 到诊自动闭环」链路：
 *   1) followup_tasks 随访任务（含 open_key 幂等去重，同一患者同一分层只留一条未关闭任务）
 *   2) followup_logs  触达记录（方式/结果/备注/下次约定，逐条留痕）
 *   3) followup_scans 扫描批次（每次自动分析留批次号，便于回看「这批任务是怎么来的」）
 * 幂等：建表用 IF NOT EXISTS，重复执行不报错。
 * 说明：open_key 由 PHP 维护（写入时置 'pid-kind'，关闭时置 NULL），
 *       唯一索引对 NULL 不生效，因此已关闭任务不会阻塞后续再次生成。 */

/* ---------- 扫描批次 ---------- */
CREATE TABLE IF NOT EXISTS followup_scans (
    id INT NOT NULL AUTO_INCREMENT,
    batch VARCHAR(20) NOT NULL,
    uid INT NOT NULL DEFAULT 0,
    username VARCHAR(50) NOT NULL DEFAULT '',
    created_cnt INT NOT NULL DEFAULT 0,
    skipped_cnt INT NOT NULL DEFAULT 0,
    layer_json TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_batch (batch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ---------- 随访任务 ---------- */
CREATE TABLE IF NOT EXISTS followup_tasks (
    id INT NOT NULL AUTO_INCREMENT,
    patient_id INT NOT NULL,
    kind VARCHAR(20) NOT NULL COMMENT '分层类型 lost/risk/due/chronic/no_return/vip_lost',
    reason VARCHAR(200) NOT NULL DEFAULT '' COMMENT '触发原因（自动生成时写明依据）',
    due_date DATE NULL COMMENT '应随访日期',
    status VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending/contacted/booked/arrived/lost/closed',
    assignee_uid INT NOT NULL DEFAULT 0,
    batch VARCHAR(20) NOT NULL DEFAULT '',
    open_key VARCHAR(40) NULL COMMENT '未关闭任务的去重键 pid-kind',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    closed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_open (open_key),
    KEY idx_status (status),
    KEY idx_pid (patient_id),
    KEY idx_kind (kind),
    KEY idx_due (due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ---------- 触达记录 ---------- */
CREATE TABLE IF NOT EXISTS followup_logs (
    id INT NOT NULL AUTO_INCREMENT,
    task_id INT NOT NULL DEFAULT 0,
    patient_id INT NOT NULL,
    method VARCHAR(20) NOT NULL DEFAULT '电话' COMMENT '电话/微信/短信/到店/其他',
    result VARCHAR(20) NOT NULL DEFAULT '' COMMENT '已联系/未接/空号/已预约/已到诊/拒绝/其他',
    note VARCHAR(500) NOT NULL DEFAULT '',
    next_date DATE NULL COMMENT '约定下次联系或就诊日期',
    auto TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否系统自动写入（到诊闭环）',
    uid INT NOT NULL DEFAULT 0,
    username VARCHAR(50) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_tid (task_id),
    KEY idx_pid (patient_id),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
