<?php
/* 医保合规（共享库）
 * 定点机构最怕两件事：一是「该报的报不了」（品种没对码、超限价），二是「报了被拒付/处罚」
 * （目录外品种、超量、重复收费）。这两件事都不能靠人记，必须在下单前用硬规则拦。
 * 所以本库做三件事：目录对码（贯标）、结算前合规扫描（拒付风险）、结算上报与日对账。
 * 口径全部收在这里：接口、页面、报表都引用同一份，避免「收费台说能报、医保台账说不能报」。
 * 业务错误抛 InvalidArgumentException，由调用方转 400 或页面提示。 */

function ins_kind_map(): array {
    return ['reg' => '挂号', 'herb' => '中药饮片', 'drug' => '西药/中成药', 'infusion' => '输液',
        'treat' => '治疗/理疗', 'exam' => '检查', 'other' => '其他'];
}

/* 对码表：本系统品种（kind + ref_id）→ 医保编码。一个品种只能对一条码（uk_kind_ref），
 * 一条码也只能对一个品种（uk_code），否则结算时会串账。 */
function ins_catalog_save(PDO $pdo, string $kind, int $refId, string $code, string $name,
                          float $priceLimit, float $selfRatio, int $enabled, int $uid, string $uname): array {
    if (!isset(ins_kind_map()[$kind])) throw new InvalidArgumentException('品种类型不识别：' . $kind);
    if ($refId <= 0) throw new InvalidArgumentException('缺品种');
    $code = strtoupper(trim($code));
    if ($code === '') throw new InvalidArgumentException('医保编码不能为空');
    if (!preg_match('/^[0-9A-Z\-]{4,30}$/', $code)) throw new InvalidArgumentException('医保编码格式不对（4~30 位数字/字母）');
    if ($selfRatio < 0 || $selfRatio > 1) throw new InvalidArgumentException('自费比例应在 0~1 之间（如 0.2 表示自费 20%）');
    $priceLimit = round(max(0, $priceLimit), 2);

    /* 一码一品：同一条医保码已被别的品种占用时拒，否则结算时两个品种抢一个码 */
    $st = $pdo->prepare('SELECT id, kind, ref_id FROM insurance_catalog WHERE ins_code=? LIMIT 1');
    $st->execute([$code]);
    if ($dup = $st->fetch()) {
        if ((int)$dup['ref_id'] !== $refId || (string)$dup['kind'] !== $kind) {
            throw new InvalidArgumentException('该医保编码已对到别的品种（' . $dup['kind'] . ' #' . $dup['ref_id'] . '）');
        }
    }
    $pdo->prepare('INSERT INTO insurance_catalog (kind, ref_id, ins_code, ins_name, price_limit, self_pay_ratio, enabled, uid, uname)
        VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE ins_code=VALUES(ins_code), ins_name=VALUES(ins_name), price_limit=VALUES(price_limit),
          self_pay_ratio=VALUES(self_pay_ratio), enabled=VALUES(enabled), uid=VALUES(uid), uname=VALUES(uname)')
        ->execute([$kind, $refId, $code, mb_substr(trim($name), 0, 120), $priceLimit, round($selfRatio, 4), $enabled ? 1 : 0,
            $uid, mb_substr($uname, 0, 50)]);
    $st = $pdo->prepare('SELECT * FROM insurance_catalog WHERE kind=? AND ref_id=? LIMIT 1');
    $st->execute([$kind, $refId]);
    return $st->fetch();
}

function ins_catalog_of(PDO $pdo, string $kind, int $refId): ?array {
    $st = $pdo->prepare('SELECT * FROM insurance_catalog WHERE kind=? AND ref_id=? LIMIT 1');
    $st->execute([$kind, $refId]);
    $r = $st->fetch();
    return $r ?: null;
}

function ins_catalog_list(PDO $pdo, string $kind = '', string $kw = '', int $limit = 300): array {
    $w = '1=1';
    $args = [];
    if ($kind !== '' && isset(ins_kind_map()[$kind])) { $w .= ' AND c.kind=?'; $args[] = $kind; }
    if ($kw !== '') {
        $w .= ' AND (c.ins_code LIKE ? OR c.ins_name LIKE ? OR d.name LIKE ? OR pr.name LIKE ?)';
        $like = '%' . $kw . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $limit = max(1, min(500, $limit));
    /* 品种名来自两张表：药品（drug_dict）与诊疗项目（procedure_dict），按 kind 取其一 */
    $st = $pdo->prepare("SELECT c.*, COALESCE(d.name, pr.name, '') AS item_name,
        COALESCE(d.spec, '') AS item_spec
        FROM insurance_catalog c
        LEFT JOIN drug_dict d ON d.id=c.ref_id AND c.kind IN ('herb','drug','infusion')
        LEFT JOIN procedure_dict pr ON pr.id=c.ref_id AND c.kind IN ('treat','exam','reg','other')
        WHERE $w ORDER BY c.kind, item_name LIMIT $limit");
    $st->execute($args);
    return $st->fetchAll();
}

/* 未对码品种清单：定点机构自查用——没对码的品种医保结算会被拒，得先补齐。
 * 关键：清单里的 kind 必须与对码表里存的口径完全一致（饮片存 herb、西药存 drug、治疗存 treat），
 * 否则饮片按 herb 对好码之后，清单仍把它算成未对码，对码率永远补不满。 */
function ins_unmapped(PDO $pdo, int $limit = 200): array {
    $out = [];
    $st = $pdo->query("SELECT d.id, d.name, d.spec, IF(d.type='chinese','herb','drug') AS map_kind FROM drug_dict d
        LEFT JOIN insurance_catalog c ON c.kind=IF(d.type='chinese','herb','drug') AND c.ref_id=d.id
        WHERE c.id IS NULL ORDER BY d.name LIMIT $limit");
    foreach ($st->fetchAll() as $r) $out[] = ['kind' => (string)$r['map_kind'], 'ref_id' => (int)$r['id'], 'name' => $r['name'], 'spec' => (string)$r['spec']];
    $st = $pdo->query("SELECT p.id, p.name, p.type, IF(p.type='treat','treat','exam') AS map_kind FROM procedure_dict p
        LEFT JOIN insurance_catalog c ON c.kind=IF(p.type='treat','treat','exam') AND c.ref_id=p.id
        WHERE c.id IS NULL ORDER BY p.name LIMIT $limit");
    foreach ($st->fetchAll() as $r) $out[] = ['kind' => (string)$r['map_kind'], 'ref_id' => (int)$r['id'], 'name' => $r['name'], 'spec' => ''];
    return $out;
}

/* 合规扫描：对一张收费单逐项校验，输出风险条目。
 * 分级：block = 不能医保结算（未对码/超限价/目录停用）；warn = 可报但有拒付风险（重复收费、全自费品种）。
 * 规则写死在代码里而不是配置表：医保规则是国家定的，不是每个诊所自己改的；
 * 唯一可调的参数（限价、自费比例）在目录行上。 */
function ins_check_order(PDO $pdo, int $orderId): array {
    $st = $pdo->prepare('SELECT * FROM charge_orders WHERE id=? LIMIT 1');
    $st->execute([$orderId]);
    $o = $st->fetch();
    if (!$o) throw new InvalidArgumentException('收费单不存在');
    if ($o['status'] !== 'paid') throw new InvalidArgumentException('只有已收费的单才能医保结算（当前：' . $o['status'] . '）');

    $st = $pdo->prepare('SELECT * FROM charge_items WHERE order_id=? ORDER BY id');
    $st->execute([$orderId]);
    $items = $st->fetchAll();

    $issues = [];
    $insPay = 0.0;
    $selfPay = 0.0;
    $seen = [];
    foreach ($items as $it) {
        $kind = (string)$it['kind'];
        $refId = (int)($it['ref_id'] ?? 0);
        $amount = round((float)$it['amount'], 2);
        $unit = round((float)$it['unit_price'], 4);
        $qty = (float)$it['qty'];
        /* 挂号费与饮片按目录口径处理；ref_id 为空的（如打包项目）视为未对码 */
        $cat = ($refId > 0) ? ins_catalog_of($pdo, $kind, $refId) : null;
        if (!$cat) {
            $issues[] = ['level' => 'block', 'item' => (string)$it['name'], 'code' => '',
                'msg' => '未对码：该品种没有医保编码，不能医保结算'];
            $selfPay += $amount;
            continue;
        }
        if ((int)$cat['enabled'] !== 1) {
            $issues[] = ['level' => 'block', 'item' => (string)$it['name'], 'code' => (string)$cat['ins_code'],
                'msg' => '目录停用：该品种已停用医保结算'];
            $selfPay += $amount;
            continue;
        }
        $limit = (float)$cat['price_limit'];
        if ($limit > 0 && $unit > $limit + 0.0001) {
            $issues[] = ['level' => 'block', 'item' => (string)$it['name'], 'code' => (string)$cat['ins_code'],
                'msg' => '超限价：目录限价 ' . number_format($limit, 2) . ' 元/单位，本次 ' . number_format($unit, 2) . ' 元/单位'];
        }
        $key = $kind . ':' . $refId;
        if (isset($seen[$key])) {
            $issues[] = ['level' => 'warn', 'item' => (string)$it['name'], 'code' => (string)$cat['ins_code'],
                'msg' => '重复收费：同一品种在本单出现多次（第 ' . $seen[$key] . ' 项与本次），医保可能按一次报'];
        } else {
            $seen[$key] = (int)$it['id'];
        }
        $ratio = (float)$cat['self_pay_ratio'];
        if ($ratio >= 1) {
            $issues[] = ['level' => 'warn', 'item' => (string)$it['name'], 'code' => (string)$cat['ins_code'],
                'msg' => '全自费品种：该品种自费比例 100%，计入自费金额'];
        }
        $self = round($amount * $ratio, 2);
        $selfPay += $self;
        $insPay += round($amount - $self, 2);
    }
    /* 总额校验：明细合计必须等于收费单总额，差一分都不行——结算金额对不上就会被拒付 */
    $sumItems = 0.0;
    foreach ($items as $it) $sumItems += (float)$it['amount'];
    $sumItems = round($sumItems, 2);
    $total = round((float)$o['total'], 2);
    if (abs($sumItems - $total) > 0.005) {
        $issues[] = ['level' => 'block', 'item' => '整单', 'code' => '',
            'msg' => '明细合计 ' . number_format($sumItems, 2) . ' 元与收费单总额 ' . number_format($total, 2) . ' 元不一致'];
    }
    $block = count(array_filter($issues, fn($x) => $x['level'] === 'block'));
    $warn = count($issues) - $block;
    return [
        'order_id' => $orderId, 'total' => $total, 'items' => count($items),
        'insurance_pay' => round($insPay, 2), 'self_pay' => round($selfPay, 2),
        'issues' => $issues, 'block' => $block, 'warn' => $warn,
        'ok' => $block === 0,
    ];
}

/* 建结算：先跑合规扫描，有 block 直接拒（不能带病上报）；金额按扫描结果落库，不取前端传值。
 * 一张收费单只能结算一次（uk_order），重复结算会让医保台账翻倍。 */
function ins_settle(PDO $pdo, int $orderId, int $uid, string $uname, string $note = ''): array {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM insurance_settlements WHERE charge_order_id=? LIMIT 1');
        $st->execute([$orderId]);
        if ($st->fetch()) throw new InvalidArgumentException('该收费单已结算过，不能重复结算');

        $chk = ins_check_order($pdo, $orderId);
        if (!$chk['ok']) {
            $first = '';
            foreach ($chk['issues'] as $i) { if ($i['level'] === 'block') { $first = $i['msg']; break; } }
            throw new InvalidArgumentException('合规校验未通过（' . $chk['block'] . ' 项拦截）：' . $first);
        }
        if ($chk['insurance_pay'] <= 0) throw new InvalidArgumentException('医保支付金额为 0，无需医保结算');

        $st = $pdo->prepare('SELECT patient_id FROM charge_orders WHERE id=? LIMIT 1');
        $st->execute([$orderId]);
        $pid = (int)$st->fetchColumn();

        $pdo->prepare('INSERT INTO insurance_settlements (charge_order_id, patient_id, total, insurance_pay, self_pay,
            status, note, uid, uname) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$orderId, $pid, $chk['total'], $chk['insurance_pay'], $chk['self_pay'], 'pending',
                mb_substr($note, 0, 255), $uid, mb_substr($uname, 0, 50)]);
        $sid = (int)$pdo->lastInsertId();
        $pdo->commit();
        return ins_settlement_get($pdo, $sid);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function ins_settlement_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT s.*, o.order_no, o.paid_at, p.name AS patient_name, p.phone AS patient_phone
        FROM insurance_settlements s
        LEFT JOIN charge_orders o ON o.id=s.charge_order_id
        LEFT JOIN patients p ON p.id=s.patient_id WHERE s.id=? LIMIT 1');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) throw new InvalidArgumentException('结算记录不存在');
    return $r;
}

/* 上报适配点：真实对接各省医保平台时替换这一个函数即可（签名与返回结构不变）。
 * 当前按「结算金额与自费金额之和等于总额」视为可上报，保证流程可跑、账可对。 */
function ins_push_upstream(array $settlement): array {
    $total = round((float)$settlement['total'], 2);
    $sum = round((float)$settlement['insurance_pay'] + (float)$settlement['self_pay'], 2);
    if (abs($sum - $total) > 0.005) return ['ok' => false, 'msg' => '金额不平：医保 ' . $settlement['insurance_pay'] . ' + 自费 ' . $settlement['self_pay'] . ' ≠ 总额 ' . $settlement['total']];
    return ['ok' => true, 'msg' => '', 'settle_no' => 'YB' . date('Ymd') . str_pad((string)$settlement['id'], 6, '0', STR_PAD_LEFT)];
}

function ins_report(PDO $pdo, int $settlementId, int $uid, string $uname): array {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM insurance_settlements WHERE id=? FOR UPDATE');
        $st->execute([$settlementId]);
        $s = $st->fetch();
        if (!$s) throw new InvalidArgumentException('结算记录不存在');
        if ($s['status'] === 'settled') throw new InvalidArgumentException('已结算完成，无需再报');
        if ($s['status'] === 'failed') { /* 失败可重报：清掉旧的失败原因 */ }
        $res = ins_push_upstream($s);
        if (empty($res['ok'])) {
            $pdo->prepare("UPDATE insurance_settlements SET status='failed', report_msg=? WHERE id=?")
                ->execute([mb_substr((string)($res['msg'] ?? '上报失败'), 0, 255), $settlementId]);
            $pdo->prepare('INSERT INTO insurance_report_logs (settlement_id, ok, msg, uid, uname) VALUES (?,?,?,?,?)')
                ->execute([$settlementId, 0, mb_substr((string)($res['msg'] ?? ''), 0, 255), $uid, mb_substr($uname, 0, 50)]);
            $pdo->commit();
            throw new InvalidArgumentException('上报失败：' . ($res['msg'] ?? '未知原因'));
        }
        $pdo->prepare("UPDATE insurance_settlements SET status='settled', settle_no=?, reported_at=NOW(), report_msg='' WHERE id=?")
            ->execute([(string)($res['settle_no'] ?? ''), $settlementId]);
        $pdo->prepare('INSERT INTO insurance_report_logs (settlement_id, ok, msg, uid, uname) VALUES (?,?,?,?,?)')
            ->execute([$settlementId, 1, '上报成功 ' . ($res['settle_no'] ?? ''), $uid, mb_substr($uname, 0, 50)]);
        $pdo->commit();
        return ins_settlement_get($pdo, $settlementId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function ins_settlements_of_day(PDO $pdo, string $date): array {
    $st = $pdo->prepare('SELECT s.*, o.order_no, o.pay_method, p.name AS patient_name
        FROM insurance_settlements s
        LEFT JOIN charge_orders o ON o.id=s.charge_order_id
        LEFT JOIN patients p ON p.id=s.patient_id
        WHERE DATE(s.created_at)=? ORDER BY s.id DESC');
    $st->execute([$date]);
    return $st->fetchAll();
}

/* 日对账：医保口径应收 = 当天「已收费且支付方式为医保」的收费单合计；
 * 已结算 = 当天结算记录合计；已上报 = 已结算完成合计。
 * 差异分三类：未结算（收了钱没建结算）、金额不一致（结算金额≠收费单金额）、未上报（结算了没报）。
 * 这三类是医保稽核最常问的，所以对账必须把差异逐单列出来，不能只给合计。 */
function ins_reconcile(PDO $pdo, string $date): array {
    $st = $pdo->prepare("SELECT id, order_no, patient_id, total, paid FROM charge_orders
        WHERE DATE(paid_at)=? AND status='paid' AND pay_method='insurance' ORDER BY id");
    $st->execute([$date]);
    $orders = $st->fetchAll();
    $st = $pdo->prepare('SELECT * FROM insurance_settlements WHERE DATE(created_at)=?');
    $st->execute([$date]);
    $setts = [];
    foreach ($st->fetchAll() as $s) $setts[(int)$s['charge_order_id']] = $s;

    $rows = [];
    $sumOrder = 0.0; $sumSettled = 0.0; $sumReported = 0.0;
    $cntNo = 0; $cntDiff = 0; $cntUnreported = 0;
    foreach ($orders as $o) {
        $sumOrder += (float)$o['total'];
        $s = $setts[(int)$o['id']] ?? null;
        $diff = [];
        if (!$s) { $diff[] = '未结算'; $cntNo++; }
        else {
            if (abs((float)$s['total'] - (float)$o['total']) > 0.005) { $diff[] = '金额不一致'; $cntDiff++; }
            $sumSettled += (float)$s['insurance_pay'];
            if ($s['status'] === 'settled') $sumReported += (float)$s['insurance_pay'];
            elseif ($s['status'] !== 'settled') { $diff[] = '未上报'; $cntUnreported++; }
        }
        if ($diff) $rows[] = ['order_id' => (int)$o['id'], 'order_no' => (string)$o['order_no'], 'total' => (float)$o['total'],
            'settlement_id' => $s ? (int)$s['id'] : 0, 'settlement_total' => $s ? (float)$s['total'] : null,
            'status' => $s ? (string)$s['status'] : '', 'diff' => $diff];
    }
    return ['date' => $date, 'orders' => count($orders), 'sum_order' => round($sumOrder, 2),
        'sum_settled' => round($sumSettled, 2), 'sum_reported' => round($sumReported, 2),
        'cnt_unsettled' => $cntNo, 'cnt_amount_diff' => $cntDiff, 'cnt_unreported' => $cntUnreported,
        'rows' => $rows];
}

function ins_stats(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare("SELECT COUNT(*) cnt, IFNULL(SUM(total),0) total, IFNULL(SUM(insurance_pay),0) ins,
        IFNULL(SUM(self_pay),0) self, IFNULL(SUM(status='settled'),0) settled, IFNULL(SUM(status='pending'),0) pending,
        IFNULL(SUM(status='failed'),0) failed
        FROM insurance_settlements WHERE DATE(created_at) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $r = $st->fetch() ?: [];
    $st = $pdo->prepare("SELECT IFNULL(SUM(total),0) FROM charge_orders
        WHERE status='paid' AND pay_method='insurance' AND DATE(paid_at) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $r['charge_total'] = round((float)$st->fetchColumn(), 2);
    $st = $pdo->query('SELECT COUNT(*) FROM insurance_catalog');
    $r['catalog_cnt'] = (int)$st->fetchColumn();
    $st = $pdo->query("SELECT COUNT(*) FROM drug_dict d LEFT JOIN insurance_catalog c
        ON c.kind=IF(d.type='chinese','herb','drug') AND c.ref_id=d.id WHERE c.id IS NULL");
    $r['unmapped_drug'] = (int)$st->fetchColumn();
    return $r;
}

function ins_status_map(): array {
    return ['pending' => '待上报', 'settled' => '已结算', 'failed' => '上报失败'];
}
