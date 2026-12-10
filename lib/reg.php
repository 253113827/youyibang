<?php
/* 卫健监管对接（共享库）
 * 诊所化监管平台按月要的是「门诊人次/初复诊/处方张数/收入构成/医保结算」这几组数，
 * 不是把整库丢过去。所以这里只做三件事：按监管口径算指标、建批次上报并留痕、事后对账。
 * 口径写死在代码里而不是配置表：监管口径是国家定的，诊所改不了，做成可配置只会出现
 * 「这家报的口径和那家不一样」。唯一可调的是机构代码（REG_ORG_CODE）与适配点函数。
 * 上报适配点：真实对接各省/全国平台时替换 reg_push_upstream() 即可（签名与返回结构不变）。
 * 业务错误抛 InvalidArgumentException，由调用方转 400 或页面提示。 */

/* 指标字典：页面表头、上报报文、对账差异三处共用一份，避免一处叫「人次」一处叫「诊疗量」 */
function reg_metric_map(): array {
    return [
        'visits' => '门诊人次', 'first' => '初诊人次', 'revisit' => '复诊人次',
        'rx' => '处方张数', 'rx_western' => '西药处方', 'rx_chinese' => '中药处方',
        'rx_infusion' => '输液处方', 'rx_external' => '外治处方',
        'income' => '医疗收入', 'income_reg' => '挂号收入', 'income_herb' => '中药收入',
        'income_drug' => '西成药收入', 'income_treat' => '治疗收入',
        'ins_cnt' => '医保结算人次', 'ins_pay' => '医保支付金额',
    ];
}

function reg_status_map(): array {
    return ['pending' => '待上报', 'reported' => '已上报', 'failed' => '上报失败'];
}

function reg_org_code(): string {
    return defined('REG_ORG_CODE') ? (string)REG_ORG_CODE : 'YYB-CLINIC-001';
}

function reg_valid_date(string $d): bool {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
}

/* 逐日指标：一次算完区间内每一天（缺日补 0）。
 * 监管平台要的是连续日序列，跳日会被当成漏报，所以补 0 是必须的，不是偷懒。 */
function reg_metrics(PDO $pdo, string $from, string $to): array {
    if (!reg_valid_date($from) || !reg_valid_date($to)) throw new InvalidArgumentException('日期格式应为 YYYY-MM-DD');
    if (strtotime($from) > strtotime($to)) throw new InvalidArgumentException('开始日期不能晚于结束日期');
    $days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
    if ($days > 366) throw new InvalidArgumentException('区间过长（最多 366 天）');

    $keys = array_keys(reg_metric_map());
    $blank = array_fill_keys($keys, 0);
    $byDate = [];
    for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) $byDate[date('Y-m-d', $t)] = $blank;

    /* 门诊人次与收入构成：visits 的费用列就是收费口径（药费/治疗费/挂号费分开存） */
    $st = $pdo->prepare("SELECT DATE(v.registered_at) d, COUNT(*) visits,
        IFNULL(SUM(v.visit_type='初诊'),0) first, IFNULL(SUM(v.visit_type='复诊'),0) revisit,
        IFNULL(SUM(v.total_fee),0) income, IFNULL(SUM(v.reg_fee),0) income_reg,
        IFNULL(SUM(v.herb_fee),0) income_herb, IFNULL(SUM(v.drug_fee),0) income_drug,
        IFNULL(SUM(v.treat_fee),0) income_treat
        FROM visits v WHERE DATE(v.registered_at) BETWEEN ? AND ? GROUP BY d");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll() as $r) {
        $d = (string)$r['d'];
        if (!isset($byDate[$d])) continue;
        foreach (['visits', 'first', 'revisit', 'income', 'income_reg', 'income_herb', 'income_drug', 'income_treat'] as $k) {
            $byDate[$d][$k] = ($k === 'visits' || $k === 'first' || $k === 'revisit') ? (int)$r[$k] : round((float)$r[$k], 2);
        }
    }

    /* 处方张数：按就诊日期归属，不按处方创建时间——否则补录的处方会算到补录那天去 */
    $st = $pdo->prepare("SELECT DATE(v.registered_at) d, COUNT(*) rx,
        IFNULL(SUM(p.type='western'),0) rx_western, IFNULL(SUM(p.type='chinese'),0) rx_chinese,
        IFNULL(SUM(p.type='infusion'),0) rx_infusion, IFNULL(SUM(p.type='external'),0) rx_external
        FROM prescriptions p JOIN visits v ON v.id=p.visit_id
        WHERE DATE(v.registered_at) BETWEEN ? AND ? GROUP BY d");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll() as $r) {
        $d = (string)$r['d'];
        if (!isset($byDate[$d])) continue;
        foreach (['rx', 'rx_western', 'rx_chinese', 'rx_infusion', 'rx_external'] as $k) $byDate[$d][$k] = (int)$r[$k];
    }

    /* 医保结算：监管与医保是两条线，但月报要把医保人次/金额一起报，便于比对基金支出 */
    $st = $pdo->prepare("SELECT DATE(created_at) d, COUNT(*) cnt, IFNULL(SUM(insurance_pay),0) pay
        FROM insurance_settlements WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY d");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll() as $r) {
        $d = (string)$r['d'];
        if (!isset($byDate[$d])) continue;
        $byDate[$d]['ins_cnt'] = (int)$r['cnt'];
        $byDate[$d]['ins_pay'] = round((float)$r['pay'], 2);
    }

    $rows = [];
    $total = $blank;
    foreach ($byDate as $d => $m) {
        $rows[] = ['date' => $d] + $m;
        foreach ($keys as $k) $total[$k] += $m[$k];
    }
    foreach ($keys as $k) {
        $total[$k] = in_array($k, ['visits', 'first', 'revisit', 'rx', 'rx_western', 'rx_chinese', 'rx_infusion', 'rx_external', 'ins_cnt'], true)
            ? (int)$total[$k] : round((float)$total[$k], 2);
    }
    return ['from' => $from, 'to' => $to, 'days' => $days, 'rows' => $rows, 'total' => $total];
}

