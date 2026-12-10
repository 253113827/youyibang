<?php
/* 药品追溯码采集（共享库）
 * 背景：医保/药监检查时要能拿出「这批药从哪来、发到谁手上」的码级记录；
 * 采集环节一旦漏采或重复采，上报就对不上账，检查时直接算违规。
 * 所以这里的口径是硬的：一码只能采一次、批次数量是上限、码与药品必须匹配、上报要留痕。
 * 本库不调 api.php 的 fail()/ok()：业务错误抛 InvalidArgumentException，由调用方转 400 或页面提示。 */

/* 追溯码归一化：去空白/连字符、统一大写。
 * 药品追溯码（码上放心）为 20 位；拆零码/箱码长度不一，这里只做字符集与长度下限校验，
 * 不做定长硬判——否则遇到 16 位的老码会整批采不进去。 */
function trace_norm(string $code): string {
    $c = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', trim($code)));
    if ($c === '') throw new InvalidArgumentException('追溯码为空');
    if (strlen($c) < 8 || strlen($c) > 64) throw new InvalidArgumentException('追溯码长度应在 8~64 位之间（当前 ' . strlen($c) . ' 位）');
    return $c;
}

/* 件装大码解析：外箱码由若干小包装码拼接时，按 20 位一段切开，一次入库所有小盒码。
 * 长度不是 20 的整数倍就当成单个码——宁可少切，也不要切错把码切碎。 */
function trace_split_big(string $code): array {
    $c = trace_norm($code);
    if (strlen($c) > 20 && strlen($c) % 20 === 0) {
        return str_split($c, 20);
    }
    return [$c];
}

/* 药品-批次匹配校验：码上的批次必须属于该药品的入库批次。
 * 扫错药（把 A 药的码扫进 B 药的批次）是检查里最常见的问题，必须当场拦。 */
function trace_check_batch(PDO $pdo, int $drugId, string $batchNo): void {
    if ($drugId <= 0) throw new InvalidArgumentException('缺药品');
    if ($batchNo === '') return; /* 没填批次就不做匹配校验（收费/发药环节可能只有药品） */
    $st = $pdo->prepare('SELECT id FROM stock_batches WHERE drug_id=? AND batch_no=? LIMIT 1');
    $st->execute([$drugId, $batchNo]);
    if (!$st->fetch()) throw new InvalidArgumentException('批次不属于该药品：' . $batchNo . '（药品 #' . $drugId . '）');
}

/* 采集一枚码。校验顺序按「先查重、再查上限、最后查匹配」：
 * 重复采集是最常见的误操作（同一盒扫两遍），先拦它给操作员最直接的提示。 */
function trace_collect(PDO $pdo, string $code, int $drugId, string $batchNo, string $source,
                       string $refType, int $refId, int $patientId, int $uid, string $uname): array {
    $code = trace_norm($code);
    $source = in_array($source, ['stock_in', 'dispense', 'charge', 'manual'], true) ? $source : 'manual';

    $st = $pdo->prepare('SELECT id, drug_name, batch_no FROM trace_codes WHERE code=? LIMIT 1');
    $st->execute([$code]);
    if ($dup = $st->fetch()) {
        throw new InvalidArgumentException('重复采集：该码已采过（药品 ' . ($dup['drug_name'] ?: '—')
            . '，批次 ' . ($dup['batch_no'] ?: '—') . '）');
    }

    $st = $pdo->prepare('SELECT id, name, spec FROM drug_dict WHERE id=? LIMIT 1');
    $st->execute([$drugId]);
    $d = $st->fetch();
    if (!$d) throw new InvalidArgumentException('药品不存在');

    trace_check_batch($pdo, $drugId, $batchNo);

    /* 上限拦截：该批次入库数量就是应采上限。采超了说明码扫错或批次填错，宁可拒也不要让账虚增 */
    if ($batchNo !== '') {
        $st = $pdo->prepare('SELECT qty FROM stock_batches WHERE drug_id=? AND batch_no=? LIMIT 1');
        $st->execute([$drugId, $batchNo]);
        $qty = (float)$st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM trace_codes WHERE drug_id=? AND batch_no=?');
        $st->execute([$drugId, $batchNo]);
        $got = (int)$st->fetchColumn();
        if ($qty > 0 && $got >= (int)ceil($qty)) {
            throw new InvalidArgumentException('超出批次数量：批次 ' . $batchNo . ' 入库 ' . (int)$qty
                . ' 件，已采 ' . $got . ' 枚，不能再采');
        }
    }

    $pdo->prepare('INSERT INTO trace_codes (code, drug_id, drug_name, spec, batch_no, source, ref_type, ref_id,
        patient_id, status, uid, uname) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$code, $drugId, (string)$d['name'], (string)($d['spec'] ?? ''), mb_substr($batchNo, 0, 40),
            $source, mb_substr($refType, 0, 20), $refId, $patientId, 'collected', $uid, mb_substr($uname, 0, 50)]);
    return trace_get($pdo, (int)$pdo->lastInsertId());
}

