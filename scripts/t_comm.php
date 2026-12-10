<?php
/* 有医帮 · 提成结算单合计对明细的行为验证（CLI，verify.sh 第 67 组调用）
 *
 * 为什么要有这个脚本：提成结算单的五个合计字段（基数/冲减/金额/人数/明细条数）是明细的汇总结果，
 * 但它们只是五个独立字段，明细被删改之后合计不会自己跟着变——而合计是发放依据，说错了就是发错钱。
 * 线上结算单少、且多半是核算当时就写对的，所以"0 项不符"说明不了通道有没有用，必须造数取证。
 *
 * 造的情形：
 *   ①未发放结算单的合计与明细不符（金额/条数/人数/基数都错）→ 报 open_bad，修复按明细重算后相等；
 *   ②明细自身金额 ≠ 基数×比例 → 报 detail_bad，修复不动明细（明细是凭据，金额错属核算问题）；
 *   ③已发放结算单的合计与明细不符 → 报 paid_bad，修复跳过（钱已按那个数发出去，合计是既成事实）；
 *   ④幂等：修完再预检 0 张可修（否则修了还在报，等于没修）。
 *
 * 造数用 2099-01 这个不会撞上真实期间的档期，finally 里按结算单 id 自清理。
 *
 * 用法：php scripts/t_comm.php
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/comm.php';

$pdo = db();
$bad = [];
function chk(bool $cond, string $msg): void { global $bad; if (!$cond) $bad[] = $msg; }

$PERIOD = '2099-01';
$sid = 0;

/* 从自检结果里按期间找那一行（线上真实结算单也会出现在结果里，所以断言只看自己造的这张） */
function row_of(array $r, string $period): ?array {
    foreach ($r['rows'] as $x) if ($x['period'] === $period) return $x;
    return null;
}

