/* 有医帮 - 审计日志防篡改（哈希链）
 * audit_logs 扩展：prev_hash（上一条的行哈希）、row_hash（本条行哈希）
 * 用途：审计记录是"谁在什么时候改了什么"的唯一凭据。此前它只是一张普通表——直接 UPDATE 一行、
 *      或删掉一行，谁也看不出来，事后追责时"审计说改过"这句话就没有分量。
 *      加链后：改任一字段 → 行哈希对不上；删中间一行 → 后继 prev_hash 指向不存在的哈希；
 *      改链接 → prev_hash 与上一条不接。三种篡改都能被 audit_chain_check 报出来。
 * 幂等：列均用 information_schema 判断后 PREPARE 执行（MySQL 5.7 无 ADD COLUMN IF NOT EXISTS）。
 * 注意：先跑本脚本再部署带链的代码，否则 INSERT 会因缺列失败。 */

SET @db := DATABASE();

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE audit_logs ADD COLUMN prev_hash CHAR(64) NOT NULL DEFAULT ''''','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='audit_logs' AND COLUMN_NAME='prev_hash');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE audit_logs ADD COLUMN row_hash CHAR(64) NOT NULL DEFAULT ''''','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='audit_logs' AND COLUMN_NAME='row_hash');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* 按 id 取链尾要快：这条索引让「上一条哈希」的查询不扫全表 */
SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE audit_logs ADD INDEX idx_chain (row_hash)','SELECT 1')
    FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='audit_logs' AND INDEX_NAME='idx_chain');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
