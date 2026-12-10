/* 收费结算基础（阶段一第 1 项）
 * 目标：处方/检查/治疗 → 待收费单 → 收款（多支付方式）→ 退费 → 日结，形成可审计闭环。
 * 口径：金额一律 DECIMAL(10,2)；单据状态机 pending→paid→refunded，void 仅限未收款单。
 */

CREATE TABLE IF NOT EXISTS charge_orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_no VARCHAR(24) NOT NULL,
  visit_id INT NOT NULL,
  patient_id INT NOT NULL,
  total DECIMAL(10,2) NOT NULL DEFAULT 0,
  paid DECIMAL(10,2) NOT NULL DEFAULT 0,
  change_amt DECIMAL(10,2) NOT NULL DEFAULT 0,
  status ENUM('pending','paid','refunded','void') NOT NULL DEFAULT 'pending',
  pay_method ENUM('cash','wechat','alipay','card','insurance','other') NULL,
  operator VARCHAR(40) DEFAULT '',
  paid_at DATETIME NULL,
  refund_at DATETIME NULL,
  refund_reason VARCHAR(200) DEFAULT '',
  remark VARCHAR(200) DEFAULT '',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_order_no (order_no),
  KEY idx_visit (visit_id),
  KEY idx_patient (patient_id),
  KEY idx_status_time (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS charge_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  kind ENUM('reg','herb','drug','infusion','treat','exam','other') NOT NULL DEFAULT 'other',
  ref_id INT NULL,
  name VARCHAR(120) NOT NULL,
  spec VARCHAR(120) DEFAULT '',
  qty DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price DECIMAL(10,2) NOT NULL DEFAULT 0,
  amount DECIMAL(10,2) NOT NULL DEFAULT 0,
  KEY idx_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* 日结台账：一天一行，关账后不可重关（重复关账走覆盖校验） */
CREATE TABLE IF NOT EXISTS cashier_days (
  id INT AUTO_INCREMENT PRIMARY KEY,
  day DATE NOT NULL,
  orders_cnt INT NOT NULL DEFAULT 0,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  refund_cnt INT NOT NULL DEFAULT 0,
  refund_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  by_method JSON NULL,
  operator VARCHAR(40) DEFAULT '',
  closed_at DATETIME NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* 就诊收费状态：未收费/已收费/已退费。默认 unpaid，历史就诊按 total_fee>0 且已完诊者补 paid 由数据修正脚本单独处理。
 * MySQL 5.7 无 ADD COLUMN IF NOT EXISTS，改走 information_schema 判断，保证脚本可重复执行。 */
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='visits' AND COLUMN_NAME='pay_status');
SET @sql := IF(@has_col > 0, 'SELECT 1',
  'ALTER TABLE visits ADD COLUMN pay_status ENUM(''unpaid'',''paid'',''refunded'') NOT NULL DEFAULT ''unpaid''');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @has_idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='visits' AND INDEX_NAME='idx_pay_status');
SET @sql := IF(@has_idx > 0, 'SELECT 1',
  'ALTER TABLE visits ADD INDEX idx_pay_status (pay_status, registered_at)');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
