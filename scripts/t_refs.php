<?php
/* 有医帮 - 引用完整性行为验证（CLI）
 *
 * 验四件事，都是「不报错但不成立」的：
 *   ① 挂空引用不是 NULL：预约挂着已删就诊时，appt_fix 必须能看见它并修上
 *      （原来按 `visit_id IS NULL` 找，挂空引用既不是 NULL、也没真关联，永远漏掉）；
 *   ② 合并改挂清单覆盖核销记录（member_pkg_uses 原先是漏的）：合并后核销记录必须跟到保留档案；
 *   ③ 孤儿扫描能报出挂空引用（按 schema 取全集，不靠人记）；
 *   ④ 无归属内容可清理（--dry 只报数、真删后归零）。
 *
 * 造数、验完自清理。输出 OK 或 FAIL:原因。
 */
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/phone.php';
require_once __DIR__ . '/../lib/name.php';
require_once __DIR__ . '/../lib/appt.php';
require_once __DIR__ . '/../lib/merge.php';
require_once __DIR__ . '/../lib/refs.php';
require_once __DIR__ . '/../lib/member.php'; /* 卡项次数与核销明细的对账要按同一份用量口径算 */

$pdo = db();
$made = ['patients' => [], 'visits' => [], 'appts' => [], 'pkg' => [], 'pkg_uses' => [], 'opd' => []];

