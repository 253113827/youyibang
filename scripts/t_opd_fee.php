<?php
/* 有医帮 - 接诊保存的费用构成判据行为验证（CLI）
 *
 * 验的是「保存病历会不会顺手把费用清零」这一类静默损坏：
 *   ① 没有处方明细（历史导入型）时，未提交处方 → 费用保留原值，不许归零；
 *   ② 同上，提交空处方 → 也保留（本来就没有明细可依据，「空」不等于「清零」）；
 *   ③ 本来有处方行、这次提交空 → 这才是用户明确清空，归零并回报 rx_cleared；
 *   ④ 提交处方条目 → 按条目重算（与 fee_compose 同一式子）；
 *   ⑤ 检查/治疗项同理：有明细可依据才归零，没有明细保留；只提交一边时另一边按库里明细算，不许当成 0。
 *
 * 造数、验完自清理。输出 OK 或 FAIL:原因。
 * 判据必须看「写之前」的库状态（pre）：处方行先被删掉再算，就永远判不出「本来有」。
 */
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/fee.php';

$pdo = db();
$made = [];
$bad = [];
function t_chk(bool $cond, string $msg): void { global $bad; if (!$cond) $bad[] = $msg; }

try {
    $ins = $pdo->prepare("INSERT INTO visits (patient_id,doctor_id,status,reg_fee,herb_fee,drug_fee,treat_fee,total_fee,visit_type,clinic_id,doctor_name_snap)
        VALUES (0,1,'done',10,?,0,?,?,'初诊',0,'构成判据验证')");
    $mk = function (float $herb, float $treat) use ($pdo, $ins) {
        $ins->execute([$herb, $treat, round(10 + $herb + $treat, 2)]);
        return (int)$pdo->lastInsertId();
    };
    $rxIns = $pdo->prepare("INSERT INTO prescriptions (visit_id,type,items,doses,total) VALUES (?,'chinese',?,1,?)");
    $recIns = $pdo->prepare("INSERT INTO opd_records (visit_id,chief_complaint,auxiliary_exam,treatments) VALUES (?,'验证',?,?)");

    $items = json_encode([['name' => '黄芪', 'price' => 0.15, 'qty' => 10, 'type' => 'chinese']], JSON_UNESCAPED_UNICODE);

    /* ① 导入型：有费用、无处方行，未提交处方 */
    $v1 = $mk(100, 0); $made[] = $v1;
    $r1 = fee_opd_parts($pdo, $v1, ['rx_posted' => false]);
    t_chk(abs($r1['parts']['herb'] - 100.0) < 0.001, '没有处方明细时，未提交处方却把中药费清零了');
    t_chk(in_array('herb', $r1['kept'], true), '保留原值的中药费没有回报 kept');

    /* ② 导入型：提交空处方，仍应保留（本来就没有明细可依据） */
    $v2 = $mk(100, 0); $made[] = $v2;
    $r2 = fee_opd_parts($pdo, $v2, ['rx_posted' => true, 'rx_items' => []]);
    t_chk(abs($r2['parts']['herb'] - 100.0) < 0.001, '导入型就诊提交空处方就把费用归零了（空≠清零）');
    t_chk($r2['rx_cleared'] === false, '导入型就诊被误报成「用户清空处方」');

    /* ③ 本来有处方行、提交空 → 明确清空 */
    $v3 = $mk(1.50, 0); $made[] = $v3;
    $rxIns->execute([$v3, $items, 1.50]);
    $r3 = fee_opd_parts($pdo, $v3, ['rx_posted' => true, 'rx_items' => [],
        'pre' => ['had_rx' => 1, 'aux' => [], 'trt' => []]]);
    t_chk(abs($r3['parts']['herb']) < 0.001, '有处方行时提交空处方没有归零（用户清空没生效）');
    t_chk($r3['rx_cleared'] === true, '明确清空没有回报 rx_cleared');

    /* ④ 提交处方条目 → 按条目重算 */
    $v4 = $mk(0, 0); $made[] = $v4;
    $r4 = fee_opd_parts($pdo, $v4, ['rx_posted' => true,
        'rx_items' => [['name' => '黄芪', 'price' => 0.15, 'qty' => 10, 'type' => 'chinese']]]);
    t_chk(abs($r4['parts']['herb'] - 1.50) < 0.001, '提交处方条目后中药费没有按条目重算');
    t_chk(($r4['src']['herb'] ?? '') === 'posted', '重算没有回报 posted');

    /* ⑤ 检查/治疗：有明细时清空才归零，没明细时保留 */
    $v5 = $mk(0, 60); $made[] = $v5;
    $recIns->execute([$v5, json_encode([['name' => '血常规', 'price' => 60, 'times' => 1]], JSON_UNESCAPED_UNICODE), '[]']);
    /* 清空要两边都提交空：只提交治疗项为空时，检查项没提交（保留库里明细），
       治疗费应当只剩检查那 60 元，不能当成「全清」——这条由下面的 ⑦ 单独验。 */
    $r5 = fee_opd_parts($pdo, $v5, ['aux_posted' => true, 'aux_items' => [], 'trt_posted' => true, 'trt_items' => [],
        'pre' => ['had_rx' => 0, 'aux' => [['name' => '血常规', 'price' => 60, 'times' => 1]], 'trt' => []]]);
    t_chk(abs($r5['parts']['treat']) < 0.001, '有检查明细时提交空治疗项没有归零');
    $v6 = $mk(0, 60); $made[] = $v6;
    $r6 = fee_opd_parts($pdo, $v6, ['trt_posted' => true, 'trt_items' => [],
        'pre' => ['had_rx' => 0, 'aux' => [], 'trt' => []]]);
    t_chk(abs($r6['parts']['treat'] - 60.0) < 0.001, '没有检查治疗明细时提交空数组把治疗费清零了');

    /* ⑥ 只提交一边：另一边按库里明细算，不许当成 0 */
    $v7 = $mk(0, 0); $made[] = $v7;
    $r7 = fee_opd_parts($pdo, $v7, ['trt_posted' => true, 'trt_items' => [['name' => '推拿', 'price' => 50, 'times' => 1]],
        'pre' => ['had_rx' => 0, 'aux' => [['name' => '血常规', 'price' => 60, 'times' => 1]], 'trt' => []]]);
    t_chk(abs($r7['parts']['treat'] - 110.0) < 0.001, '只提交治疗项时，库里已有的检查费被当成 0 了');

    echo $bad ? ('FAIL:' . implode('；', $bad) . "\n") : "OK\n";
} catch (Throwable $e) {
    echo 'FAIL:' . $e->getMessage() . "\n";
} finally {
    foreach ($made as $id) {
        foreach (["DELETE FROM prescriptions WHERE visit_id=$id", "DELETE FROM opd_records WHERE visit_id=$id", "DELETE FROM visits WHERE id=$id"] as $sql) {
            try { $pdo->exec($sql); } catch (Throwable $e) { }
        }
    }
}
