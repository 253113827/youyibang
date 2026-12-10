/* 发药与退药（阶段一第 3 项）
 * 规则：仅已收款就诊可发药（三单核销前提）；发药按处方逐味扣批次库存；退药按原批次回补。
 * 中药发药量 = 每剂量 × 剂数（与收费口径一致）；西药/输液 = 处方数量。
 */

CREATE TABLE IF NOT EXISTS dispense_orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  visit_id INT NOT NULL,
  patient_id INT NOT NULL,
  charge_order_id INT NULL,
  status ENUM('pending','issued','returned') NOT NULL DEFAULT 'pending',
  operator VARCHAR(40) DEFAULT '',
  issued_at DATETIME NULL,
  returned_at DATETIME NULL,
  return_reason VARCHAR(200) DEFAULT '',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  KEY idx_visit (visit_id),
  KEY idx_status_time (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dispense_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  prescription_id INT NULL,
  drug_id INT NULL,
  name VARCHAR(120) NOT NULL,
  spec VARCHAR(120) DEFAULT '',
  qty DECIMAL(10,2) NOT NULL DEFAULT 0,
  unit VARCHAR(20) DEFAULT '',
  returned_qty DECIMAL(10,2) NOT NULL DEFAULT 0,
  batch_json JSON NULL,
  KEY idx_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
