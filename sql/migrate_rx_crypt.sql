-- 处方明细（prescriptions.items）库内加密：列类型变更（2026-12-03）
--
-- 为什么必须先换类型：`prescriptions.items` 建表是 MySQL `json` 类型。`json` 列会在写入时
-- 校验内容是不是合法 JSON，而密文是 `enc:v1:<base64>` 这样的裸串——不是合法 JSON，插进去直接报
--   SQLSTATE[22032] Invalid JSON text: "Invalid value." at position 0
-- 也就是"加密不是改值，是换类型"。这已经是同一类坑的第三例（手机号 varchar(20) 装不下密文、
-- 病历结构化列 json 装不下密文），每次都得先改列类型才能加密。
--
-- 换类型是安全的：`items` 在 SQL 里从不参与运算（没有 WHERE / GROUP BY / LIKE，只有整取整存
-- 给 PHP 做 json_decode），text 与 json 对读取没有区别；json 类型原先带来的库侧校验，
-- 改由 lib/rx_crypt.php 的 rx_items_enc() 在写入前做（非法 JSON 给 NULL，不写坏列）。
--
-- 注意：`rx_templates.items`（医生处方模板）与 `member_packages.items`（卡项说明）**不换类型、
-- 不加密**——同名不同义的列，本脚本只动 prescriptions。
--
-- 存量明文行由 scripts/rx_backfill.php 迁移（脚本会先检查并完成同样的类型变更）。

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions'
    AND COLUMN_NAME = 'items' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0,
  'ALTER TABLE prescriptions MODIFY COLUMN items text NULL COMMENT ''处方明细（JSON 数组，AES-256-GCM 密文，见 lib/rx_crypt.php）''',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;
