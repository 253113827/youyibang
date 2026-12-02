<?php
/* 安全巡检台账采集（CLI，cron 每日跑一次）2026-12-02
 *
 * 为什么要有这个脚本：制度 4.1 要求"每日检查备份/异地副本/审计链，每周检查账号与失败登录，
 * 巡检记录留存"——靠人记得去点按钮，等于没有记录（人一忙就忘了，台账上全是空档）。
 * cron 每天把机器能看到的那部分实况落成一条台账，人再补"异常怎么处置了"并签收。
 *
 * 口径：
 *  - 只落"机器能查的"（复用 lib/patrol.php 与安全中心的同一套判断），人判断项标 manual；
 *  - 同一天重复跑就更新同一条，不刷重复行；
 *  - 顺手写一份 disk_state.json：php-fpm 侧受 open_basedir 限制取不到磁盘余量，
 *    页面读这份文件兜底（否则台账里磁盘那一项永远是"取不到"）。
 *
 * 用法：
 *   /usr/bin/php scripts/sec_patrol.php            # 每日巡检（cron 06:00）
 *   /usr/bin/php scripts/sec_patrol.php --weekly   # 每周巡检（cron 周一 06:10）
 *   /usr/bin/php scripts/sec_patrol.php --dry-run  # 只打印，不写库
 */

if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/patrol.php';

$weekly = in_array('--weekly', $argv, true);
$dry = in_array('--dry-run', $argv, true);
$kind = $weekly ? 'weekly' : 'daily';
$pdo = db();

$p = patrol_items($pdo, $kind);

/* 磁盘状态落文件：页面侧（php-fpm）取不到 disk_free_space('/')，靠这份兜底 */
$d = patrol_disk();
if (isset($d['used_pct']) && !$dry) {
    @file_put_contents('/www/backup/yyb/disk_state.json', json_encode($d + ['at' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE));
    /* 状态文件给 web 进程（php-fpm 的 www）读，必须 0644：cron 以 root 跑，不显式 chmod
     * 会留下 0600，页面那边就永远显示"未采集"——文件在、内容对、www 读不到，不报错。 */
    @chmod('/www/backup/yyb/disk_state.json', 0644);
}

echo ($dry ? '[dry-run] ' : '') . $kind . " 巡检 " . $p['at'] . "：异常 {$p['abnormal']} 项，需人工判断 {$p['manual']} 项\n";
foreach ($p['items'] as $it) {
    echo '  [' . $it['st'] . '] ' . $it['k'] . '：' . $it['detail'] . "\n";
}
if ($dry) { echo "[dry-run] 未写库\n"; exit(0); }

$r = patrol_save($pdo, $kind, $p, true, 0, 'cron');
echo ($r['created'] ? '已新建台账 #' : '已更新台账 #') . $r['id'] . ($r['signed'] ? '（当天已有人签收，签收内容保留）' : '（未签收）') . "\n";
exit(0);
