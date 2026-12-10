/* 会员卡项全生命周期：退卡退款、卡项延期需要新的流水类型。
 * kind 是 enum，不加值就只能把这些事件塞进 adjust——塞进 adjust 后，
 * 「今日消费」「今日充值」的统计口径会被这些零金额行带偏，对账时更难解释。
 * MODIFY 对已有数据是安全的（旧值全部落在新枚举里），重复执行也安全。 */
ALTER TABLE member_logs MODIFY `kind`
  enum('open','recharge','consume','points_earn','points_redeem','adjust','freeze','unfreeze','close','refund','pkg_refund','pkg_extend') NOT NULL;
