<?php
/* 手机号匹配点走盲索引的行为验证（第 69 章）：造「同号同日、就诊已完成、预约没关联」的旧数据，
 * 跑 appt_fix 的旧数据段与 visit_done_sync_appts 的回退段，期望都能修上。
 *
 * 为什么要造数：线上剩的两条悬空预约，同日就诊都是第 68 章作废掉的（cancelled），没有 done
 * 的就诊可对，所以 fixed=0 是正确结果、验不出分支。要证明盲索引这条路真的通，必须自己造。
 *
 * 两段分开验、用不同日期：appt_fix 会把 a1 的 visit_id 写成当天唯一那条 done 就诊；
 * 如果两段同日期，appt_fix 先占掉 v2，回退段的「无关联才回退」闸就会正确拦住，
 * 反倒验不出回退段——那是测试设计的问题，不是代码的问题。
 *
 * 同时验反向：拿密文列 a.phone 去比 p.phone 命中 0 条。注意造数时患者与预约的号码必须
 * 各自 phone_fields() 生成（各一次加密、IV 不同），复用同一个密文串会造出「密文相等」的
 * 假象，对照就失效了。
 *
 * 跑完把自己造的数据全删掉（预约、就诊、患者），不留痕迹。
 *
 * 用法：php scripts/t_phone_h.php   输出 OK / BAD:... / NOSAMPLE */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/appt.php';
require_once __DIR__ . '/../lib/phone.php';
require_once __DIR__ . '/../lib/name.php';

$p = db();
$bad = [];
function chk69(bool $cond, string $msg, array &$bad) { if (!$cond) $bad[] = $msg; }

$dayA = date('Y-m-d', strtotime('-3 day'));
$dayB = date('Y-m-d', strtotime('-4 day'));
$plain = '13900006969';
$nf = name_fields('验证六九');
$uid = (int)$p->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$uid = $uid > 0 ? $uid : 1;

$pid = 0; $v1 = 0; $v2 = 0; $a1 = 0; $a2 = 0;
try {
    $pfP = phone_fields($plain);
    $p->prepare('INSERT INTO patients (name, name_h, gender, phone, phone_h, id_h, clinic_id, is_deleted)
        VALUES (?,?,?,?,?,?,0,0)')
      ->execute([$nf['name'], $nf['name_h'], '男', $pfP['phone'], $pfP['phone_h'], '']);
    $pid = (int)$p->lastInsertId();

    $ins = $p->prepare("INSERT INTO visits (patient_id, doctor_id, status, registered_at, finished_at, source)
        VALUES (?,?,'done',?,NOW(),'test')");
    $ins->execute([$pid, $uid, $dayA . ' 09:00:00']);
    $v1 = (int)$p->lastInsertId();
    $ins->execute([$pid, $uid, $dayB . ' 09:00:00']);
    $v2 = (int)$p->lastInsertId();

    /* 预约的号码另生成一次：同一个明文、不同 IV，密文必然不同 */
    $pfA = phone_fields($plain);
    $ia = $p->prepare("INSERT INTO appointments (name, name_h, gender, phone, phone_h, id_card, id_h, dept, doctor,
        visit_date, time_period, time_slot, queue_no, status, source, visit_id)
        VALUES (?,?,?,?,?,?,'','中医科','验证医生',?,'上午','09:00',1,?,'test',NULL)");
    $ia->execute([$nf['name'], $nf['name_h'], '男', $pfA['phone'], $pfA['phone_h'], '', $dayA, 'in_visit']);
    $a1 = (int)$p->lastInsertId();
    $ia->execute([$nf['name'], $nf['name_h'], '男', $pfA['phone'], $pfA['phone_h'], '', $dayB, 'pending']);
    $a2 = (int)$p->lastInsertId();

    /* 反向对照：密文等值比对必须命中 0 条（原先的错法） */
    $st = $p->prepare('SELECT COUNT(*) FROM appointments a JOIN patients p ON p.id=? WHERE a.phone = p.phone AND a.id IN (?,?)');
    $st->execute([$pid, $a1, $a2]);
    chk69((int)$st->fetchColumn() === 0, '密文等值 a.phone=p.phone 命中了（对照失效，检查造数是否复用了同一密文）', $bad);

    /* 正向：盲索引等值比对必须命中 2 条 */
    $st = $p->prepare('SELECT COUNT(*) FROM appointments a JOIN patients p ON p.id=? WHERE a.phone_h = p.phone_h AND a.id IN (?,?)');
    $st->execute([$pid, $a1, $a2]);
    chk69((int)$st->fetchColumn() === 2, '盲索引 a.phone_h=p.phone_h 没命中 2 条', $bad);

    /* appt_fix 旧数据段：应把 a1（in_visit）修成 done 并写回 visit_id=v1 */
    $n = appt_fix($p);
    chk69($n >= 1, "appt_fix 修复条数为 {$n}（应为 ≥1）", $bad);
    $r = $p->query('SELECT status, visit_id FROM appointments WHERE id=' . $a1)->fetch();
    chk69((string)$r['status'] === 'done', 'a1 未被 appt_fix 标完成（当前 ' . (string)$r['status'] . '）', $bad);
    chk69((int)$r['visit_id'] === $v1, 'a1 未写回 visit_id=v1（当前 ' . (string)$r['visit_id'] . '）', $bad);

    /* visit_done_sync_appts 回退段：v2 没有关联预约，应带走 a2（pending） */
    $n2 = visit_done_sync_appts($p, $v2);
    chk69($n2 >= 1, "visit_done_sync_appts 回退段联动条数为 {$n2}（应为 ≥1）", $bad);
    $r2 = $p->query('SELECT status FROM appointments WHERE id=' . $a2)->fetch();
    chk69((string)$r2['status'] === 'done', 'a2 未被回退段联动标完成（当前 ' . (string)$r2['status'] . '）', $bad);

    /* 幂等：再跑一次都不该再动自己造的那两条 */
    $n3 = appt_fix($p);
    $n4 = visit_done_sync_appts($p, $v2);
    chk69($n3 === 0 && $n4 === 0, "重复执行不幂等（appt_fix={$n3}, sync={$n4}）", $bad);
} finally {
    if ($a1) $p->prepare('DELETE FROM appointments WHERE id IN (?,?)')->execute([$a1, $a2]);
    if ($v1) $p->prepare('DELETE FROM visits WHERE id IN (?,?)')->execute([$v1, $v2]);
    if ($pid) $p->prepare('DELETE FROM patients WHERE id=?')->execute([$pid]);
}

echo $bad ? 'BAD: ' . implode('；', $bad) : 'OK';
