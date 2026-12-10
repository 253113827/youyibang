-- 有医帮 · 数据导入中心（上传即补充 / 查重 / 冗余留档）
-- 目标库：youyibang

/* 1) 就诊表增加「额外字段」冗余列：无法映射的原始列按 JSON 原样保存，不丢弃 */
ALTER TABLE visits ADD COLUMN extra_json JSON NULL;

/* 2) 导入批次台账 */
CREATE TABLE IF NOT EXISTS import_batches (
  id INT AUTO_INCREMENT PRIMARY KEY,
  filename VARCHAR(255) NOT NULL,
  file_sha VARCHAR(64) DEFAULT NULL,
  file_size INT DEFAULT NULL,
  sheet VARCHAR(120) DEFAULT NULL,
  headers_json JSON DEFAULT NULL,
  mapping_json JSON DEFAULT NULL,
  rows_total INT DEFAULT 0,
  rows_new INT DEFAULT 0,
  rows_dup INT DEFAULT 0,
  rows_invalid INT DEFAULT 0,
  rows_extra INT DEFAULT 0,
  fee_new DECIMAL(14,2) DEFAULT 0,
  new_patients INT DEFAULT 0,
  status VARCHAR(20) DEFAULT 'done',
  note TEXT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME DEFAULT NULL,
  KEY idx_sha (file_sha),
  KEY idx_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* 3) 逐行留档：原始行 + 指纹 + 处理结论 + 冗余字段（任何一行都不会丢） */
CREATE TABLE IF NOT EXISTS import_rows (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  batch_id INT NOT NULL,
  row_no INT DEFAULT NULL,
  fingerprint VARCHAR(64) DEFAULT NULL,
  status VARCHAR(16) DEFAULT NULL,   -- new / dup / invalid
  reason VARCHAR(255) DEFAULT NULL,
  patient_id INT DEFAULT NULL,
  visit_id INT DEFAULT NULL,
  raw_json JSON DEFAULT NULL,
  extra_json JSON DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  KEY idx_batch (batch_id),
  KEY idx_fp (fingerprint),
  KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
