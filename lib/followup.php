<?php
/* 客户自动分析与随访（共享库）
 * 抽成共享库的原因：api.php 要用它做分层统计与任务生成，followup.php 页面要用它决定
 * 按钮可用性与分层说明。分层口径只能有一份，否则两边必然漂移。
 *
 * 分层口径一律用聚合 SQL 算，不把患者明细拉到 PHP 里循环——患者上万时后者会拖垮请求。
 * 六层定义见 fu_layers()，每层都写明「依据」与「为什么这一层要单独分」。
 */

require_once __DIR__ . '/crypt.php'; /* 随访触达要落手机号/姓名的加密列；本文件也可能被脚本单独引入 */

/* 分层定义：kind => 元信息 + 该层的聚合 SQL
 * 统一输出列：pid name archive_no phone gender age tags member_level
 *             cnt last_at first_at total_fee days_gap overdue
 * 说明：days_gap 是末次就诊距今；overdue 是超过个人复诊周期的天数（仅 due 层有意义）。 */
function fu_layers(): array {
    return [
        'lost' => [
            'label' => '已流失',
            'color' => '#c62828',
            'desc'  => '≥180 天未就诊，按行业经验视为流失，唤醒成本最高、优先级最高',
            'sql'   => "SELECT p.id pid, p.name, p.archive_no, p.phone, p.gender, p.age, p.tags, p.member_level,
                        COUNT(v.id) cnt, MAX(v.registered_at) last_at, MIN(v.registered_at) first_at,
                        COALESCE(SUM(v.total_fee),0) total_fee,
                        DATEDIFF(NOW(), MAX(v.registered_at)) days_gap, 0 overdue
                        FROM patients p JOIN visits v ON v.patient_id=p.id
                        WHERE p.is_deleted=0
                        GROUP BY p.id HAVING days_gap>=180
                        ORDER BY days_gap DESC",
        ],
        'risk' => [
            'label' => '流失预警',
            'color' => '#ef6c00',
            'desc'  => '90-179 天未就诊，还在唤醒窗口内，是投入产出比最高的一层',
            'sql'   => "SELECT p.id pid, p.name, p.archive_no, p.phone, p.gender, p.age, p.tags, p.member_level,
                        COUNT(v.id) cnt, MAX(v.registered_at) last_at, MIN(v.registered_at) first_at,
                        COALESCE(SUM(v.total_fee),0) total_fee,
                        DATEDIFF(NOW(), MAX(v.registered_at)) days_gap, 0 overdue
                        FROM patients p JOIN visits v ON v.patient_id=p.id
                        WHERE p.is_deleted=0
                        GROUP BY p.id HAVING days_gap BETWEEN 90 AND 179
                        ORDER BY days_gap DESC",
        ],
        'due' => [
            'label' => '复诊到期',
            'color' => '#1565c0',
            'desc'  => '按该患者历史复诊间隔推算，本该到诊却未到——最容易挽回的一层',
            /* 复诊周期 = (末次-首次)/(就诊次数-1)，即该患者的个人平均复诊间隔。
               只对 ≥2 次就诊、周期 ≥3 天的患者判定，避免同一天多次挂号把周期算成 0。 */
            'sql'   => "SELECT p.id pid, p.name, p.archive_no, p.phone, p.gender, p.age, p.tags, p.member_level,
                        COUNT(v.id) cnt, MAX(v.registered_at) last_at, MIN(v.registered_at) first_at,
                        COALESCE(SUM(v.total_fee),0) total_fee,
                        DATEDIFF(NOW(), MAX(v.registered_at)) days_gap,
                        ROUND(DATEDIFF(MAX(v.registered_at),MIN(v.registered_at))/GREATEST(COUNT(*)-1,1)) avg_gap,
                        GREATEST(ROUND(DATEDIFF(NOW(),MAX(v.registered_at))
                          - DATEDIFF(MAX(v.registered_at),MIN(v.registered_at))/GREATEST(COUNT(*)-1,1)),0) overdue
                        FROM patients p JOIN visits v ON v.patient_id=p.id
                        WHERE p.is_deleted=0
                        GROUP BY p.id
                        HAVING cnt>=2 AND avg_gap>=3 AND days_gap BETWEEN 1 AND 179 AND overdue>0
                        ORDER BY overdue DESC",
        ],
        'chronic' => [
            'label' => '慢病失访',
            'color' => '#8e24aa',
            'desc'  => '慢病类标签患者，或历史诊断命中慢病病种，且 ≥30 天未复诊——漏诊风险最高的一层',
            /* 双通道：标签是人工打的，会漏；诊断是病历里的真实记录，自动命中。
               只靠标签会得到 0 人的空层（线上实测就是 0），所以必须加诊断关键词通道。
               注意：诊断列已密文入库（lib/clinical.php），SQL 不能对它 REGEXP——密文里搜"高血压"
               永远搜不到，人群会静默变空（不报错，只是没人）。所以改筛派生列 dx_chronic：
               写入时按明文诊断算好 0/1，关键词清单在 clinical_chronic_kw() 里单一维护。 */
            'sql'   => "SELECT p.id pid, p.name, p.archive_no, p.phone, p.gender, p.age, p.tags, p.member_level,
                        COUNT(v.id) cnt, MAX(v.registered_at) last_at, MIN(v.registered_at) first_at,
                        COALESCE(SUM(v.total_fee),0) total_fee,
                        DATEDIFF(NOW(), MAX(v.registered_at)) days_gap, 0 overdue
                        FROM patients p JOIN visits v ON v.patient_id=p.id
                        WHERE p.is_deleted=0 AND (
                          EXISTS (SELECT 1 FROM patient_tag_links l JOIN patient_tags t ON t.id=l.tag_id
                                  WHERE l.patient_id=p.id AND t.category='慢病')
                          OR EXISTS (SELECT 1 FROM opd_records r JOIN visits vv ON vv.id=r.visit_id
                                  WHERE vv.patient_id=p.id AND r.dx_chronic=1))
                        GROUP BY p.id HAVING days_gap>=30
                        ORDER BY days_gap DESC",
        ],
        'no_return' => [
            'label' => '首诊未复购',
            'color' => '#00897b',
            'desc'  => '只来过一次且已 30-179 天，从未复诊——首诊满意度或疗效存疑，值得问一句',
            'sql'   => "SELECT p.id pid, p.name, p.archive_no, p.phone, p.gender, p.age, p.tags, p.member_level,
                        COUNT(v.id) cnt, MAX(v.registered_at) last_at, MIN(v.registered_at) first_at,
                        COALESCE(SUM(v.total_fee),0) total_fee,
                        DATEDIFF(NOW(), MAX(v.registered_at)) days_gap, 0 overdue
                        FROM patients p JOIN visits v ON v.patient_id=p.id
                        WHERE p.is_deleted=0
                        GROUP BY p.id HAVING cnt=1 AND days_gap BETWEEN 30 AND 179
                        ORDER BY days_gap DESC",
        ],
        'vip_lost' => [
            'label' => '高价值流失',
            'color' => '#6d4c41',
            'desc'  => '累计消费达全院患者均值 2 倍以上且 ≥90 天未就诊，丢一个顶十个',
            'sql'   => "SELECT p.id pid, p.name, p.archive_no, p.phone, p.gender, p.age, p.tags, p.member_level,
                        COUNT(v.id) cnt, MAX(v.registered_at) last_at, MIN(v.registered_at) first_at,
                        COALESCE(SUM(v.total_fee),0) total_fee,
                        DATEDIFF(NOW(), MAX(v.registered_at)) days_gap, 0 overdue
                        FROM patients p JOIN visits v ON v.patient_id=p.id
                        WHERE p.is_deleted=0
                        GROUP BY p.id
                        HAVING days_gap>=90 AND total_fee >= 2 * (
                          SELECT AVG(tf) FROM (SELECT SUM(total_fee) tf FROM visits GROUP BY patient_id) x)
                        ORDER BY total_fee DESC",
        ],
    ];
}