/* 上报适配点：真实对接时替换这一个函数（签名与返回结构不变）。
 * 当前按监管月报的两条硬规则判定可报：
 *   ① 批次不得跨自然月 —— 月报按自然月汇总，跨月批次平台会整批拒收；
 *   ② 指标不得为负 —— 负数说明账里出现了红冲没冲干净，报上去会被打回。
 * 返回 ok=false 时 reg_report() 会把原因留痕并置 failed，可修正后重报。 */
function reg_push_upstream(array $batch): array {
    $from = (string)($batch['from'] ?? '');
    $to = (string)($batch['to'] ?? '');
    if (substr($from, 0, 7) !== substr($to, 0, 7)) {
        return ['ok' => false, 'msg' => '跨自然月批次：' . $from . '~' . $to . '，月报须按自然月分别上报'];
    }
    /* 负指标必须逐日查，不能只看合计：某天红冲没冲干净、当天收入为负，合计照样是正的，
     * 只查合计就会把带病数据报上去，事后再被平台打回，等于白报一次。 */
    $checkNeg = function (array $row, string $scope): ?array {
        foreach (reg_metric_map() as $k => $label) {
            $v = (float)($row[$k] ?? 0);
            if ($v < 0) return ['ok' => false, 'msg' => '指标为负（' . $scope . '）：' . $label . '=' . $v . '，先修正红冲再报'];
        }
        return null;
    };
    foreach ((array)($batch['rows'] ?? []) as $row) {
        $bad = $checkNeg((array)$row, (string)($row['date'] ?? ''));
        if ($bad) return $bad;
    }
    $bad = $checkNeg((array)($batch['total'] ?? []), '合计');
    if ($bad) return $bad;
    $receipt = 'JG' . str_replace('-', '', substr($from, 0, 7)) . '-' . reg_org_code() . '-' . substr(hash('sha256', $from . $to . json_encode($batch['total'])), 0, 6);
    return ['ok' => true, 'msg' => '', 'receipt_no' => strtoupper($receipt)];
}

