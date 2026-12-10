<?php
/* 有医帮 - 经营日报定时入口（CLI，由 crontab 每 10 分钟调用一次）
 * 用法：
 *   php scripts/daily_report.php            按配置判断是否该推（到点且昨日未推才动作）
 *   php scripts/daily_report.php --force    忽略时间判断，强制生成并推送昨日日报
 *   php scripts/daily_report.php --date=2026-11-30 --no-push   只生成留档不推送
 * 口径：生成走 lib/dailyreport.php，数字来自 lib/report.php（与业绩报表同一份实现）。
 * 退出码：0 正常（含"不到点不动作"），1 出错。 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/dailyreport.php';

if (PHP_SAPI !== 'cli') { echo "本脚本只能 CLI 运行\n"; exit(1); }

$force = false; $date = ''; $push = true;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--force') $force = true;
    elseif ($a === '--no-push') $push = false;
    elseif (str_starts_with($a, '--date=')) $date = substr($a, 7);
}

$pdo = db();
try {
    if ($date === '') {
        $due = dr_due($pdo);
        if (!$due['due'] && !$force) { echo 'skip：' . $due['why'] . "\n"; exit(0); }
        $date = $due['date'] ?? date('Y-m-d', strtotime('-1 day'));
    }
    $d = dr_build($pdo, $date);
    $row = dr_save($pdo, $d, 0, 'system');
    echo 'built ' . $date . ' visits=' . $d['metrics']['visits'] . ' revenue=' . $d['metrics']['revenue'] . "\n";
    if ($push) {
        $r = dr_push($pdo, $date, 0, 'system');
        echo 'push ' . ($r['ok'] ? 'ok' : 'fail') . '：' . $r['msg'] . "\n";
        exit($r['ok'] ? 0 : 1);
    }
    exit(0);
} catch (Throwable $e) {
    echo 'ERROR：' . $e->getMessage() . "\n";
    exit(1);
}
