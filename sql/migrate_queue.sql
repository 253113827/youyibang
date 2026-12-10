/* 有医帮 - 叫号排队台（阶段二第 3 项）
 * appointments 扩展：叫号次数、过号次数、重新排队次数、过号时间、优先级、备注
 * 用途：调序（priority+queue_no）、重复叫号（call_cnt）、过号规则（noshow_at/noshow_cnt）、
 *      重新排队（requeue_cnt），以及屏显页面所需的队列口径。
 * 幂等：列/索引均用 information_schema 判断后 PREPARE 执行（MySQL 5.7 无 ADD COLUMN IF NOT EXISTS）。 */

SET @db := DATABASE();

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE appointments ADD COLUMN call_cnt INT NOT NULL DEFAULT 0','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='call_cnt');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE appointments ADD COLUMN noshow_cnt INT NOT NULL DEFAULT 0','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='noshow_cnt');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE appointments ADD COLUMN requeue_cnt INT NOT NULL DEFAULT 0','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='requeue_cnt');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE appointments ADD COLUMN noshow_at DATETIME NULL','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='noshow_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* priority：1=加急（置顶）/0=普通/-1=延后；调序以 priority 优先、queue_no 次序
 * 不直接把 queue_no 改成小数，避免与历史整数号冲突 */
SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE appointments ADD COLUMN priority TINYINT NOT NULL DEFAULT 0','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='priority');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE appointments ADD COLUMN queue_note VARCHAR(120) NOT NULL DEFAULT \'\'','SELECT 1')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND COLUMN_NAME='queue_note');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* 队列检索索引：屏显与叫号台按「日期+状态+优先级+号」取队 */
SET @s := (SELECT IF(COUNT(*)=0,'ALTER TABLE appointments ADD INDEX idx_queue (visit_date, status, priority, queue_no)','SELECT 1')
    FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='appointments' AND INDEX_NAME='idx_queue');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