/* 上报：同区间只允许一条批次（uk_range）。已上报成功的不许重报（否则平台收到两份月报）；
 * 失败的批次复用原记录重报，指标按本次重算结果刷新——修正后的数才是要报的数。 */
function reg_report(PDO $pdo, string $from, string $to, int $uid, string $uname, string $note = ''): array {
    $m = reg_metrics($pdo, $from, $to);
    $st = $pdo->prepare('SELECT * FROM reg_reports WHERE from_date=? AND to_date=? LIMIT 1');
    $st->execute([$from, $to]);
    $exist = $st->fetch() ?: [];
    if ($exist && $exist['status'] === 'reported') {
        throw new InvalidArgumentException('该区间已上报成功（回执 ' . $exist['receipt_no'] . '），如数据有变请新建批次或按新口径重报');
    }

    $batch = ['from' => $from, 'to' => $to, 'rows' => $m['rows'], 'total' => $m['total']];
    $res = reg_push_upstream($batch);

    $pdo->beginTransaction();
    try {
        $metricsJson = json_encode($m['rows'], JSON_UNESCAPED_UNICODE);
        $totalJson = json_encode($m['total'], JSON_UNESCAPED_UNICODE);
        if ($exist) {
            $rid = (int)$exist['id'];
            $pdo->prepare('UPDATE reg_reports SET days=?, metrics_json=?, total_json=?, report_msg=?, uid=?, uname=? WHERE id=?')
                ->execute([$m['days'], $metricsJson, $totalJson, mb_substr((string)($res['msg'] ?? ''), 0, 255),
                    $uid, mb_substr($uname, 0, 50), $rid]);
        } else {
            $batchNo = 'REG' . str_replace('-', '', $from) . str_replace('-', '', $to) . '-' . date('His');
            $pdo->prepare('INSERT INTO reg_reports (batch_no, from_date, to_date, days, metrics_json, total_json, status, report_msg, uid, uname)
                VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$batchNo, $from, $to, $m['days'], $metricsJson, $totalJson, 'pending',
                    mb_substr((string)($res['msg'] ?? ''), 0, 255), $uid, mb_substr($uname, 0, 50)]);
            $rid = (int)$pdo->lastInsertId();
        }
        if (empty($res['ok'])) {
            $pdo->prepare("UPDATE reg_reports SET status='failed', receipt_no='' WHERE id=?")->execute([$rid]);
            $pdo->prepare('INSERT INTO reg_report_logs (report_id, ok, msg, uid, uname) VALUES (?,?,?,?,?)')
                ->execute([$rid, 0, mb_substr((string)($res['msg'] ?? '上报失败'), 0, 255), $uid, mb_substr($uname, 0, 50)]);
            $pdo->commit();
            throw new InvalidArgumentException('上报失败：' . ($res['msg'] ?? '未知原因'));
        }
        $pdo->prepare("UPDATE reg_reports SET status='reported', receipt_no=?, reported_at=NOW(), report_msg=? WHERE id=?")
            ->execute([(string)($res['receipt_no'] ?? ''), mb_substr(trim($note), 0, 255), $rid]);
        $pdo->prepare('INSERT INTO reg_report_logs (report_id, ok, msg, uid, uname) VALUES (?,?,?,?,?)')
            ->execute([$rid, 1, '上报成功 ' . ($res['receipt_no'] ?? ''), $uid, mb_substr($uname, 0, 50)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return reg_get($pdo, $rid);
}

function reg_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM reg_reports WHERE id=? LIMIT 1');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) throw new InvalidArgumentException('上报批次不存在');
    $r['metrics'] = json_decode((string)$r['metrics_json'], true) ?: [];
    $r['total'] = json_decode((string)$r['total_json'], true) ?: [];
    $st = $pdo->prepare('SELECT * FROM reg_report_logs WHERE report_id=? ORDER BY id');
    $st->execute([$id]);
    $r['logs'] = $st->fetchAll();
    return $r;
}

function reg_list(PDO $pdo, int $limit = 60): array {
    $limit = max(1, min(300, $limit));
    $st = $pdo->query("SELECT id, batch_no, from_date, to_date, days, status, receipt_no, report_msg, reported_at,
        uid, uname, created_at FROM reg_reports ORDER BY id DESC LIMIT $limit");
    return $st->fetchAll();
}

/* 对账：把上报时的指标快照与现在的重算结果逐项比。
 * 差异只有两种来路：上报后库里补录/作废了数据，或者上报前算错了。两种都必须能指到具体哪一天哪一项，
 * 否则监管追问「为什么月报和现场不符」时只能干瞪眼。 */
function reg_reconcile(PDO $pdo, int $reportId): array {
    $rep = reg_get($pdo, $reportId);
    $now = reg_metrics($pdo, (string)$rep['from_date'], (string)$rep['to_date']);
    $old = [];
    foreach ((array)$rep['metrics'] as $row) $old[(string)$row['date']] = $row;
    $nowMap = [];
    foreach ($now['rows'] as $row) $nowMap[(string)$row['date']] = $row;

    $diffs = [];
    foreach ($nowMap as $d => $row) {
        $o = $old[$d] ?? null;
        if ($o === null) { $diffs[] = ['date' => $d, 'metric' => '整日', 'reported' => null, 'now' => '有数据', 'msg' => '上报时该日无记录']; continue; }
        foreach (reg_metric_map() as $k => $label) {
            $a = (float)($o[$k] ?? 0); $b = (float)($row[$k] ?? 0);
            if (abs($a - $b) > 0.005) $diffs[] = ['date' => $d, 'metric' => $label, 'reported' => $a, 'now' => $b,
                'msg' => '上报 ' . $a . ' ≠ 现库 ' . $b];
        }
    }
    foreach ($old as $d => $row) if (!isset($nowMap[$d])) $diffs[] = ['date' => $d, 'metric' => '整日', 'reported' => '有数据', 'now' => null, 'msg' => '现库该日已无记录'];

    $totOld = (array)$rep['total']; $totNow = (array)$now['total'];
    $totDiff = [];
    foreach (reg_metric_map() as $k => $label) {
        $a = (float)($totOld[$k] ?? 0); $b = (float)($totNow[$k] ?? 0);
        if (abs($a - $b) > 0.005) $totDiff[] = ['metric' => $label, 'reported' => $a, 'now' => $b];
    }
    return ['report_id' => $reportId, 'batch_no' => (string)$rep['batch_no'], 'from' => (string)$rep['from_date'],
        'to' => (string)$rep['to_date'], 'status' => (string)$rep['status'], 'diffs' => $diffs,
        'total_diffs' => $totDiff, 'diff_cnt' => count($diffs) + count($totDiff), 'ok' => count($diffs) + count($totDiff) === 0];
}

/* 统计口径按「报告期」而不是「建批次的时间」：月初补报上月的批次，创建时间是本月，
 * 若按创建时间筛，用户把区间选成上月就会看到一个 0，明明报了却显示没报。 */
function reg_stats(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare("SELECT COUNT(*) cnt, IFNULL(SUM(status='reported'),0) reported, IFNULL(SUM(status='failed'),0) failed,
        IFNULL(SUM(status='pending'),0) pending FROM reg_reports WHERE from_date BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $r = $st->fetch() ?: [];
    /* SUM(条件) 在 MySQL 里返回 decimal，PDO 取出来是字符串；页面拼 KPI 时要的是数字 */
    foreach (['cnt', 'reported', 'failed', 'pending'] as $k) $r[$k] = (int)($r[$k] ?? 0);
    /* 失败留痕同样按报告期归属：否则上月批次的失败记录会因为"是本月才重报"而被漏计 */
    $st = $pdo->prepare("SELECT COUNT(*) FROM reg_report_logs l JOIN reg_reports r ON r.id=l.report_id
        WHERE r.from_date BETWEEN ? AND ? AND l.ok=0");
    $st->execute([$from, $to]);
    $r['fail_logs'] = (int)$st->fetchColumn();
    /* 未上报月份：按月报口径看，本月已过完却没有已上报批次，就是漏报 */
    $st = $pdo->prepare("SELECT COUNT(*) FROM reg_reports WHERE status='reported'");
    $st->execute([]);
    $r['reported_all'] = (int)$st->fetchColumn();
    return $r;
}