function t_pat(PDO $pdo, string $name, string $phone): int {
    $nf = name_fields($name);
    $pf = phone_fields($phone);
    $st = $pdo->prepare("INSERT INTO patients (name, name_h, gender, age, phone, phone_h, id_h, clinic_id, source, is_deleted)
        VALUES (?,?,?,?,?,?,?,0,?,0)");
    $st->execute([$nf['name'], $nf['name_h'], '男', '30', $pf['phone'], $pf['phone_h'], '', '验证']);
    return (int)$pdo->lastInsertId();
}

try {
    $tag = '引用完整性验证' . date('His');
    $phone = '13900000071';
    $pa = t_pat($pdo, $tag . '甲', $phone);  $made['patients'][] = $pa;
    $pb = t_pat($pdo, $tag . '乙', $phone);  $made['patients'][] = $pb; /* 同号同名不同档案：模拟重复建档 */

    /* ---- ② 合并改挂：核销记录与就诊必须跟到保留档案 ---- */
    /* 核销记录必须有 order_id（孤儿扫描按 >0 才算引用）。线上卡项订单表是空的，
     * 借不到就自己造一张——不造的话这条验证等于没验（第一次跑就是这么静默通过的）。 */
    $oid = (int)$pdo->query("SELECT id FROM member_package_orders ORDER BY id LIMIT 1")->fetchColumn();
    if ($oid <= 0) {
        $pdo->prepare("INSERT INTO member_package_orders (patient_id, package_id, name, price, times_total, times_used, status)
            VALUES (?,?,?,?,?,?,?)")->execute([$pb, 0, '引用完整性验证包', 0, 5, 1, 'active']);
        $oid = (int)$pdo->lastInsertId();
        $made['pkg'][] = $oid;
    }
    $pdo->prepare("INSERT INTO member_pkg_uses (order_id, patient_id, times_after, note) VALUES (?,?,?,?)")
        ->execute([$oid, $pb, 1, '引用完整性验证']);
    $made['pkg_uses'][] = (int)$pdo->lastInsertId();
    if ($oid <= 0) throw new RuntimeException('核销记录没有 order_id，验证前提不成立');
    $st = $pdo->prepare("INSERT INTO visits (patient_id, doctor_id, doctor_name_snap, status, visit_type, reg_fee, registered_at)
        VALUES (?,?,?,?,?,?,NOW())");
    $st->execute([$pb, 1, '验证医生', 'done', '初诊', 10]);
    $vb = (int)$pdo->lastInsertId(); $made['visits'][] = $vb;

    $mg = patient_merge($pdo, $pa, $pb);
    $made['patients'] = [$pa, $pb]; /* 源档案已被软删除（行还在），清理时两行都要删 */
    $movedUses = (int)$pdo->query("SELECT COUNT(*) FROM member_pkg_uses WHERE patient_id=$pa")->fetchColumn();
    $movedVis  = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE patient_id=$pa")->fetchColumn();
    if ($movedUses !== 1 || $movedVis < 1) {
        throw new RuntimeException('合并没把核销记录/就诊改挂到保留档案（uses=' . $movedUses . ' visits=' . $movedVis . '）');
    }
    /* 改挂清单完整性：库里含 patient_id 的表必须全被清单或白名单覆盖 */
    $pm = patient_ref_missing($pdo);
    if (!$pm['ok']) {
        throw new RuntimeException('改挂清单漏表：' . implode('、', array_keys($pm['missing'])));
    }

    /* ---- ① 挂空引用不是 NULL：预约挂已删就诊，appt_fix 必须看得见 ---- */
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $st = $pdo->prepare("INSERT INTO visits (patient_id, doctor_id, doctor_name_snap, status, visit_type, reg_fee, registered_at, finished_at)
        VALUES (?,?,?,?,?,?,?,?)");
    $st->execute([$pa, 1, '验证医生', 'done', '初诊', 10, $yesterday . ' 09:00:00', $yesterday . ' 09:30:00']);
    $vDone = (int)$pdo->lastInsertId(); $made['visits'][] = $vDone;
    /* 一条预约：号码盲索引与档案一致、日期是昨天、状态就诊中、visit_id 指向不存在的就诊 */
    $pf = phone_fields($phone);
    $ghost = 999999; /* 肯定不存在的就诊 id */
    $nf2 = name_fields($tag . '乙');
    $st = $pdo->prepare("INSERT INTO appointments (name, name_h, phone, phone_h, id_h, visit_date, status, visit_id, source, queue_no)
        VALUES (?,?,?,?,?,?,?,?,?,1)");
    $st->execute([$nf2['name'], $nf2['name_h'], $pf['phone'], $pf['phone_h'], '', $yesterday, 'in_visit', $ghost, '现场']);
    $aid = (int)$pdo->lastInsertId(); $made['appts'][] = $aid;
    /* 先确认它确实挂空（否则这条验证等于没验） */
    $alive = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE id=$ghost")->fetchColumn();
    if ($alive !== 0) throw new RuntimeException('造的 ghost 就诊居然存在，验证前提不成立');
    $fixed = appt_fix($pdo);
    $st = $pdo->prepare("SELECT status, visit_id FROM appointments WHERE id=?");
    $st->execute([$aid]);
    $row = $st->fetch();
    if (!$row || (string)$row['status'] !== 'done' || (int)$row['visit_id'] !== $vDone) {
        throw new RuntimeException('挂空引用的预约没被修上（fixed=' . $fixed . ' status=' . ($row['status'] ?? '-')
            . ' visit_id=' . ($row['visit_id'] ?? '-') . '）——IS NULL 判据看不见它');
    }

    /* ---- ③ 孤儿扫描：造一条挂空病历，扫描必须报出来 ---- */
    /* opd_records 没有 id 列（主键是 visit_id），所以按 visit_id 记与删 */
    $pdo->prepare("INSERT INTO opd_records (visit_id, chief_complaint, diagnosis) VALUES (?,?,?)")
        ->execute([$ghost, '引用完整性验证', '']);
    $made['opd'][] = $ghost;
    $sc = ref_orphan_scan($pdo);
    if (empty($sc['tables']['opd_records']['visit_id'])) {
        throw new RuntimeException('孤儿扫描没报出挂空病历');
    }

    /* ---- ④ 无归属内容清理：dry 只报数、真删归零 ---- */
    $dry = ref_purge_unowned($pdo, true);
    if ($dry['total'] < 1) throw new RuntimeException('清理预检没数出无归属记录');
    $real = ref_purge_unowned($pdo, false);
    if ($real['total'] < 1) throw new RuntimeException('清理没删掉无归属记录');
    $made['opd'] = []; /* 已被清理，别再按 visit_id 删一遍 */
    $sc2 = ref_orphan_scan($pdo);
    if (!empty($sc2['tables']['opd_records']['visit_id'])) {
        throw new RuntimeException('清理后仍报挂空病历');
    }

    echo "OK\n";
} catch (Throwable $e) {
    echo 'FAIL:' . $e->getMessage() . "\n";
} finally {
    /* 自清理：先删子行再删父行。每条单独 try——清理语句自己抛错会中断后面所有删除，
     * 上一次失败就是这么把测试档案留在库里的（patients 442/443）。 */
    $del = function (PDO $pdo, string $sql) { try { $pdo->exec($sql); } catch (Throwable $e) { /* 已删/不存在都算清干净 */ } };
    foreach ($made['pkg_uses'] as $id) $del($pdo, "DELETE FROM member_pkg_uses WHERE id=$id");
    foreach ($made['pkg'] as $id) $del($pdo, "DELETE FROM member_package_orders WHERE id=$id");
    foreach ($made['opd'] as $vid) $del($pdo, "DELETE FROM opd_records WHERE visit_id=$vid");
    foreach ($made['appts'] as $id) $del($pdo, "DELETE FROM appointments WHERE id=$id");
    foreach ($made['visits'] as $id) $del($pdo, "DELETE FROM visits WHERE id=$id");
    foreach ($made['patients'] as $id) {
        $del($pdo, "DELETE FROM phone_idx WHERE patient_id=$id");
        $del($pdo, "DELETE FROM name_idx WHERE patient_id=$id");
        $del($pdo, "DELETE FROM id_idx WHERE patient_id=$id");
        $del($pdo, "DELETE FROM patients WHERE id=$id");
    }
}