/* 连扫：一次提交多枚码（扫码枪连扫 / 大码解析后批量）。单枚失败不中断整批，
 * 返回每枚的结果，让操作员知道哪几枚没进（免点击连扫的前提是失败可回看）。 */
function trace_collect_bulk(PDO $pdo, array $codes, int $drugId, string $batchNo, string $source,
                            string $refType, int $refId, int $patientId, int $uid, string $uname): array {
    $ok = [];
    $fail = [];
    foreach ($codes as $raw) {
        $raw = trim((string)$raw);
        if ($raw === '') continue;
        /* 大码自动解析：扫到外箱码时把整箱小盒码一起采进去 */
        foreach (trace_split_big($raw) as $one) {
            try {
                $ok[] = trace_collect($pdo, $one, $drugId, $batchNo, $source, $refType, $refId, $patientId, $uid, $uname);
            } catch (InvalidArgumentException $e) {
                $fail[] = ['code' => $one, 'error' => $e->getMessage()];
            }
        }
    }
    return ['ok' => $ok, 'fail' => $fail];
}

function trace_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM trace_codes WHERE id=? LIMIT 1');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) throw new InvalidArgumentException('追溯码记录不存在');
    return $r;
}

/* 上报：把已采集的码标记上报成功/失败，并写一条上报留痕（批次、条数、失败数、操作人）。
 * 真实对接「码上放心」需要密钥与网络，这里做成台账式上报：
 * 适配点集中在 trace_push_upstream()，接入时只替换这一个函数，业务与页面不用动。 */
function trace_push_upstream(array $codes): array {
    /* 占位适配点：接入码上放心时在这里发请求，返回 ['ok'=>[...], 'fail'=>[['code'=>..,'msg'=>..]]]。
     * 当前实现按「码格式合法即视为上报成功」处理，保证流程可跑、账可对。 */
    return ['ok' => array_column($codes, 'code'), 'fail' => []];
}

function trace_report(PDO $pdo, array $ids, int $uid, string $uname, string $note = ''): array {
    $ids = array_values(array_filter(array_map('intval', $ids), fn($x) => $x > 0));
    if (!$ids) throw new InvalidArgumentException('没有要上报的码');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT * FROM trace_codes WHERE id IN ($in) AND status='collected'");
    $st->execute($ids);
    $rows = $st->fetchAll();
    if (!$rows) throw new InvalidArgumentException('选中的码都已上报过');

    $res = trace_push_upstream($rows);
    $okSet = array_flip(array_map('strtoupper', $res['ok'] ?? []));
    $failMsg = [];
    foreach (($res['fail'] ?? []) as $f) $failMsg[strtoupper((string)$f['code'])] = (string)($f['msg'] ?? '上报失败');

    $okCnt = 0; $failCnt = 0;
    foreach ($rows as $r) {
        $c = strtoupper((string)$r['code']);
        if (isset($failMsg[$c])) {
            $pdo->prepare("UPDATE trace_codes SET status='failed', reported_at=NOW(), report_msg=? WHERE id=?")
                ->execute([mb_substr($failMsg[$c], 0, 255), (int)$r['id']]);
            $failCnt++;
        } else {
            $pdo->prepare("UPDATE trace_codes SET status='reported', reported_at=NOW(), report_msg='' WHERE id=?")
                ->execute([(int)$r['id']]);
            $okCnt++;
        }
    }
    $pdo->prepare('INSERT INTO trace_reports (cnt, ok_cnt, fail_cnt, uid, uname, note) VALUES (?,?,?,?,?,?)')
        ->execute([count($rows), $okCnt, $failCnt, $uid, mb_substr($uname, 0, 50), mb_substr($note, 0, 255)]);
    return ['cnt' => count($rows), 'ok' => $okCnt, 'fail' => $failCnt, 'report_id' => (int)$pdo->lastInsertId()];
}