/* 单层统计：人数 + 前若干名示例（页面用于展示「这层是谁」） */
function fu_layer_count(PDO $pdo, string $kind, int $sample = 8): array {
    $L = fu_layers();
    if (!isset($L[$kind])) return ['kind' => $kind, 'count' => 0, 'sample' => []];
    $sql = $L[$kind]['sql'];
    /* 包一层取总数：避免二次改写 HAVING 子句 */
    $n = (int)$pdo->query("SELECT COUNT(*) FROM ($sql) t")->fetchColumn();
    $st = $pdo->query("SELECT pid, name, archive_no, phone, days_gap, overdue, total_fee FROM ($sql) t LIMIT " . max(1, $sample));
    $sampleRows = $st->fetchAll();
    foreach ($sampleRows as &$r) {
        $r['days_gap'] = (int)$r['days_gap']; $r['overdue'] = (int)$r['overdue'];
        $r['total_fee'] = round((float)$r['total_fee'], 2);
        $r['pid'] = (int)$r['pid'];
    }
    unset($r);
    return ['kind' => $kind, 'label' => $L[$kind]['label'], 'color' => $L[$kind]['color'],
        'desc' => $L[$kind]['desc'], 'count' => $n, 'sample' => $sampleRows];
}

/* 全部分层统计（一次给六层，页面用） */
function fu_all_layers(PDO $pdo, int $sample = 6): array {
    $out = [];
    foreach (fu_layers() as $k => $_) $out[] = fu_layer_count($pdo, $k, $sample);
    return $out;
}

