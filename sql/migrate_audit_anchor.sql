/* 有医帮 - 审计链尾锚（补哈希链的固有短板）
 * 哈希链只能让"后继行指认前驱行"：删掉中间一行，后面的行会指认出一个不存在的哈希，查得出来。
 * 但删掉最后一行没有任何后继行指认它，链尾前移，自检仍然通过——这是链式结构的固有限制。
 * 补法是另存一份链尾锚（last_id/last_hash）：写入时同步更新锚，自检时拿锚和实际链尾比对，
 * 锚比链尾"更靠后"就说明尾巴被截掉了。
 * 锚只存在库里（同一台机器），所以它防的是"误删/手滑删行"，防不了"连锚一起改"——那要靠异地备份。
 * 幂等：CREATE TABLE IF NOT EXISTS。 */

CREATE TABLE IF NOT EXISTS `audit_chain_anchor` (
  `id` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `last_id` bigint(20) unsigned NOT NULL DEFAULT '0',
  `last_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
