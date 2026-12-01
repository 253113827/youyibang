<?php
/* 有医帮 - 自动关怀定时入口（cron 每天跑一次）
 * 用法：
 *   php scripts/mkt_auto.php            按规则生成并执行今天的自动关怀活动
 *   php scripts/mkt_auto.php --dry      只看会做什么，不落库
 *   php scripts/mkt_auto.php --kind=birthday  只跑某一条规则
 * 口径：
 *  - 同一天同一规则不重复生成（mkt_auto_scan 里按"规则+日期"去重），cron 重跑不会堆活动；
 *  - 站内信立即送达；短信/微信落待发队列，等页面导出或推网关——脚本不假装自己发了；
 *  - 退出码：0=正常（含"没人命中"），1=有规则出错。
 * crontab 用 flock -xn 防重入（上一轮还没跑完就跳过，避免同一分钟两个进程同时生成）。 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/mkt.php';

$args = $argv ?? [];
$dry = in_array('--dry', $args, true);
$only = '';
foreach ($args as $a) {
    if (str_starts_with($a, '--kind=')) $only = substr($a, 7);
}

try {
    $pdo = db();
    if ($dry) {
        $out = [];
        foreach (mkt_rules($pdo) as $r) {
            if (!$r['on']) { $out[$r['kind']] = '规则未启用'; continue; }
            if ($only !== '' && $r['kind'] !== $only) continue;
            $rows = mkt_rule_rows($pdo, (string)$r['kind'], (int)$r['days_before']);
            $out[$r['kind']] = '命中 ' . count($rows) . ' 人（' . mkt_channel_cn((string)$r['channel']) . '）';
        }
        echo 'dry-run：' . json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }
    $res = mkt_auto_scan($pdo, 0, '系统');
    $lines = [];
    foreach ($res as $k => $v) {
        if ($only !== '' && $k !== $only) continue;
        if (isset($v['note'])) { $lines[] = $k . '：' . $v['note']; continue; }
        $lines[] = $k . '：命中 ' . ($v['rows'] ?? 0) . ' 人，生成 ' . ($v['made'] ?? 0) . ' 条，即时送达 ' . ($v['sent'] ?? 0) . ' 条';
    }
    echo date('Y-m-d H:i:s') . ' 自动关怀 —— ' . ($lines ? implode('；', $lines) : '没有启用的规则') . "\n";
    exit(0);
} catch (Throwable $e) {
    echo date('Y-m-d H:i:s') . ' 失败：' . $e->getMessage() . "\n";
    exit(1);
}
