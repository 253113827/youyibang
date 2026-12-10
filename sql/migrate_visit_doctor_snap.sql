-- 医生姓名快照（就诊记录上的「当时是谁」）
-- 为什么要有：姓名是实时解析的（真名→账号名→医生#id）。医生改名后，历史打印件会跟着变成新名字——
-- 患者手上那份纸质病历写着旧名，系统重打却是新名，两边对不上；审计上也没法证明「当时是谁接诊」。
-- 快照记的是记录发生那一刻的名字，之后不再随改名。**历史行只能按迁移时的名字回填**：当年的名字
-- 系统里没有存过，无从考据，所以回填是「从现在起冻结」，不假装它是原始凭证。
-- 幂等：MySQL 5.7 没有 ADD COLUMN IF NOT EXISTS，按 information_schema 判断后再执行。

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'visits' AND COLUMN_NAME = 'doctor_name_snap');
SET @sql := IF(@has = 0,
    'ALTER TABLE `visits` ADD COLUMN `doctor_name_snap` varchar(32) NOT NULL DEFAULT '''' COMMENT ''接诊医生姓名快照（写入时的名字，不随改名变化）'' AFTER `doctor_id`',
    'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

-- 回填不放这里：内置管理员不在 users 表（uid=1 是历史默认接诊人），SQL 的 JOIN 拿不到它，
-- 实测 3256 条历史就诊全是 uid=1，JOIN 回填一行都没填上。回填走 scripts/backfill_doctor_snap.php，
-- 那份用的是 lib/labels.php 的唯一口径（真名→账号名→ADMIN_USER 常量→留空），不另写第二份。
