<?php
require_once __DIR__ . '/clinical.php'; /* 病历自由文本列密文：患者端读到的是明文 */
require_once __DIR__ . '/mkt.php'; /* 患者端消息中心（mkt_inbox）与后台营销同一份取数口径 */
/* 有医帮 - 患者自助视图（患者端共用）
 * 为什么抽出来：患者自助查询（网页版 patient_query.php）与微信端（wx.php）要展示的是同一件事——
 * 「我的就诊记录 + 处方 + 影像 + 诊所消息」，各写一份必然漂移（字段口径、AI 摘要截断长度、
 * 已读回写都会不一致）。这里做成唯一来源，两个入口都调它，只是时间范围不同。
 *
 * 口径：
 *  - 只给已完成/进行中的就诊，不暴露草稿；
 *  - AI 标注行统一 strip_ai_note 去掉（免责声明在单据底部，正文不重复）；
 *  - 影像只给前 $aiLen 字 AI 摘要，不给全文（患者端不需要长篇）；
 *  - 站内信读到即记已读，患者能看到"读没读过"。 */

/* 就诊摘要：$pids 是患者 id 列表（三要素可能命中多条同人记录，一并取）。
 * $days 是回看天数，网页版 7 天、微信端给更长（患者查历史）。 */
function patient_visits_brief(PDO $pdo, array $pids, int $days = 7, int $aiLen = 160, int $limit = 200): array {
    if (!$pids) return [];
    $in = implode(',', array_fill(0, count($pids), '?'));
    /* INTERVAL 后面的天数直接拼整数（已 int 化），不走占位符：MySQL 对 INTERVAL ? DAY 的预处理支持不稳 */
    /* 作废（cancelled）的不给患者看：一条没有诊断、没有处方的挂号记录，患者看了只会问
       「这次到底算不算看过」。作废本来就是"没形成就诊"，不进入患者的就诊记录。 */
    $st = $pdo->prepare("SELECT v.id, v.registered_at, v.status, o.diagnosis, o.chief_complaint, o.present_illness,
        o.physical_exam, o.inspection, o.notes
        FROM visits v LEFT JOIN opd_records o ON o.visit_id = v.id
        WHERE v.patient_id IN ($in) AND v.status <> 'cancelled'
          AND v.registered_at >= DATE_SUB(NOW(), INTERVAL " . max(1, $days) . " DAY)
        ORDER BY v.registered_at DESC LIMIT " . max(1, $limit));
    $st->execute($pids);
    $visits = clinical_dec_rows($st->fetchAll()); /* 诊断/主诉/现病史/查体/医嘱密文入库 */
    $out = [];
    foreach ($visits as $v) {
        $rst = $pdo->prepare('SELECT type, items, doses FROM prescriptions WHERE visit_id=? ORDER BY id');
        $rst->execute([$v['id']]);
        $rxs = [];
        foreach ($rst->fetchAll() as $r) {
            $items = json_decode((string)$r['items'], true) ?: [];
            $names = [];
            foreach ($items as $it) {
                if ($r['type'] === 'chinese') {
                    $names[] = ($it['name'] ?? '') . (($it['prep'] ?? '') ? '（' . $it['prep'] . '）' : '') . ' ' . ($it['qty'] ?? '') . 'g' . (($it['decoct'] ?? '') ? '，' . $it['decoct'] : '');
                } else {
                    $names[] = ($it['name'] ?? '') . (isset($it['dose']) ? ' ' . ($it['dose'] ?? '') : '');
                }
            }
            if ($names) {
                $rxName = ['western' => '西药处方', 'chinese' => '中药处方', 'infusion' => '输液处方'][$r['type']] ?? $r['type'];
                if ($r['type'] === 'chinese' && (int)($r['doses'] ?? 0) > 0) $rxName .= '（×' . (int)$r['doses'] . '剂）';
                $rxs[] = ['type' => $r['type'], 'label' => $rxName, 'items' => $names];
            }
        }
        $ins = json_decode((string)($v['inspection'] ?? '[]'), true) ?: [];
        $ist = $pdo->prepare('SELECT path, type, ai_result FROM visit_images WHERE visit_id=? ORDER BY id');
        $ist->execute([$v['id']]);
        $photos = array_map(function ($x) use ($aiLen) {
            $ai = trim((string)($x['ai_result'] ?? ''));
            if (mb_strlen($ai) > $aiLen) $ai = mb_substr($ai, 0, $aiLen) . '…';
            return ['path' => $x['path'], 'type' => $x['type'], 'ai' => $ai];
        }, $ist->fetchAll());
        $out[] = [
            'visit_id' => (int)$v['id'],
            'photos' => $photos,
            'date' => substr((string)$v['registered_at'], 0, 16),
            'status' => $v['status'],
            'diagnosis' => strip_ai_note((string)($v['diagnosis'] ?? '')),
            'chief_complaint' => strip_ai_note((string)($v['chief_complaint'] ?? '')),
            'present_illness' => strip_ai_note((string)($v['present_illness'] ?? '')),
            'physical_exam' => strip_ai_note((string)($v['physical_exam'] ?? '')),
            'inspection' => $ins,
            'notes' => strip_ai_note((string)($v['notes'] ?? '')),
            'prescriptions' => $rxs,
        ];
    }
    return $out;
}

/* 站内信（营销触达 inbox 渠道落在这里）。读到即记已读。
 * $markRead=false 时只读不改（诊所端预览用）。 */
function patient_inbox_brief(PDO $pdo, array $pids, int $limit = 20, bool $markRead = true): array {
    $msgs = [];
    foreach ($pids as $pid) {
        foreach (mkt_inbox($pdo, (int)$pid, $limit) as $m) {
            $msgs[] = ['campaign' => $m['campaign'], 'content' => $m['content'], 'sent_at' => substr((string)$m['sent_at'], 0, 16),
                'read' => $m['read_at'] !== null];
            if ($markRead && $m['read_at'] === null) {
                $pdo->prepare('UPDATE mkt_targets SET read_at=NOW() WHERE id=?')->execute([(int)$m['id']]);
            }
        }
    }
    return $msgs;
}

/* 去除历史数据中混入正文的 AI 标注行（免责声明统一在单据底部）。
 * 原定义在 api.php 内，微信端页面用不到它 → 移到本库单点定义，api.php 已改为引用。 */
function strip_ai_note($s) {
    return str_replace(['本整理由 AI 生成，请医生核对', '本整理由AI生成，请医生核对'], '', (string)$s);
}

/* 屏显/叫号台/患者端用的姓名脱敏：保留姓，其余用 ●（大屏挂在诊室外，公开可见）。
 * 原定义在 api.php 内，微信端页面也要用 → 移到本库单点定义。 */
function queue_mask_name(string $n): string {
    $n = trim($n);
    if ($n === '') return '—';
    $len = mb_strlen($n);
    if ($len <= 1) return $n;
    return mb_substr($n, 0, 1) . str_repeat('●', min(3, $len - 1));
}
