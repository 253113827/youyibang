/* 会员卡维护三件事：卡项核销明细、挂失补卡、等级手工调整。
 *
 * 1) member_pkg_uses：此前核销只把 times_used +1，明细只在审计日志里（审计是"谁改了什么"，
 *    不是"客户第几次来核销"）。柜台要对"这张卡还剩几次、哪天用掉的"时，审计日志翻不动。
 * 2) member_logs.kind 补 'reissue'：换卡号是卡本身的动作，不是金额变动；
 *    混进 adjust 会让"今日消费/充值"的口径解释不清。
 * 3) 等级手工调整不改表结构：level 本来就是 enum，人工改值即可；
 *    真正要修的是充值路径——它无条件按累计充值重算等级，会把人工升的等级降回去。
 */
CREATE TABLE IF NOT EXISTS `member_pkg_uses` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `times_after` int(11) NOT NULL DEFAULT '0' COMMENT '本次核销后的已用次数',
  `note` varchar(200) DEFAULT '',
  `uid` int(11) DEFAULT '0',
  `username` varchar(40) DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`,`created_at`),
  KEY `idx_patient` (`patient_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卡项核销明细';

ALTER TABLE member_logs MODIFY `kind`
  enum('open','recharge','consume','points_earn','points_redeem','adjust','freeze','unfreeze','close','refund','pkg_refund','pkg_extend','reissue') NOT NULL;