/* 分层名单（分页） */
function fu_layer_rows(PDO $pdo, string $kind, int $limit = 200, int $offset = 0): array {
    $L = fu_layers();
    if (!isset($L[$kind])) return [];
    $sql = $L[$kind]['sql'] . ' LIMIT ' . max(1, min(1000, $limit)) . ' OFFSET ' . max(0, $offset);
    $rows = $pdo->query($sql)->fetchAll();
    foreach ($rows as &$r) {
        $r['pid'] = (int)$r['pid']; $r['days_gap'] = (int)$r['days_gap'];
        $r['overdue'] = (int)$r['overdue']; $r['total_fee'] = round((float)$r['total_fee'], 2);
        $r['cnt'] = (int)$r['cnt'];
    }
    unset($r);
    return $rows;
}

/* 生成任务的理由文案：写明依据，随访员打电话时知道该说什么
 * 注意：中文标点紧跟变量时必须用 {$var} 花括号——中文逗号/括号的 UTF-8 字节 ≥0x80，
 * PHP 会把它们算进变量名，写成 "$last，距今" 会被解析成变量 $last，距今 而报未定义。 */
function fu_reason(string $kind, array $r): string {
    $gap = (int)($r['days_gap'] ?? 0);
    $last = substr((string)($r['last_at'] ?? ''), 0, 10);
    switch ($kind) {
        case 'lost':       return "已流失：末次就诊 {$last}，距今 {$gap} 天";
        case 'risk':       return "流失预警：末次就诊 {$last}，距今 {$gap} 天，仍在唤醒窗口";
        case 'due':        return "复诊到期：按个人复诊周期推算应于 {$last} 后 {$r['avg_gap']} 天复诊，已逾期 {$r['overdue']} 天";
        case 'chronic':    return "慢病失访：慢病标签或历史慢病诊断命中，末次就诊 {$last}，距今 {$gap} 天";
        case 'no_return':  return "首诊未复购：仅 1 次就诊（{$last}），距今 {$gap} 天从未复诊";
        case 'vip_lost':   return "高价值流失：累计消费 ¥" . number_format((float)($r['total_fee'] ?? 0), 2) . "，距今 {$gap} 天未就诊";
    }
    return "末次就诊 {$last}，距今 {$gap} 天";
}

/* 应随访日期：due 层用推算的应复诊日，其余用今天（立即跟进） */
function fu_due_date(string $kind, array $r): string {
    if ($kind === 'due' && !empty($r['last_at']) && isset($r['avg_gap'])) {
        $ts = strtotime((string)$r['last_at']) + ((int)$r['avg_gap']) * 86400;
        $d = date('Y-m-d', $ts);
        return $d > date('Y-m-d') ? date('Y-m-d') : $d;
    }
    return date('Y-m-d');
}

/* 生成随访任务（幂等）
 * 返回 ['batch'=>批次号, 'created'=>新增数, 'skipped'=>已存在跳过数, 'layers'=>各层明细]
 * 去重靠 followup_tasks.open_key 唯一索引：同一患者同一分层若已有未关闭任务，
 * ON DUPLICATE KEY 只更新 updated_at，不新增——重复点「生成」不会堆出重复任务。 */
