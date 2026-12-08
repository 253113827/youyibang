<?php
/* 有医帮 · 理疗执行次数对留痕的行为验证（CLI，verify.sh 第 68 组调用）
 *
 * 为什么要有这个脚本：`therapy_orders.used_times` 是计数，`therapy_logs` 是逐笔留痕（每条 execute 记了
 * 变动后次数、撤销占同一个 seq）。两者靠写路径维护，绕过留痕改次数不会报错——只是剩余次数、卡项负债、
 * 按剩余次数算的退费金额一起错。线上执行单不多，且多半是走入口写出来的，"0 项不符"说明不了通道有用。
 *
 * 造的情形：
 *   ①次数少记（留痕 2 次、卡上记 1 次）→ 报 cnt_lt_trace 且快照不符，补记后次数=留痕净次数；
 *   ②次数多记（卡上 3 次、留痕 2 次）→ 报 cnt_gt_trace，修复不动（留痕丢了，判不了是撤销还是被删）；
 *   ③序号重复（同一 seq 两条 execute）→ 报 seq_bad，只报不动（撤销后序号不该复用）；
 *   ④幂等：修完再预检 0 张可修。
 *
 * 造数用真实入口开单与划扣，最后 finally 按执行单 id 自清理（先删留痕再删执行单）。
 *
 * 用法：php scripts/t_therapy.php
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/therapy.php';

$pdo = db();
$bad = [];
function chk(bool $cond, string $msg): void { global $bad; if (!$cond) $bad[] = $msg; }

$oid = 0;

function row_of(array $r, int $oid): ?array {
    foreach ($r['rows'] as $x) if ($x['order_id'] === $oid) return $x;
    return null;
}

try {
    /* 借一位真实患者与一个真实理疗项目（开单入口会校验项目存在，传 0 会直接抛「理疗项目不存在」） */
    $pid = (int)$pdo->query('SELECT id FROM patients WHERE is_deleted=0 ORDER BY id LIMIT 1')->fetchColumn();
    chk($pid > 0, '库里没有患者，理疗次数对账没验到');
    $procId = (int)$pdo->query('SELECT id FROM procedure_dict ORDER BY id LIMIT 1')->fetchColumn();
    chk($procId > 0, '库里没有理疗项目（procedure_dict 为空），开单造数不成立');

    /* ①走真实入口开单（3 次）并划扣两次：留痕 seq 1、2，used_times 2 */
    $o = therapy_order_create($pdo, $pid, $procId, 3, '', 300, '次数对账测试', 0, 'test');
    $oid = (int)$o['id'];
    therapy_execute($pdo, $oid, 0, '测试治疗师', '测试划扣1', 0, 'test');
    therapy_execute($pdo, $oid, 0, '测试治疗师', '测试划扣2', 0, 'test');
    $net = (int)$pdo->query('SELECT COUNT(*) FROM therapy_logs WHERE order_id=' . $oid . " AND action='execute'")->fetchColumn();
    chk($net === 2, '造数前提不成立：留痕 execute 应为 2 条，实际 ' . $net);

    /* ①次数少记：绕过留痕把 used_times 改成 1 */
    $pdo->prepare('UPDATE therapy_orders SET used_times=1 WHERE id=?')->execute([$oid]);
    $r1 = therapy_selfcheck($pdo);
    $row = row_of($r1, $oid);
    chk($row !== null, '次数少记没被报出来');
    if ($row) {
        chk($row['net_exec'] === 2 && $row['times_used'] === 1 && $row['diff'] === 1, '次数差额算错了（留痕 2 − 卡上 1 应为 1）');
        chk(isset($row['last_after']) && $row['last_after'] === 2, '快照不符没被报出来（最后一条留痕记的是 2，卡上是 1）');
    }
    chk($r1['cnt_lt_trace'] >= 1, '次数少记没计入 cnt_lt_trace');
    chk($r1['snap_diff'] >= 1, '绕过留痕改次数没被快照揭出来');

    /* 预检不许写库 */
    $d1 = therapy_recon_fix($pdo, true);
    $tu = (int)$pdo->query('SELECT used_times FROM therapy_orders WHERE id=' . $oid)->fetchColumn();
    chk($tu === 1, '预检把库改了（dry 必须只报不写，次数仍应 1）');
    chk($d1['fixed'] >= 1 && $d1['delta'] >= 1, '预检没算上这张执行单');

    /* 真跑：次数必须补到留痕净次数 */
    therapy_recon_fix($pdo, false, 0, 'test');
    $tu = (int)$pdo->query('SELECT used_times FROM therapy_orders WHERE id=' . $oid)->fetchColumn();
    chk($tu === 2, '补记后次数应等于留痕净次数 2，实际 ' . $tu);
    $r2 = therapy_selfcheck($pdo);
    chk(row_of($r2, $oid) === null, '补记后这张执行单仍被报不符（修复没收敛）');
    /* 补计数不往留痕里塞假动作：execute 留痕必须还是 2 条、revoke 0 条（开单那条 create 不算在内） */
    $cnt = (int)$pdo->query('SELECT COUNT(*) FROM therapy_logs WHERE order_id=' . $oid . " AND action IN ('execute','revoke')")->fetchColumn();
    chk($cnt === 2, '补记往留痕里塞了假动作（执行/撤销留痕条数变了，实际 ' . $cnt . ' 条）');

    /* ②次数多记：卡上 3 次、留痕 2 次 → 只报不动 */
    $pdo->prepare('UPDATE therapy_orders SET used_times=3 WHERE id=?')->execute([$oid]);
    $r3 = therapy_selfcheck($pdo);
    chk($r3['cnt_gt_trace'] >= 1, '次数多记（留痕丢了）没被报出来');
    $d3 = therapy_recon_fix($pdo, false, 0, 'test');
    chk($d3['skipped'] >= 1, '次数多记没被跳过（留痕少的一侧只报不动）');
    $tu = (int)$pdo->query('SELECT used_times FROM therapy_orders WHERE id=' . $oid)->fetchColumn();
    chk($tu === 3, '次数多记被削了（应保持 3，实际 ' . $tu . '）');
    $pdo->prepare('UPDATE therapy_orders SET used_times=2 WHERE id=?')->execute([$oid]);

    /* ③序号重复：直接插一条 seq=1 的 execute 留痕（模拟撤销后序号被复用） */
    therapy_write_log($pdo, $oid, $pid, 0, 'execute', 1, 3, '测试治疗师', '序号复用测试', 0, 'test');
    $dupId = (int)$pdo->lastInsertId();
    $r4 = therapy_selfcheck($pdo);
    chk($r4['seq_bad'] >= 1, '序号重复没被报出来（撤销后序号不该复用）');
    $hit = null;
    foreach ($r4['seq_rows'] as $x) if ($x['order_id'] === $oid && $x['seq'] === 1) $hit = $x;
    chk($hit !== null && $hit['n'] === 2, '序号重复的条数算错了（第 1 次应有 2 条留痕）');
    /* 序号重复只报不动：修复不碰留痕，但这一条会让净次数变成 3 → 次数多记，也只报不动 */
    $d4 = therapy_recon_fix($pdo, false, 0, 'test');
    $tu = (int)$pdo->query('SELECT used_times FROM therapy_orders WHERE id=' . $oid)->fetchColumn();
    chk($tu === 2, '序号重复时修复改了次数（应只报不动，保持 2）');
    chk($d4['skipped'] >= 1, '序号重复的执行单没被跳过（净次数不可信，不该拿来补计数）');
    $pdo->exec('DELETE FROM therapy_logs WHERE id=' . $dupId);

    /* ④幂等：再预检必须 0 张可修 */
    $d5 = therapy_recon_fix($pdo, true);
    chk($d5['fixed'] === 0, '修完再预检仍有可修项（修复没收敛，实际 ' . $d5['fixed'] . ' 张）');
} finally {
    try {
        if ($oid) {
            $pdo->prepare('DELETE FROM therapy_logs WHERE order_id=?')->execute([$oid]);
            $pdo->prepare('DELETE FROM therapy_orders WHERE id=?')->execute([$oid]);
        }
    } catch (Throwable $e) {}
}

if ($bad) { echo 'FAIL:' . implode('；', $bad) . "\n"; exit(1); }
echo "OK\n";
