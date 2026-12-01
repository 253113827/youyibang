-- 病历自由文本库内加密：派生列 dx_chronic（2026-12-02）
--
-- 为什么：opd_records 的主诉/现病史/过敏史/体格检查/诊断/医嘱改密文入库后，SQL 不能再对这些列
-- 做 REGEXP / SUBSTRING_INDEX / GROUP BY。lib/followup.php 的「慢病失访」人群原本靠
-- `r.diagnosis REGEXP '高血压|糖尿病|…'` 筛人，加密后会静默变成"一个都筛不出来"（最坏的那种错：
-- 不报错、只是人群空了）。所以把"诊断是否命中慢病关键词"在写入时按明文算好，落成派生列，
-- SQL 改筛这一列。派生列只泄露"是不是慢病"，不泄露病名。
--
-- 存量行由 scripts/clinical_backfill.php 回填（按明文诊断算，密文行先解密）。

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opd_records' AND COLUMN_NAME = 'dx_chronic');
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE opd_records ADD COLUMN dx_chronic tinyint(1) NOT NULL DEFAULT 0 COMMENT ''派生：诊断是否命中慢病关键词（明文算出，供人群筛选用；密文没法 REGEXP）'' AFTER dental_chart',
  'SELECT 1');
PREPARE _st FROM @ddl; EXECUTE _st; DEALLOCATE PREPARE _st;