try {
    /* 清掉上一次可能的残留（uk_period 唯一，撞上就直接失败在造数阶段，看不出原因） */
    $old = $pdo->prepare('SELECT id FROM comm_settlements WHERE period=?');
    $old->execute([$PERIOD]);
    $sidOld = (int)($old->fetchColumn() ?: 0);
    if ($sidOld) {
        $pdo->prepare('DELETE FROM comm_details WHERE settlement_id=?')->execute([$sidOld]);
        $pdo->prepare('DELETE FROM comm_settlements WHERE id=?')->execute([$sidOld]);
    }

    /* 造一张未发放的结算单：明细两条（基数 1000×8%=80、基数 500×3%=15），合计先写成错的 */
    $pdo->prepare("INSERT INTO comm_settlements (period, status, basis_total, refund_total, amount_total, person_cnt, detail_cnt, uid, uname)
        VALUES (?, 'draft', 0, 0, 999, 1, 1, 0, 'test')")->execute([$PERIOD]);
    $sid = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO comm_details (settlement_id, period, role, person_id, person_name, kind, basis, refund_basis, rate, amount, cnt, note)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $ins->execute([$sid, $PERIOD, 'doctor', 0, '测试医生', 'reg', 1000, 0, 8.000, 80, 3, '测试']);
    $did1 = (int)$pdo->lastInsertId();
    $ins->execute([$sid, $PERIOD, 'cashier', 0, '测试收费员', 'herb', 500, 0, 3.000, 15, 1, '测试']);
    $did2 = (int)$pdo->lastInsertId();

    /* ①未发放档：合计与明细不符必须报出来 */
    $r1 = comm_selfcheck($pdo);
    $row = row_of($r1, $PERIOD);
    chk($row !== null, '未发放结算单的合计不符没被报出来（期间 ' . $PERIOD . '）');
    if ($row) {
        chk(abs($row['diff']['amount'] - (-904)) < 0.01, '金额差额算错了（明细 95 − 单上 999 应为 −904，实际 ' . $row['diff']['amount'] . '）');
        chk($row['diff']['detail'] === 1, '明细条数差额算错了（明细 2 条 − 单上 1 条应为 1，实际 ' . $row['diff']['detail'] . '）');
        chk($row['diff']['person'] === 1, '人数差额算错了（明细 2 人 − 单上 1 人应为 1，实际 ' . $row['diff']['person'] . '）');
    }
    chk($r1['open_bad'] >= 1, '未发放不符没计入 open_bad');

    /* 预检不许写库 */
    $d1 = comm_recon_fix($pdo, true);
    $st = $pdo->prepare('SELECT amount_total, detail_cnt FROM comm_settlements WHERE id=?');
    $st->execute([$sid]);
    $before = $st->fetch();
    chk(abs((float)$before['amount_total'] - 999) < 0.01, '预检把库改了（dry 必须只报不写，金额仍应 999）');
    chk($d1['fixed'] >= 1, '预检没算上这张结算单');

    /* 真跑：合计必须等于明细算出值 */
    comm_recon_fix($pdo, false, 0, 'test');
    $st->execute([$sid]);
    $after = $st->fetch();
    chk(abs((float)$after['amount_total'] - 95) < 0.01, '重算后金额合计应等于明细算出 95，实际 ' . $after['amount_total']);
    chk((int)$after['detail_cnt'] === 2, '重算后明细条数应为 2，实际 ' . $after['detail_cnt']);
    $r2 = comm_selfcheck($pdo);
    chk(row_of($r2, $PERIOD) === null, '重算后这张结算单仍被报不符（修复没收敛）');

    /* ②明细自身金额错：把第一条明细金额从 80 改成 90（基数×比例仍是 80） */
    $pdo->prepare('UPDATE comm_details SET amount=90 WHERE id=?')->execute([$did1]);
    $r3 = comm_selfcheck($pdo);
    chk($r3['detail_bad'] >= 1, '明细金额与基数×比例不符没被报出来');
    $hit = null;
    foreach ($r3['detail_rows'] as $x) if ($x['detail_id'] === $did1) $hit = $x;
    chk($hit !== null, '报出的明细行里没有出错的那一条');
    if ($hit) chk(abs($hit['calc'] - 80) < 0.01 && abs($hit['stored'] - 90) < 0.01, '明细差额算错了（应得 80、记 90）');
    /* 合计跟着明细走：明细变成 90+15=105，所以这张单子又成了"合计不符" */
    chk(row_of($r3, $PERIOD) !== null, '明细改了之后合计不符没被报出来（合计必须由明细算出）');
    comm_recon_fix($pdo, false, 0, 'test');
    $st->execute([$sid]);
    $after2 = $st->fetch();
    chk(abs((float)$after2['amount_total'] - 105) < 0.01, '重算后金额合计应等于明细算出 105，实际 ' . $after2['amount_total']);
    /* 修复不动明细：金额错是核算问题，不是合计问题 */
    $r4 = comm_selfcheck($pdo);
    chk($r4['detail_bad'] >= 1, '修复把明细金额也改了（明细是凭据，合计修复不许动它）');
    chk(row_of($r4, $PERIOD) === null, '明细金额错修完合计仍不符（合计应跟着明细走）');
    /* 把明细改回正确值，为幂等与已发放两项准备一个"合计与明细一致"的底子 */
    $pdo->prepare('UPDATE comm_details SET amount=80 WHERE id=?')->execute([$did1]);
    comm_recon_fix($pdo, false, 0, 'test');

    /* ④幂等：再预检必须 0 张可修 */
    $d4 = comm_recon_fix($pdo, true);
    chk($d4['fixed'] === 0, '修完再预检仍有可修项（修复没收敛，实际 ' . $d4['fixed'] . ' 张）');

    /* ③已发放档：改成 paid 并把合计改错 → 报 paid_bad，修复跳过、金额不动 */
    $pdo->prepare("UPDATE comm_settlements SET status='paid', paid_at=NOW(), amount_total=1 WHERE id=?")->execute([$sid]);
    $r5 = comm_selfcheck($pdo);
    chk($r5['paid_bad'] >= 1, '已发放结算单的合计不符没被报出来');
    $row5 = row_of($r5, $PERIOD);
    chk($row5 !== null && $row5['status'] === 'paid', '已发放的那张没按 paid 归档');
    $d5 = comm_recon_fix($pdo, false, 0, 'test');
    chk($d5['skipped'] >= 1, '已发放的结算单没被跳过（只报不动）');
    $st->execute([$sid]);
    $after3 = $st->fetch();
    chk(abs((float)$after3['amount_total'] - 1) < 0.01, '已发放的合计被改了（钱已按那个数发出去，应保持 1）');
} finally {
    /* 自清理：先删明细再删结算单 */
    try {
        if ($sid) {
            $pdo->prepare('DELETE FROM comm_details WHERE settlement_id=?')->execute([$sid]);
            $pdo->prepare('DELETE FROM comm_settlements WHERE id=?')->execute([$sid]);
        }
    } catch (Throwable $e) {}
}

if ($bad) { echo 'FAIL:' . implode('；', $bad) . "\n"; exit(1); }
echo "OK\n";
