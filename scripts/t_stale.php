<?php
/* 挂起就诊收口的行为验证（第 68 章）：造三条跨天挂起就诊，三种判据各一条，跑一次惰性收口，
 * 期望——有病历/处方的补完成、三样全空的作废、收了钱却没写病历的原地不动。
 *
 * 为什么要造三条而不是拿线上现成的：线上那批已经被收口过了，再跑一次全是 0，验不出分支。
 * 三条分别对应 closeable / voidable / ambiguous 三个判决，任何一条判错就 BAD。
 * 跑完把自己造的数据全删掉（处方、收费单、就诊），不留痕迹。
 *
 * 用法：php scripts/t_stale.php   输出 OK / BAD:... / NOSAMPLE */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/appt.php';

$p = db();
$pid = (int)$p->query("SELECT id FROM patients WHERE is_deleted=0 ORDER BY id LIMIT 1")->fetchColumn();
if (!$pid) { echo 'NOSAMPLE'; exit; }
$uid = (int)$p->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$uid = $uid > 0 ? $uid : 1;

/* 20 天前：超过惰性收口阈值（14 天），三条都会进 sweep 的视野 */
$day = date('Y-m-d H:i:s', strtotime('-20 day'));
$mk = $p->prepare("INSERT INTO visits (patient_id, doctor_id, status, reg_fee, registered_at, visit_type, source)
    VALUES (?, ?, 'waiting', 10.00, ?, '未知', 'opd')");
$ids = [];
foreach (['A', 'B', 'C'] as $k) { $mk->execute([$pid, $uid, $day]); $ids[$k] = (int)$p->lastInsertId(); }

/* B：有处方＝医生确实看过，缺的只是那一下点击 → 应补完成
 * C：有已结算收费单但没有病历/处方＝收了钱却说不清看了什么 → 判不了，应原地不动 */
$p->prepare("INSERT INTO prescriptions (visit_id, type, items, doses, total) VALUES (?, 'western', '[]', NULL, 0)")
    ->execute([$ids['B']]);
$p->prepare("INSERT INTO charge_orders (order_no, visit_id, patient_id, total, paid, status, paid_at)
    VALUES (?, ?, ?, 10.00, 10.00, 'paid', NOW())")
    ->execute(['M68' . $ids['C'], $ids['C'], $pid]);

try {
    visit_stale_sweep($p, 14);
    $st = $p->prepare('SELECT status FROM visits WHERE id=?');
    $sa = ''; $sb = ''; $sc = '';
    $st->execute([$ids['A']]); $sa = (string)$st->fetchColumn();
    $st->execute([$ids['B']]); $sb = (string)$st->fetchColumn();
    $st->execute([$ids['C']]); $sc = (string)$st->fetchColumn();
    $fc = visit_stale_facts($p, $ids['C']);
    /* 幂等：再跑一次不该再动任何一条（A 已作废、B 已完成、C 判不了） */
    $again = visit_stale_sweep($p, 14);
    $ok = ($sa === 'cancelled' && $sb === 'done' && $sc === 'waiting'
        && $fc['ambiguous'] === 1 && (int)$again['closed'] === 0 && (int)$again['voided'] === 0);
    echo $ok ? 'OK' : 'BAD:' . $sa . '/' . $sb . '/' . $sc . '/amb' . $fc['ambiguous']
        . '/again' . (int)$again['closed'] . '-' . (int)$again['voided'];
} finally {
    $in = implode(',', $ids);
    $p->exec("DELETE FROM prescriptions WHERE visit_id IN ($in)");
    $p->exec("DELETE FROM charge_orders WHERE visit_id IN ($in)");
    $p->exec("DELETE FROM visits WHERE id IN ($in)");
}
