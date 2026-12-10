/* 第六十二章 · 患者隐私剩余四列的加密列宽迁移
 *
 * 加密不是改值，是换长度（第九例的同一件事）：密文 = 7 + base64(12 + 明文 + 16)，
 * 中文按 UTF-8 3 字节算。原宽度装不下，写入会直接报 Data too long for column。
 *   followup_logs.note   varchar(500)  → 2560  （代码按 500 字截断，500 字中文 = 1500 字节 → 2047）
 *   member_logs.note     varchar(500)  → 2560  （同上）
 *   followup_tasks.reason varchar(200) → 512   （最长一条「复诊到期」约 70 字 → 311）
 *   patient_family.note  varchar(100)  → 1024  （输入侧已按 200 字截断 → 847）
 *
 * 只在宽度不足时改：MODIFY 是幂等的，重复执行不会缩小已经放宽的列（这里写死目标宽度，
 * 不写相对宽度）。
 */
ALTER TABLE followup_logs   MODIFY note   varchar(2560) NOT NULL DEFAULT '' COMMENT '随访备注（AES-256-GCM 密文）';
ALTER TABLE member_logs     MODIFY note   varchar(2560) NOT NULL DEFAULT '' COMMENT '流水备注（AES-256-GCM 密文）';
ALTER TABLE followup_tasks  MODIFY reason varchar(512)  NOT NULL DEFAULT '' COMMENT '任务原因（AES-256-GCM 密文）';
ALTER TABLE patient_family  MODIFY note   varchar(1024) NOT NULL DEFAULT '' COMMENT '家属备注（AES-256-GCM 密文）';
