<?php
/* 有医帮 · 收费单自检与修复的行为验证（CLI，verify.sh 第 69 组调用）
 *
 * 为什么要有这个脚本：`charge_orders.total` 与 `charge_items` 明细、`paid`/`change_amt`、
 * `paid_at`/`refund_at` 之间没有任何强制关系，全部靠写路径维护。绕过去改一个字段不报错——
 * 只是打印件与明细各说一套、钱箱里的数与该收的数对不上、日报里这笔钱不进任何一天。
 * 线上收费单很少，"0 项不符"说明不了通道有用，所以造数取证。
 *
 * 造的情形（全部直接插库，不走建单入口，才能造出"绕过写路径"的形状）：
 *   ①未收款单应收≠明细（total 100、明细 60）→ 报 order_mismatch，补记后 total=60；
 *   ②已收款单应收≠明细 → 报出但只报不动（应收是收款凭据，改了会破"实收−找零=应收"）；
 *   ③明细金额≠单价×数量 → 报 item_mismatch，修复不动明细（明细是凭据）；
 *   ④已收款单缺 paid_at → 报 stamp_mismatch（日报按 paid_at 归日，缺了钱不进任何一天）；
 *   ⑤已退费单缺 refund_at → 报 refund_stamp_mismatch（退费扣不回来）；
 *   ⑥应收 0 但明细有金额 → 必须报出来（原口径带 `o.total>0` 过滤，这类整类隐形）；
 *   ⑦幂等：修完再预检 0 张可修。
 *
 * 造数在 finally 按收费单 id 自清理（先删明细再删单据）。
 *
 * 用法：php scripts/t_charge.php
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/fee.php';

$pdo = db();
$bad = [];
function chk(bool $cond, string $msg): void { global $bad; if (!$cond) $bad[] = $msg; }
function row_of(array $r, string $key, int $id): ?array {
    foreach (($r[$key] ?? []) as $x) if ((int)$x['id'] === $id) return $x;
    return null;
}

$ids = [];
$mk = function (string $tag) use ($pdo): string {
    return 'TST' . date('mdHis') . $tag . random_int(100, 999);
};
$addOrder = function (array $o) use ($pdo, &$ids): int {
    $st = $pdo->prepare('INSERT INTO charge_orders (order_no, visit_id, patient_id, total, paid, change_amt, status,
        pay_method, operator, paid_at, refund_at, remark) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$o['order_no'], $o['visit_id'], $o['patient_id'], $o['total'], $o['paid'], $o['change_amt'],
        $o['status'], $o['pay_method'] ?? 'cash', $o['operator'] ?? 'test',
        $o['paid_at'] ?? null, $o['refund_at'] ?? null, $o['remark'] ?? '收费单自检测试']);
    $id = (int)$pdo->lastInsertId();
    $ids[] = $id;
    return $id;
};
$addItem = function (int $oid, string $name, float $qty, float $price, float $amount) use ($pdo): int {
    $st = $pdo->prepare('INSERT INTO charge_items (order_id, kind, ref_id, name, spec, qty, unit_price, amount)
        VALUES (?,?,?,?,?,?,?,?)');
    $st->execute([$oid, 'reg', 0, $name, '', $qty, $price, $amount]);
    return (int)$pdo->lastInsertId();
};

try {
    /* 借真实就诊/患者 id（没有就用 0，直接插库不校验引用） */
    $vid = (int)$pdo->query('SELECT id FROM visits ORDER BY id DESC LIMIT 1')->fetchColumn();
    $pid = (int)$pdo->query('SELECT patient_id FROM visits WHERE patient_id>0 ORDER BY id DESC LIMIT 1')->fetchColumn();

    /* ①未收款单：应收 100、明细 60（明细自身自洽：2×30=60） */
    $a = $addOrder(['order_no' => $mk('A'), 'visit_id' => $vid, 'patient_id' => $pid, 'total' => 100,
        'paid' => 0, 'change_amt' => 0, 'status' => 'pending']);
    $addItem($a, '挂号费', 2, 30, 60);
    /* ②已收款单：应收 100、明细 60，已收款 100、找零 0（③ 不参与，isolate ①） */
    $b = $addOrder(['order_no' => $mk('B'), 'visit_id' => $vid, 'patient_id' => $pid, 'total' => 100,
        'paid' => 100, 'change_amt' => 0, 'status' => 'paid', 'paid_at' => date('Y-m-d H:i:s')]);
    $addItem($b, '治疗费', 2, 30, 60);
    /* ③明细金额错：qty1×10 应 10、金额记 8；单据应收 8 = 明细合计 8（isolate ②） */
    $c = $addOrder(['order_no' => $mk('C'), 'visit_id' => $vid, 'patient_id' => $pid, 'total' => 8,
        'paid' => 8, 'change_amt' => 0, 'status' => 'paid', 'paid_at' => date('Y-m-d H:i:s')]);
    $itemC = $addItem($c, '检查费', 1, 10, 8);
    /* ③'实收−找零≠应收：应收 100、实收 100、找零 10 */
    $d = $addOrder(['order_no' => $mk('D'), 'visit_id' => $vid, 'patient_id' => $pid, 'total' => 100,
        'paid' => 100, 'change_amt' => 10, 'status' => 'paid', 'paid_at' => date('Y-m-d H:i:s')]);
    $addItem($d, '药费', 1, 100, 100);
    /* ④已收款缺 paid_at */
    $e = $addOrder(['order_no' => $mk('E'), 'visit_id' => $vid, 'patient_id' => $pid, 'total' => 50,
        'paid' => 50, 'change_amt' => 0, 'status' => 'paid']);
    $addItem($e, '理疗费', 1, 50, 50);
    /* ⑤已退费缺 refund_at（paid_at 有值） */
    $f = $addOrder(['order_no' => $mk('F'), 'visit_id' => $vid, 'patient_id' => $pid, 'total' => 20,
        'paid' => 20, 'change_amt' => 0, 'status' => 'refunded', 'paid_at' => date('Y-m-d H:i:s')]);
    $addItem($f, '挂号费', 1, 20, 20);
    /* ⑥应收 0 但明细 30（原口径带 total>0 过滤，这类整类隐形） */
    $g = $addOrder(['order_no' => $mk('G'), 'visit_id' => $vid, 'patient_id' => $pid, 'total' => 0,
        'paid' => 0, 'change_amt' => 0, 'status' => 'pending']);
    $addItem($g, '中药费', 1, 30, 30);

    /* 预检：五类都要报出来 */
    $r1 = charge_check($pdo, 500);
    chk(row_of($r1, 'order_rows', $a) !== null, '①未收款单应收≠明细没被报出来');
    chk(row_of($r1, 'order_rows', $g) !== null, '⑥应收 0 但明细有金额没被报出来（原口径 total>0 过滤把它挡在门外）');
    chk(row_of($r1, 'order_rows', $b) !== null, '②已收款单应收≠明细没被报出来');
    chk(row_of($r1, 'item_rows', $itemC) !== null, '③明细金额≠单价×数量没被报出来');
    chk(row_of($r1, 'paid_rows', $d) !== null, '③\'实收−找零≠应收没被报出来');
    chk(row_of($r1, 'stamp_rows', $e) !== null, '④已收款缺 paid_at 没被报出来');
    chk(row_of($r1, 'refund_stamp_rows', $f) !== null, '⑤已退费缺 refund_at 没被报出来');

    /* 预检不许写库 */
    $d1 = charge_recon_fix($pdo, true);
    $t = (float)$pdo->query('SELECT total FROM charge_orders WHERE id=' . $a)->fetchColumn();
    chk(abs($t - 100) < 0.01, '预检把库改了（dry 必须只报不写，①的应收仍应 100，实际 ' . $t . '）');
    chk($d1['fixed'] >= 2, '预检没算上未收款的两张（实际 ' . $d1['fixed'] . ' 张）');
    chk($d1['skipped'] >= 1, '预检没把只报不动的项算进 skip');

    /* 真跑：未收款的两张按明细重算，已收款/已退费的不动 */
    $d2 = charge_recon_fix($pdo, false, 0, 'test');
    $q = function (int $id): array { global $pdo; $st = $pdo->prepare('SELECT total, paid, change_amt, status, paid_at, refund_at FROM charge_orders WHERE id=?'); $st->execute([$id]); return $st->fetch(); };
    chk(abs((float)$q($a)['total'] - 60) < 0.01, '①未收款单应收没按明细重算到 60（实际 ' . $q($a)['total'] . '）');
    chk(abs((float)$q($g)['total'] - 30) < 0.01, '⑥应收 0 的单没按明细重算到 30（实际 ' . $q($g)['total'] . '）');
    chk(abs((float)$q($b)['total'] - 100) < 0.01, '②已收款单的应收被改了（应保持 100，实际 ' . $q($b)['total'] . '）');
    chk(abs((float)$q($d)['total'] - 100) < 0.01, '③\'已收款单的应收被改了（应保持 100）');
    chk(abs((float)$q($c)['total'] - 8) < 0.01, '明细金额错的那张应收被改了（应保持 8）');
    $amt = (float)$pdo->query('SELECT amount FROM charge_items WHERE id=' . $itemC)->fetchColumn();
    chk(abs($amt - 8) < 0.01, '修复动了明细金额（明细是凭据，应保持 8，实际 ' . $amt . '）');
    chk($q($e)['paid_at'] === null, '④缺 paid_at 的被补了一个猜出来的时间（时间不能猜）');
    chk($q($f)['refund_at'] === null, '⑤缺 refund_at 的被补了一个猜出来的时间');
    chk($d2['skipped'] >= 1, '真跑没把只报不动的项算进 skip');

    /* 收敛：未收款的两张不再被报；其余四类照报（不动它们） */
    $r2 = charge_check($pdo, 500);
    chk(row_of($r2, 'order_rows', $a) === null, '①补记后仍被报（修复没收敛）');
    chk(row_of($r2, 'order_rows', $g) === null, '⑥补记后仍被报');
    chk(row_of($r2, 'order_rows', $b) !== null, '②已收款那张不该收敛（它没被修）');
    chk(row_of($r2, 'item_rows', $itemC) !== null, '③明细金额错不该收敛（明细没被改）');
    chk(row_of($r2, 'stamp_rows', $e) !== null, '④缺时间戳不该收敛');
    chk(row_of($r2, 'refund_stamp_rows', $f) !== null, '⑤缺退费时间不该收敛');

    /* ⑦幂等：再预检 0 张可修 */
    $d3 = charge_recon_fix($pdo, true);
    chk($d3['fixed'] === 0, '修完再预检仍有可修项（修复没收敛，实际 ' . $d3['fixed'] . ' 张）');
} finally {
    try {
        foreach ($ids as $id) {
            $pdo->prepare('DELETE FROM charge_items WHERE order_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM charge_orders WHERE id=?')->execute([$id]);
        }
    } catch (Throwable $e) {}
}

if ($bad) { echo 'FAIL:' . implode('；', $bad) . "\n"; exit(1); }
echo "OK\n";
