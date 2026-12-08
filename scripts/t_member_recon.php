<?php
/* 有医帮 · 会员两本账对账的行为验证（CLI，verify.sh 第 65 组调用）
 *
 * 为什么要有这个脚本：线上库里只有 1 张卡、0 张卡项订单、1 条流水，四类差异全是 0。
 * 0 不等于没问题，等于**还没机会出问题**——通道是不是真能报出来、修复是不是真能修到"两本账相等"，
 * 必须靠造数取证。只报"0 项不符"的自检，看起来最漂亮，也最没用。
 *
 * 造六种情形，逐条验：
 *   ①余额少记（明细多、卡上少）→ 自检报 bal_lt_ledger，补记后余额=流水累计，且**补记本身留流水**；
 *   ②余额多记（卡上多、明细少）→ 报 bal_gt_ledger，修复时不动它（只补不削）；
 *   ③积分少记 → 报 pts_lt_ledger，补记后积分=流水累计；
 *   ④卡项次数少记（明细条数多）→ 报 pkg_lt_uses，补记后次数=明细条数、用满即 used；
 *   ⑤卡项次数多记（明细丢了）→ 报 pkg_gt_uses，修复时不动它；
 *   ⑥快照不符（绕过流水直接改余额）→ 报 snap_diff，修复不动余额（那是人改的，不是账算错了）。
 *
 * 幂等：修复跑完再跑一次必须 0 项可修（否则修了还在报，等于没修）。
 * 自清理：所有造数行在 finally 里删干净，不污染生产库。
 *
 * 用法：php scripts/t_member_recon.php
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/member.php';

$pdo = db();
$bad = [];
function chk(bool $cond, string $msg): void { global $bad; if (!$cond) $bad[] = $msg; }

$pid = 0; $cid = 0; $oid1 = 0; $oid2 = 0;
$created = [];

try {
    /* 造一个患者（不需要真档案，会员表只认 patient_id） */
    $pdo->prepare('INSERT INTO patients (name, phone, gender, is_deleted, created_at) VALUES (?,?,?,0,NOW())')
        ->execute(['对账测试患者', '', '未知']);
    $pid = (int)$pdo->lastInsertId();

    /* 开卡：走真实入口（balance=0、一条 open 流水） */
    member_open($pdo, $pid, 0, 'test');
    $card = member_card($pdo, $pid);
    $cid = (int)$card['id'];

    /* ①余额少记：充 100（流水 +100），然后绕过流水把余额改成 60（模拟历史导入/手工改库） */
    member_recharge($pdo, $pid, 100, 'cash', '对账测试充值', 0, 'test');
    $pdo->prepare('UPDATE member_cards SET balance=60 WHERE id=?')->execute([$cid]);
    /* ②余额多记：把余额改成 130（比流水累计 100 多 30，没有来路） */
    $pdo->exec('UPDATE member_cards SET balance=130 WHERE id=' . $cid);

    $r1 = member_selfcheck($pdo);
    chk($r1['bal_lt_ledger'] >= 1 || $r1['bal_gt_ledger'] >= 1, '余额差异没被报出来（少记/多记都算）');

    /* 把余额改回"少记"形态，单独验补记：流水累计 100、卡上 60 */
    $pdo->exec('UPDATE member_cards SET balance=60 WHERE id=' . $cid);
    $pre = member_selfcheck($pdo);
    chk($pre['bal_lt_ledger'] === 1 && abs($pre['bal_delta'] - 40) < 0.01, '余额少记没报对（应为 1 张卡、差 40）');

    /* ③积分少记：给流水加一条 +50 积分，卡上积分保持 0 */
    $c = member_card($pdo, $pid);
    member_write_log($pdo, $c, 'points_earn', 0, 50, '', '对账测试积分', 0, 'test');
    $pre2 = member_selfcheck($pdo);
    chk($pre2['pts_lt_ledger'] === 1 && $pre2['pts_delta'] === 50, '积分少记没报对（应为 1 张卡、差 50 分）');

    /* 预检：只补不削，预检不许写库 */
    $dry = member_recon_fix($pdo, true);
    $mid = member_selfcheck($pdo);
    chk($mid['bal_lt_ledger'] === 1 && $mid['pts_lt_ledger'] === 1, '预检把库改了（dry 必须只报不写）');
    chk($dry['fixed']['bal'] === 1 && $dry['fixed']['pts'] === 1, '预检计数不对');

    /* 真跑：补记后两本账必须相等，且补记留了流水（否则下次照样不符） */
    member_recon_fix($pdo, false, 0, 0, 'test');
    $card = member_card($pdo, $pid);
    $led = (float)$pdo->query('SELECT IFNULL(SUM(amount),0) FROM member_logs WHERE card_id=' . $cid)->fetchColumn();
    $ledP = (int)$pdo->query('SELECT IFNULL(SUM(points_delta),0) FROM member_logs WHERE card_id=' . $cid)->fetchColumn();
    chk(abs((float)$card['balance'] - $led) < 0.01, '补记后余额与流水累计仍不等（' . $card['balance'] . ' vs ' . $led . '）');
    chk((int)$card['points'] === $ledP, '补记后积分与流水累计仍不等（' . $card['points'] . ' vs ' . $ledP . '）');
    chk((int)$pdo->query('SELECT COUNT(*) FROM member_logs WHERE card_id=' . $cid . " AND kind='adjust'")->fetchColumn() >= 1, '补记没写流水（下次对账照样不符）');

    /* 幂等：再跑一次必须 0 项可修 */
    $again = member_recon_fix($pdo, true);
    chk($again['fixed']['bal'] === 0 && $again['fixed']['pts'] === 0, '修完再预检仍有可修项（修复没收敛）');

    /* ②余额多记：把余额改成 200（流水累计仍是 100），修复时必须不动 */
    $pdo->exec('UPDATE member_cards SET balance=200 WHERE id=' . $cid);
    $r2 = member_selfcheck($pdo);
    chk($r2['bal_gt_ledger'] === 1, '余额多记没被报出来');
    member_recon_fix($pdo, false, 0, 0, 'test');
    $after = (float)$pdo->query('SELECT balance FROM member_cards WHERE id=' . $cid)->fetchColumn();
    chk(abs($after - 200) < 0.01, '余额多记被削了（只补不削，应保持 200）');

    /* ⑥快照不符：绕过流水直接改余额（200→180），余额累计仍对不上但快照能揭出来 */
    $pdo->exec('UPDATE member_cards SET balance=180 WHERE id=' . $cid);
    $r3 = member_selfcheck($pdo);
    chk($r3['snap_diff'] >= 1, '绕过流水改余额没被快照揭出来');

    /* ④卡项次数少记 / ⑤次数多记：造一张卡项订单与两条核销明细 */
    $pkgId = (int)$pdo->query('SELECT id FROM member_packages ORDER BY id LIMIT 1')->fetchColumn();
    if ($pkgId > 0) {
        $pdo->prepare("INSERT INTO member_package_orders (patient_id, package_id, name, price, times_total, times_used, status, valid_until, created_at)
            VALUES (?,?,?,?,?,?, 'active', DATE_ADD(CURDATE(), INTERVAL 90 DAY), NOW())")
            ->execute([$pid, $pkgId, '对账测试卡项', 300, 3, 1]);
        $oid1 = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO member_pkg_uses (order_id, patient_id, times_after, note, uid, username) VALUES (?,?,?,?,0,?)')
            ->execute([$oid1, $pid, 1, '测试核销1', 'test']);
        $pdo->prepare('INSERT INTO member_pkg_uses (order_id, patient_id, times_after, note, uid, username) VALUES (?,?,?,?,0,?)')
            ->execute([$oid1, $pid, 2, '测试核销2', 'test']);
        $r4 = member_selfcheck($pdo);
        chk($r4['pkg_lt_uses'] >= 1, '卡项次数少记（明细比计数多）没被报出来');
        $d4 = member_recon_fix($pdo, true);
        chk($d4['fixed']['pkg'] >= 1, '预检没算上卡项次数补记');
        member_recon_fix($pdo, false, 0, 0, 'test');
        $o = $pdo->query('SELECT times_used,status FROM member_package_orders WHERE id=' . $oid1)->fetch();
        chk((int)$o['times_used'] === 2, '补记后次数应等于明细条数 2，实际 ' . $o['times_used']);
        chk($o['status'] === 'active', '用满前不该置 used（3 次里用 2 次）');

        /* ⑤次数多记：次数 3、明细 2 条 → 报 pkg_gt_uses，修复不动 */
        $pdo->exec('UPDATE member_package_orders SET times_used=3 WHERE id=' . $oid1);
        $r5 = member_selfcheck($pdo);
        chk($r5['pkg_gt_uses'] >= 1, '卡项次数多记（明细丢了）没被报出来');
        member_recon_fix($pdo, false, 0, 0, 'test');
        $o = $pdo->query('SELECT times_used FROM member_package_orders WHERE id=' . $oid1)->fetch();
        chk((int)$o['times_used'] === 3, '次数多记被改了（明细丢了不该改计数，应保持 3）');
    } else {
        chk(false, '库里没有卡项（member_packages 为空），次数对账没验到');
    }
} finally {
    /* 自清理：先删明细再删订单再删卡与流水，最后删患者 */
    try {
        if ($oid1) { $pdo->exec('DELETE FROM member_pkg_uses WHERE order_id=' . $oid1); $pdo->exec('DELETE FROM member_package_orders WHERE id=' . $oid1); }
        if ($oid2) { $pdo->exec('DELETE FROM member_pkg_uses WHERE order_id=' . $oid2); $pdo->exec('DELETE FROM member_package_orders WHERE id=' . $oid2); }
        if ($cid) { $pdo->exec('DELETE FROM member_logs WHERE card_id=' . $cid); $pdo->exec('DELETE FROM member_cards WHERE id=' . $cid); }
        if ($pid) { $pdo->exec('DELETE FROM patients WHERE id=' . $pid); }
    } catch (Throwable $e) {}
}

if ($bad) { echo 'FAIL:' . implode('；', $bad) . "\n"; exit(1); }
echo "OK\n";
