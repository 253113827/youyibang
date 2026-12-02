/* 第六十五章：卡项过期惰性流转需要 (status, valid_until) 索引。
 *
 * 流转语句是 `WHERE status='active' AND valid_until<CURDATE()`，现有索引只有
 * `idx_patient(patient_id,status)` 与 `idx_pkg(package_id)`——status 在前者第二列，
 * 这条查询用不上，只能全表扫。流转会在每次打开会员卡、每次统计卡项负债时跑一次，
 * 表虽小但不该每次都扫全表。
 */
ALTER TABLE `member_package_orders` ADD KEY `idx_status_until` (`status`,`valid_until`);
