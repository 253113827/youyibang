-- 就诊状态补「作废」出口。
--
-- 背景：visits.status 只有 waiting/in_visit/done 三个值，一条跨天仍未完成的挂号要么永远
-- 挂着（患者端一直显示「待诊」、报表的未完成数永远带着它），要么被人强行标成 done（完成
-- 率虚高）。这两种都不对——挂号了没看是第三种事实，需要第三种状态。
--
-- 线上实测：22 条挂起就诊，15 条病历/处方/收费单三样全空（= 挂号了没看），7 条有病历与
-- 处方（= 看过了、只是没人点完成）。没有作废状态时，前 15 条无路可走。
--
-- 幂等：MODIFY 重复执行结果相同，不改默认值、不动已有数据。
ALTER TABLE `visits` MODIFY COLUMN `status` enum('waiting','in_visit','done','cancelled') NOT NULL DEFAULT 'waiting';

-- 挂起判定走 (status, registered_at)：原表只有 (doctor_id,status,registered_at) 与
-- (patient_id,registered_at)，status 都不是前导列，扫挂起清单会全表扫。
-- registered_at 是 datetime，判跨天用 DATE() 走不到索引，所以这里把判据写成
-- 「registered_at < CURDATE()」——比 DATE(registered_at)<CURDATE() 更强（含当天零点后不算），
-- 语义不变而能用上前导列。
ALTER TABLE `visits` ADD INDEX `idx_status_reg` (`status`,`registered_at`);
