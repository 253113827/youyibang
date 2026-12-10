-- 病历结构化列（望诊/检查/治疗/四诊勾选/牙位图）库内加密：列类型变更（2026-12-03）
--
-- 为什么必须先换类型：`auxiliary_exam` / `treatments` / `tcm_checklist` / `dental_chart`
-- 建表时是 MySQL `json` 类型。`json` 列会在写入时校验内容是不是合法 JSON，而密文是
-- `enc:v1:<base64>` 这样的裸串——不是合法 JSON，插进去直接报
--   SQLSTATE[22032] Invalid JSON text: "Invalid value." at position 0
-- 也就是"加密不是改值，是换类型"。这和手机号那次（varchar(20) 装不下 60 字符密文、
-- 报 Data too long）是同一类坑：字段加密的前提是字段本身装得下密文，而不是把密文硬塞进去。
--
-- `inspection` 本来就是 text，无需变更；此处一并纳入幂等判断，避免各环境建表脚本版本不同
-- 导致"某台机器上是 json、某台是 text"。
--
-- 换类型是安全的：这几列在 SQL 里从不参与运算（没有 WHERE / GROUP BY / LIKE），
-- 只是整取整存给 PHP 做 json_decode，text 与 json 对读取没有区别；
-- json 类型带来的唯一好处是库侧校验，而这个校验现在由 lib/clinical.php 的
-- clinical_enc_json() 在写入前做（非法 JSON 给 NULL，不写坏列）。
--
-- 存量明文行由 scripts/clinical_backfill.php 迁移（脚本会先检查并完成同样的类型变更）。

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'auxiliary_exam' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0,
  'ALTER TABLE opd_records MODIFY COLUMN auxiliary_exam text NULL',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'treatments' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0,
  'ALTER TABLE opd_records MODIFY COLUMN treatments text NULL',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'tcm_checklist' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0,
  'ALTER TABLE opd_records MODIFY COLUMN tcm_checklist text NULL COMMENT ''中医四诊勾选（问诊/舌象/面色/脉象）''',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;

SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'dental_chart' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0,
  'ALTER TABLE opd_records MODIFY COLUMN dental_chart text NULL',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;

-- inspection 本来就是 text；若某些环境被建成 json（历史上手改过），同样换掉。
SET @is_json := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records'
    AND COLUMN_NAME = 'inspection' AND DATA_TYPE = 'json');
SET @ddl := IF(@is_json > 0,
  'ALTER TABLE opd_records MODIFY COLUMN inspection text NULL COMMENT ''望诊:face/tongue_body/tongue_coat JSON''',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;
