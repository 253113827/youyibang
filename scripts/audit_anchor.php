<?php
/* 有医帮 - 审计链库外锚点（CLI）
 *
 * 干什么：把「审计链到哪一行、链尾哈希是什么」写成一份带 HMAC 签名的文件，放在站点根之外
 * （默认 /www/backup/yyb_keys/audit_anchor.json，与签名密钥同目录）。库内锚在同一台机器同一个
 * 库里，防不了「连锚一起改」；这份文件让改库的人多一层要对付的东西——只改库，库外锚比实际链尾
 * 靠后，报「尾部被截」；只改文件，签名不符。
 *
 * 用法：
 *   php scripts/audit_anchor.php --write            # 写锚点（写入路径也会自动写，这里用于初始化/校准）
 *   php scripts/audit_anchor.php --verify           # 核对三方（库外锚 / 库内锚 / 实际链尾）
 *   php scripts/audit_anchor.php --verify --json    # 同上，机器可读
 *   php scripts/audit_anchor.php --sync             # 把库内锚对齐到实际链尾后再写库外锚
 *                                                   #（链头被合法清理/尾行被人工删过时用；写入路径不调它）
 *   php scripts/audit_anchor.php --write-if-stale   # 只在「锚落后于链尾」时补写（cron 用这个）
 *                                                   # 不一致（被截尾/签名不符）不补写，否则把问题盖掉
 *
 * 退出码：0 一致；1 不一致（篡改迹象）；2 无法比对（没文件/没签名/落后）——三者分开，
 * 别把「保护降级」和「被改了」混成一个红叉，那样值班的人就学会忽略红叉了。
 */
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/audit.php';

if (PHP_SAPI !== 'cli') { echo "只能在 CLI 运行\n"; exit(2); }

$pdo = db();
$write = in_array('--write', $argv, true);
$sync  = in_array('--sync', $argv, true);
$writeStale = in_array('--write-if-stale', $argv, true);
$verify = in_array('--verify', $argv, true);
$json = in_array('--json', $argv, true);
if (!$write && !$verify && !$writeStale) { $verify = true; }
if ($writeStale) {
    /* 先看当前状态：只有"落后"才补写。截尾/签名不符属于真问题，补写会把证据盖掉。 */
    $pre = audit_anchor_file_check($pdo);
    if ($pre['state'] === 'file_behind' || $pre['state'] === 'no_file') {
        $write = true;
    } else {
        echo '不补写（状态：' . $pre['state'] . "）\n";
        $verify = true;
    }
}

if ($sync) {
    $a = audit_anchor_sync($pdo);
    echo '库内锚已对齐到实际链尾：第 ' . $a['last_id'] . " 行\n";
    $write = true;
}
if ($write) {
    $ok = audit_anchor_file_write($pdo, 'cli');
    [$id, $hash] = audit_chain_tail($pdo);
    $rows = (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
    if ($json) {
        echo json_encode(['ok' => $ok, 'path' => audit_anchor_file_path(), 'last_id' => $id, 'rows' => $rows], JSON_UNESCAPED_UNICODE), "\n";
    } else {
        echo ($ok ? '已写库外锚点' : '写库外锚点失败（检查目录权限）') . '：' . audit_anchor_file_path() . "\n";
        echo '链尾第 ' . $id . ' 行，共 ' . $rows . ' 行记录，哈希 ' . substr($hash, 0, 16) . "…\n";
    }
    if (!$verify) exit($ok ? 0 : 1);
}

$r = audit_anchor_file_check($pdo);
if ($json) {
    echo json_encode(['ok' => $r['ok'], 'state' => $r['state'], 'msg' => $r['msg'],
        'file' => $r['file'], 'db' => $r['db'], 'tail' => ['last_id' => $r['tail']['last_id']]], JSON_UNESCAPED_UNICODE), "\n";
} else {
    $tag = $r['ok'] === true ? '一致' : ($r['ok'] === false ? '不一致' : '无法比对');
    echo '库外锚点核对：' . $tag . '（' . $r['state'] . "）\n";
    echo $r['msg'] . "\n";
    echo '文件：' . audit_anchor_file_path() . '（' . (is_file(audit_anchor_file_path()) ? '在位' : '缺失') . "）\n";
}
exit($r['ok'] === true ? 0 : ($r['ok'] === false ? 1 : 2));
