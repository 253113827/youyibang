/* 第六十六章：过期预约惰性流转需要 (status, appt_date) 索引。
 *
 * 流转语句是 `WHERE status='booked' AND appt_date<CURDATE()`。现有 `idx_date(appt_date,status)`
 * 的前导列是范围条件，扫描范围会随历史预约无限增长；按 `status` 打头只扫"还停在已预约"
 * 的那几行——正常运行时这个集合几乎为空，每次打开理疗页的代价可以忽略。
 */
ALTER TABLE `therapy_appointments` ADD KEY `idx_status_date` (`status`,`appt_date`);
