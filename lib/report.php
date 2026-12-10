<?php
/* 有医帮 - 经营口径单一实现（业绩报表 / 日报推送 / 开放 API 日统计共用）
 * 为什么单独抽出来：金额与人次口径原先只写在 api.php 的 report_agg 里，日报、开放 API
 * 各自再写一份就会漂——同一张库算出三个收入数字，对账时没人能解释差在哪。
 * 这里的口径是：收入按 visits.total_fee（只算业务事实，不按收费单求和），
 * 退款单列 refund_fee，净收入=收入-退款；新增患者按 patients.created_at 且未删除。 */

require_once __DIR__ . '/fee.php'; /* 净额公式单一实现 */

function report_agg_pdo(PDO $pdo, string $from, string $to, int $doctorId = 0): array {
    $dw = $doctorId > 0 ? ' AND doctor_id=?' : '';
    /* 费用构成只统计已完成就诊（status='done'）：未完成（waiting/in_visit）的挂号费还没结算，
       算进去就会出现「挂号费比总收入还高」这种自相矛盾的数字——管理层第一眼就会问是不是算错了。
       人次仍按全部就诊计（当天确实来过），另给已完成/未完成两个数，让"27 人次里有 2 个没走完"可解释。
       未完成口径必须显式写 waiting/in_visit，不能用「总数-已完成」：作废（cancelled）的挂号既没
       完成也没在等，减出来的"未完成"会把已经放弃的挂号算成"还在等"，报表永远带着几个解释不清
       的未完成数。 */
    $st = $pdo->prepare("SELECT COUNT(*) visits, COUNT(DISTINCT patient_id) pts,
        SUM(status='done') done_visits,
        IFNULL(SUM(status IN ('waiting','in_visit')),0) unfinished_visits,
        IFNULL(SUM(status='cancelled'),0) cancelled_visits,
        COALESCE(SUM(total_fee),0) revenue,
        COALESCE(SUM(CASE WHEN status='done' THEN reg_fee ELSE 0 END),0) reg,
        COALESCE(SUM(CASE WHEN status='done' THEN herb_fee ELSE 0 END),0) herb,
        COALESCE(SUM(CASE WHEN status='done' THEN treat_fee ELSE 0 END),0) treat,
        COALESCE(SUM(CASE WHEN status='done' THEN drug_fee ELSE 0 END),0) drug,
        SUM(visit_type='初诊') first_cnt, SUM(visit_type='复诊') revisit_cnt,
        SUM(pay_status='refunded') refund_cnt,
        COALESCE(SUM(CASE WHEN pay_status='refunded' THEN total_fee ELSE 0 END),0) refund_fee
        FROM visits WHERE registered_at BETWEEN ? AND ?$dw");
    $p = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($doctorId > 0) $p[] = $doctorId;
    $st->execute($p);
    $r = $st->fetch() ?: [];
    $visits = (int)($r['visits'] ?? 0);
    $revenue = round((float)($r['revenue'] ?? 0), 2);
    $refund = round((float)($r['refund_fee'] ?? 0), 2);
    $st = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE created_at BETWEEN ? AND ? AND is_deleted=0");
    $st->execute([$from . ' 00:00:00', $to . ' 23:59:59']);
    $newPts = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) c, COALESCE(SUM(paid),0) amt FROM charge_orders WHERE status='paid' AND paid_at BETWEEN ? AND ?");
    $st->execute([$from . ' 00:00:00', $to . ' 23:59:59']);
    $ch = $st->fetch() ?: [];
    $rv = (int)($r['revisit_cnt'] ?? 0);
    $doneVisits = (int)($r['done_visits'] ?? 0);
    $unfinished = (int)($r['unfinished_visits'] ?? 0);
    return ['visits' => $visits, 'done_visits' => $doneVisits, 'unfinished_visits' => $unfinished,
        'cancelled_visits' => (int)($r['cancelled_visits'] ?? 0),
        'patients' => (int)($r['pts'] ?? 0), 'revenue' => $revenue,
        'net_revenue' => fee_net($revenue, $refund), 'refund_cnt' => (int)($r['refund_cnt'] ?? 0),
        'refund_fee' => $refund, 'avg_fee' => $visits > 0 ? round($revenue / $visits, 2) : 0.0,
        'reg' => round((float)($r['reg'] ?? 0), 2), 'herb' => round((float)($r['herb'] ?? 0), 2),
        'treat' => round((float)($r['treat'] ?? 0), 2), 'drug' => round((float)($r['drug'] ?? 0), 2),
        'first_cnt' => (int)($r['first_cnt'] ?? 0), 'revisit_cnt' => $rv,
        'revisit_rate' => $visits > 0 ? round($rv / $visits * 100, 1) : 0.0,
        'new_patients' => $newPts, 'charge_cnt' => (int)($ch['c'] ?? 0),
        'charge_paid' => round((float)($ch['amt'] ?? 0), 2)];
}

/* 环比：上期为 0 时返回 null（不返回 0%，也不返回 100%，否则"从无到有"会被读成"持平"） */
function report_delta_pdo($now, $prev) {
    $prev = (float)$prev;
    if ($prev == 0.0) return null;
    return round(((float)$now - $prev) / $prev * 100, 1);
}
