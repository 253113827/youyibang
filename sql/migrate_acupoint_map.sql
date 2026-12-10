-- 穴位人体示意图坐标（处方笺穴位图用）
-- 为什么要有：处方笺上只有文字穴位，患者看不懂「足三里」在哪儿；医生口头说一遍、患者回家就忘。
-- 坐标是**示意性**的（归一化 0-100 的人体轮廓百分比），不是解剖精度——图的作用是让患者一眼找到大概位置，
-- 精确取穴仍按「定位」文字。
-- 幂等：MySQL 5.7 没有 ADD COLUMN IF NOT EXISTS，按 information_schema 判断后再执行。

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'acupoints' AND COLUMN_NAME = 'map_pos');
SET @sql := IF(@has = 0,
    'ALTER TABLE `acupoints` ADD COLUMN `map_pos` varchar(16) NOT NULL DEFAULT '''' COMMENT ''人体示意图坐标：F/B:横%,纵%（F 正面，B 背面；空=不画）'' AFTER `method`',
    'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