function fu_scan(PDO $pdo, array $kinds, int $uid, string $username, int $cap = 500): array {
    $L = fu_layers();
    $kinds = array_values(array_filter($kinds, fn($k) => isset($L[$k])));
    if (!$kinds) $kinds = array_keys($L);
    $batch = 'FU' . date('YmdHis') . sprintf('%03d', random_int(0, 999));

    $created = 0; $skipped = 0; $detail = [];
    $ins = $pdo->prepare('INSERT INTO followup_tasks (patient_id, kind, reason, due_date, status, assignee_uid, batch, open_key, updated_at)
        VALUES (?,?,?,?,\'pending\',?,?,?,NOW())
        ON DUPLICATE KEY UPDATE updated_at=NOW()');
    foreach ($kinds as $k) {
        $rows = fu_layer_rows($pdo, $k, $cap, 0);
        $c = 0; $s = 0;
        foreach ($rows as $r) {
            $openKey = $r['pid'] . '-' . $k;
            $ins->execute([(int)$r['pid'], $k, crypt_enc(fu_reason($k, $r)), fu_due_date($k, $r),
                $uid, $batch, $openKey]);
            /* rowCount: 1=新插入, 2=触发更新（已存在） */
            if ($ins->rowCount() === 1) $c++; else $s++;
        }
        $created += $c; $skipped += $s;
        $detail[$k] = ['created' => $c, 'skipped' => $s, 'scanned' => count($rows)];
    }
    $pdo->prepare('INSERT INTO followup_scans (batch, uid, username, created_cnt, skipped_cnt, layer_json)
        VALUES (?,?,?,?,?,?)')
        ->execute([$batch, $uid, mb_substr($username, 0, 50), $created, $skipped,
            json_encode($detail, JSON_UNESCAPED_UNICODE)]);
    return ['batch' => $batch, 'created' => $created, 'skipped' => $skipped, 'layers' => $detail];
}

/* 到诊自动闭环：患者来就诊时，把他所有未关闭的随访任务标为「已到诊」并写一条自动记录。
 * 只在确实存在未关闭任务时才动，避免每次接诊都写日志。 */
function fu_close_on_arrive(PDO $pdo, int $pid, int $uid = 0): int {
    if ($pid <= 0) return 0;
    $st = $pdo->prepare("SELECT id FROM followup_tasks WHERE patient_id=? AND open_key IS NOT NULL");
    $st->execute([$pid]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) return 0;
    $up = $pdo->prepare("UPDATE followup_tasks SET status='arrived', closed_at=NOW(), updated_at=NOW(), open_key=NULL WHERE id=?");
    $lg = $pdo->prepare("INSERT INTO followup_logs (task_id, patient_id, method, result, note, auto, uid, username)
        VALUES (?,?,?,?,?,1,?,?)");
    foreach ($ids as $id) {
        $up->execute([(int)$id]);
        $lg->execute([(int)$id, $pid, '到店', '已到诊', crypt_enc('患者到诊，系统自动闭环'), $uid, '系统']);
    }
    return count($ids);
}

/* 随访 KPI：待随访/逾期/本周触达/转化 */
function fu_stats(PDO $pdo): array {
    $open = (int)$pdo->query("SELECT COUNT(*) FROM followup_tasks WHERE open_key IS NOT NULL")->fetchColumn();
    $overdue = (int)$pdo->query("SELECT COUNT(*) FROM followup_tasks WHERE open_key IS NOT NULL AND due_date<CURDATE()")->fetchColumn();
    $week = (int)$pdo->query("SELECT COUNT(*) FROM followup_logs WHERE created_at>=DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
    $arrived = (int)$pdo->query("SELECT COUNT(*) FROM followup_tasks WHERE status='arrived'")->fetchColumn();
    $total = (int)$pdo->query("SELECT COUNT(*) FROM followup_tasks")->fetchColumn();
    $contacted = (int)$pdo->query("SELECT COUNT(DISTINCT task_id) FROM followup_logs WHERE result IN ('已联系','已预约','已到诊')")->fetchColumn();
    return ['open' => $open, 'overdue' => $overdue, 'week_logs' => $week,
        'arrived' => $arrived, 'total_tasks' => $total,
        'arrive_rate' => $total > 0 ? round($arrived / $total * 100, 1) : 0.0,
        'contact_rate' => $total > 0 ? round($contacted / $total * 100, 1) : 0.0];
}