/* 拆零码记忆：记住上一次采集用的药品/批次，下次扫拆零码时不必重选。
 * 落在 appt_settings 里（k = trace_last_drug / trace_last_batch），一台机器一份，够用。 */
function trace_remember(PDO $pdo, int $drugId, string $batchNo): void {
    foreach (['trace_last_drug' => (string)$drugId, 'trace_last_batch' => $batchNo] as $k => $v) {
        $pdo->prepare('INSERT INTO appt_settings (k, v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')
            ->execute([$k, $v]);
    }
}
function trace_recall(PDO $pdo): array {
    $st = $pdo->query("SELECT k, v FROM appt_settings WHERE k IN ('trace_last_drug','trace_last_batch')");
    $out = ['drug_id' => 0, 'batch_no' => ''];
    foreach ($st->fetchAll() as $r) {
        if ($r['k'] === 'trace_last_drug') $out['drug_id'] = (int)$r['v'];
        if ($r['k'] === 'trace_last_batch') $out['batch_no'] = (string)$r['v'];
    }
    return $out;
}

/* 统计：应采 = 期间入库批次的件数（一件一码），实采 = 期间采集的码数，上报率 = 已上报/已采集。
 * 口径写在这里，页面与报表都引用同一份，避免「页面上 90%、报表上 85%」。 */
function trace_stats(PDO $pdo, string $from, string $to): array {
    /* 应采只算「盒装可赋码」品种（西药/中成药）：饮片按克散装称重，没有一盒一码的概念，
     * 把饮片算进应采会让采集率永远趋近 0，反而看不出真问题。 */
    $st = $pdo->prepare("SELECT IFNULL(SUM(b.qty),0) FROM stock_batches b JOIN drug_dict d ON d.id=b.drug_id
        WHERE d.type='western' AND DATE(b.in_at) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $should = (int)$st->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) AS got,
        IFNULL(SUM(status="reported"),0) AS reported, IFNULL(SUM(status="failed"),0) AS failed
        FROM trace_codes WHERE DATE(created_at) BETWEEN ? AND ?');
    $st->execute([$from, $to]);
    $r = $st->fetch() ?: [];
    $got = (int)($r['got'] ?? 0);
    $rep = (int)($r['reported'] ?? 0);
    return [
        'should' => $should, 'got' => $got, 'reported' => $rep, 'failed' => (int)($r['failed'] ?? 0),
        'pending' => max(0, $got - $rep - (int)($r['failed'] ?? 0)),
        'collect_rate' => $should > 0 ? round($got / $should * 100, 1) : null,
        'report_rate' => $got > 0 ? round($rep / $got * 100, 1) : null,
    ];
}

function trace_list(PDO $pdo, string $from, string $to, string $status, string $kw, int $limit = 200): array {
    $w = 'DATE(t.created_at) BETWEEN ? AND ?';
    $args = [$from, $to];
    if (in_array($status, ['collected', 'reported', 'failed'], true)) { $w .= ' AND t.status=?'; $args[] = $status; }
    if ($kw !== '') { $w .= ' AND (t.code LIKE ? OR t.drug_name LIKE ? OR t.batch_no LIKE ?)'; $k = '%' . $kw . '%'; array_push($args, $k, $k, $k); }
    $limit = max(1, min(500, $limit));
    $st = $pdo->prepare("SELECT t.*, p.name AS patient_name FROM trace_codes t
        LEFT JOIN patients p ON p.id=t.patient_id WHERE $w ORDER BY t.id DESC LIMIT $limit");
    $st->execute($args);
    return $st->fetchAll();
}

function trace_status_map(): array {
    return ['collected' => '已采集待上报', 'reported' => '已上报', 'failed' => '上报失败'];
}
