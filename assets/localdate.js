/* 有医帮 - 浏览器端"今天"的唯一来源
 * 背景：此前多处用 new Date().toISOString().slice(0,10) 取今天——那是 UTC 日期，
 * 在东八区凌晨 0-8 点会算成「昨天」，导致检验日期、理疗排期、预约"今天"判断全部错一天
 * （与 PHP date()/MySQL NOW() 的本地时钟不一致）。这里统一按本地时钟取日期，
 * 与服务器侧时钟源对齐：服务器 PHP 时区是 Asia/Shanghai，浏览器按本地时区。
 * 只做日期拼接，不做时区换算——需要"用户本地的那一天"就调这里。 */
function ymdLocal(d) {
  d = d || new Date();
  var m = d.getMonth() + 1, day = d.getDate();
  return d.getFullYear() + '-' + (m < 10 ? '0' + m : m) + '-' + (day < 10 ? '0' + day : day);
}
/* 判断某个 YYYY-MM-DD 是不是用户本地的今天（预约页/排期页的"今天"高亮用） */
function isTodayYmd(s) {
  return String(s || '') === ymdLocal();
}
