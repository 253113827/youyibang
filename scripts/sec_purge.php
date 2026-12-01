<?php
/* 有医帮 - 登录审计留存清理（CLI，由 crontab 每日调用一次）
 * 用法：
 *   php scripts/sec_purge.php            按配置的留存期清理过期登录日志
 *   php scripts/sec_purge.php --dry-run  只报会删多少条，不删
 *
 * 为什么要进 cron：留存期这条制度写了 180 天，但清理动作原先只挂在安全中心一个按钮上——
 * 没人点，日志就只增不减，"留存期"变成一句空话。等保要的是"按期限留存、到期处置"，
 * 处置得自动发生，不能靠人记得点。
 *
 * 口径（与安全中心按钮同一份实现，不另写一套）：
 *   - 只删 login_logs（登录审计），业务审计 audit_logs 一条都不动——那边有哈希链，
 *     删了链就断，审计就废了；
 *   - 期限取 sec_config.audit_keep_days（默认 180 天，等保二级要求≥6 个月），
 *     配置改了就按新值算，不在脚本里再写死一个天数。
 *
 * 退出码：0 正常，1 出错。
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/sec.php';
require_once __DIR__ . '/../lib/audit.php'; /* 审计链口径单点：留痕走 audit_log_insert */

if (PHP_SAPI !== 'cli') { echo "本脚本只能 CLI 运行\n"; exit(1); }

$dry = false;
foreach (array_slice($argv, 1) as $a) if ($a === '--dry-run') $dry = true;

$pdo = db();
$cfg = sec_cfg($pdo);
$keep = (int)$cfg['audit_keep_days'];
$at = date('Y-m-d H:i:s');

if ($dry) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM login_logs WHERE created_at < (NOW() - INTERVAL ? DAY)');
    $st->execute([$keep]);
    $n = (int)$st->fetchColumn();
    echo "[{$at}] dry-run：留存期 {$keep} 天，将清理 {$n} 条登录日志\n";
    exit(0);
}

try {
    $n = sec_purge($pdo);   /* 单点实现，与安全中心按钮同一个函数 */
} catch (Throwable $e) {
    echo "[{$at}] 清理失败：{$e->getMessage()}\n";
    exit(1);
}

/* 留痕：清理是"处置"动作，得能在审计里查到什么时候删了多少条。
 * CLI 没有会话，这里写 uid=0 / username=cli / role=system，不冒充某个用户；
 * 落库走 lib/audit.php 的 audit_log_insert()（与页面同一份链口径）——自己拼 INSERT
 * 会把 prev_hash/row_hash 留空，链上多出空哈希行，自检立刻报错。 */
audit_log_insert($pdo, [
    'uid' => 0, 'username' => 'cli', 'role' => 'system',
    'action' => 'sec_purge', 'target_type' => 'login_logs', 'target_id' => '',
    'summary' => "按留存期（{$keep} 天）清理登录日志 {$n} 条",
    'ip' => '127.0.0.1', 'created_at' => $at,
]);

echo "[{$at}] 留存期 {$keep} 天，已清理登录日志 {$n} 条（业务审计未动）\n";
exit(0);
