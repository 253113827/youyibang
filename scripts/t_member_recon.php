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
 *   ⑥快照不符（绕过流水直接改余额）→ 报 snap_diff，修复不动余额（那是人改的，不是账算错了）；
 *   ⑦累计充值少记（绕过流水改 total_recharge）→ 报 rec_lt_ledger，补记后=账本充值合计、等级跟着升；
 *   ⑧累计充值多记 → 报 rec_gt_ledger，修复不动；
 *   ⑨累计消费少记 → 报 cons_lt_ledger，补记后=账本消费净额；
 *   ⑩累计消费多记 → 报 cons_gt_ledger，修复不动。
 *
 * 为什么累计字段也要对账：它们是累加型冗余列（充值加、消费加、退卡减），靠「读现值再写回」
 * 维护，与流水之间没有任何强制关系；而等级是按累计充值判定的——累计充值这个数说谎，等级、
 * 折扣、权益一起说谎。第 77 章建的通道只补余额/积分/次数，补完累计字段照样不符，等于修了一半。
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

    /* ⑦⑧⑨⑩累计充值/累计消费：先走真实入口再充 1000（累计充值到 1100，够到银卡门槛 1000），
     * 然后绕过流水改累计字段——模拟历史导入/手工改库这类不经过 member_write_log 的动作。 */
    member_recharge($pdo, $pid, 1000, 'cash', '对账测试充值2', 0, 'test');
    $recLed = (float)$pdo->query('SELECT IFNULL(SUM(amount),0) FROM member_logs WHERE card_id=' . $cid . " AND kind='recharge'")->fetchColumn();
    chk(abs($recLed - 1100) < 0.01, '造数前提不成立：账本充值合计应为 1100，实际 ' . $recLed);

    /* ⑦累计充值少记 + 等级被压回普通 */
    $pdo->exec('UPDATE member_cards SET total_recharge=60, level=\'normal\' WHERE id=' . $cid);
    $r6 = member_selfcheck($pdo);
    chk($r6['rec_lt_ledger'] === 1 && abs($r6['rec_delta'] - 1040) < 0.01, '累计充值少记没报对（应为 1 张卡、差 1040）');
    chk($r6['lvl_diff'] >= 1, '等级与累计充值不符没被提示出来');
    $d6 = member_recon_fix($pdo, true);
    chk($d6['fixed']['rec'] === 1, '预检没算上累计充值补记');
    member_recon_fix($pdo, false, 0, 0, 'test');
    $acc = $pdo->query('SELECT total_recharge,level FROM member_cards WHERE id=' . $cid)->fetch();
    chk(abs((float)$acc['total_recharge'] - 1100) < 0.01, '补记后累计充值应等于账本 1100，实际 ' . $acc['total_recharge']);
    chk($acc['level'] === member_level_for(1100), '累计充值校正后等级没跟着走（' . $acc['level'] . '，按累计应为 ' . member_level_for(1100) . '）');
    chk((int)$pdo->query('SELECT COUNT(*) FROM member_logs WHERE card_id=' . $cid . " AND kind='adjust' AND note<>''")->fetchColumn() >= 2, '累计字段补记没写流水（下次对账照样不符）');

    /* ⑧累计充值多记：改成 5000（账本仍是 1100），修复必须不动 */
    $pdo->exec('UPDATE member_cards SET total_recharge=5000 WHERE id=' . $cid);
    $r7 = member_selfcheck($pdo);
    chk($r7['rec_gt_ledger'] === 1, '累计充值多记没被报出来');
    $d7 = member_recon_fix($pdo, true);
    chk($d7['fixed']['rec'] === 0, '累计充值多记被当成可修项了（只补不削）');
    member_recon_fix($pdo, false, 0, 0, 'test');
    $after = (float)$pdo->query('SELECT total_recharge FROM member_cards WHERE id=' . $cid)->fetchColumn();
    chk(abs($after - 5000) < 0.01, '累计充值多记被削了（应保持 5000，实际 ' . $after . '）');
    $pdo->exec('UPDATE member_cards SET total_recharge=1100 WHERE id=' . $cid);

    /* ⑨累计消费少记：走真实消费入口 50 元，再把累计消费改成 10 */
    member_consume($pdo, $pid, 50, '对账测试消费', 0, 'test');
    $consLed = (float)$pdo->query('SELECT IFNULL(SUM(-amount),0) FROM member_logs WHERE card_id=' . $cid . " AND kind IN ('consume','pkg_refund')")->fetchColumn();
    chk(abs($consLed - 50) < 0.01, '造数前提不成立：账本消费净额应为 50，实际 ' . $consLed);
    $pdo->exec('UPDATE member_cards SET total_consume=10 WHERE id=' . $cid);
    $r8 = member_selfcheck($pdo);
    chk($r8['cons_lt_ledger'] === 1 && abs($r8['cons_delta'] - 40) < 0.01, '累计消费少记没报对（应为 1 张卡、差 40）');
    $d8 = member_recon_fix($pdo, true);
    chk($d8['fixed']['cons'] === 1, '预检没算上累计消费补记');
    member_recon_fix($pdo, false, 0, 0, 'test');
    $cons = (float)$pdo->query('SELECT total_consume FROM member_cards WHERE id=' . $cid)->fetchColumn();
    chk(abs($cons - 50) < 0.01, '补记后累计消费应等于账本 50，实际 ' . $cons);

    /* ⑩累计消费多记：改成 200，修复必须不动 */
    $pdo->exec('UPDATE member_cards SET total_consume=200 WHERE id=' . $cid);
    $r9 = member_selfcheck($pdo);
    chk($r9['cons_gt_ledger'] === 1, '累计消费多记没被报出来');
    member_recon_fix($pdo, false, 0, 0, 'test');
    $cons = (float)$pdo->query('SELECT total_consume FROM member_cards WHERE id=' . $cid)->fetchColumn();
    chk(abs($cons - 200) < 0.01, '累计消费多记被削了（应保持 200，实际 ' . $cons . '）');

    /* 幂等：累计字段已无可补项（多记的不算可补） */
    $again2 = member_recon_fix($pdo, true);
    chk($again2['fixed']['rec'] === 0 && $again2['fixed']['cons'] === 0, '累计字段修完再预检仍有可修项（修复没收敛）');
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
