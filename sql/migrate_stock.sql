/* 药品库存台账（阶段一第 2 项）
 * 目标：批次+效期管理、出入库流水可追溯、低库存与近效期预警、盘点调整。
 * 口径：drug_dict.stock 为当前库存汇总（由流水驱动，不允许直接改）；批次 remain 为可发数量。
 * 说明：MySQL 5.7 无 ADD COLUMN IF NOT EXISTS，改走 information_schema 判断，脚本可重复执行。
 */

CREATE TABLE IF NOT EXISTS stock_batches (
  id INT AUTO_INCREMENT PRIMARY KEY,
  drug_id INT NOT NULL,
  batch_no VARCHAR(40) NOT NULL DEFAULT '',
  supplier VARCHAR(60) DEFAULT '',
  qty DECIMAL(10,2) NOT NULL DEFAULT 0,
  remain DECIMAL(10,2) NOT NULL DEFAULT 0,
  cost_price DECIMAL(10,4) NOT NULL DEFAULT 0,
  expire_date DATE NULL,
  in_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  operator VARCHAR(40) DEFAULT '',
  KEY idx_drug_remain (drug_id, remain),
  KEY idx_expire (expire_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_moves (
  id INT AUTO_INCREMENT PRIMARY KEY,
  drug_id INT NOT NULL,
  batch_id INT NULL,
  type ENUM('in','dispense','dispense_return','use','loss','adjust','return_supplier') NOT NULL,
  qty DECIMAL(10,2) NOT NULL DEFAULT 0,
  before_stock DECIMAL(10,2) NOT NULL DEFAULT 0,
  after_stock DECIMAL(10,2) NOT NULL DEFAULT 0,
  ref_type VARCHAR(20) DEFAULT '',
  ref_id INT NULL,
  note VARCHAR(200) DEFAULT '',
  operator VARCHAR(40) DEFAULT '',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  KEY idx_drug_time (drug_id, created_at),
  KEY idx_ref (ref_type, ref_id),
  KEY idx_type_time (type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* 库存改为小数（中药按克计量），并补低库存阈值字段 */
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='drug_dict' AND COLUMN_NAME='min_stock');
SET @sql := IF(@c > 0, 'SELECT 1',
  'ALTER TABLE drug_dict ADD COLUMN min_stock DECIMAL(10,2) NOT NULL DEFAULT 0');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

ALTER TABLE drug_dict MODIFY stock DECIMAL(10,2) NOT NULL DEFAULT 0;

SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='drug_dict' AND INDEX_NAME='idx_stock');
SET @sql := IF(@c > 0, 'SELECT 1', 'ALTER TABLE drug_dict ADD INDEX idx_stock (stock)');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
