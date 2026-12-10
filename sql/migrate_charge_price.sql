/* 有医帮 - 收费明细单价精度统一（口径修正）
 * 问题：api.php 里中药饮片单价按 round(...,4) 计算，但 charge_items.unit_price 是 DECIMAL(10,2)，
 *       写入时被 MySQL 截断成 2 位，而 amount 是按 4 位算出来的——于是「单价 × 数量」与「金额」
 *       在明细表里对不上，对账时会差几分到几毛。药品字典 price 目前多为 2 位（如甘草 0.08 元/克），
 *       但处方里手填 4 位价格（如 0.125）就会出现真实差额。
 * 修法：单价字段放宽到 DECIMAL(12,4)，与计算口径一致；金额仍为 2 位（钱的最小单位是分）。
 * 幂等：按 NUMERIC_SCALE 判断是否已是 4 位，已是则跳过，重复执行不报错。 */

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'charge_items'
             AND COLUMN_NAME = 'unit_price' AND NUMERIC_SCALE >= 4);
SET @s := IF(@c = 0,
    'ALTER TABLE charge_items MODIFY unit_price DECIMAL(12,4) NOT NULL DEFAULT 0 COMMENT ''单价，保留 4 位以匹配饮片计价口径''',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
