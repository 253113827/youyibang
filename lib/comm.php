<?php
/* 有医帮 - 业绩提成（规则 → 月度核算 → 审核发放）
 * 定位：ABC 的「业绩提成」是按项目/人员设比例（含阶梯），按月核算到人、审核后发放。
 * 本项目原先只有业绩报表（这个月收入多少），没有"这笔收入里谁该拿多少"，提成靠 Excel 手算。
 *
 * 口径取舍（都是为了能和业绩报表对账）：
 *  - 提成基数只来自 visits 的已完成就诊费用构成（reg/herb/drug/treat），与报表收入同一来源；
 *    不用 charge_items 拆项目，因为历史数据里收费单几乎没有（2026-11 之前仅 1 张），
 *    按收费单算会让提成基数长期为 0，而按就诊费用构成算能和报表逐项对上；
 *  - 医生按 visits.doctor_id 归属，收费员按 charge_orders.operator 归属——历史就诊几乎全挂在
 *    uid=1（内置管理员），所以早期提成集中在一人身上，这是数据事实不是算错；
 *  - 退费冲减：pay_status='refunded' 的就诊费用从原归属人身上扣，收费单 refunded 同理；
 *  - 阶梯按"同一人同一项目本期间合计业绩"取档（业绩按毛额取档，冲减按同一比例扣），
 *    配了阶梯优先于固定比例；没配阶梯才用固定比例；
 *  - 已发放的结算单不允许重算（重算会改掉已经发出去的钱），要改必须显式 force。
 * 本库不依赖 api.php：错误抛 InvalidArgumentException。 */

require_once __DIR__ . '/dailyreport.php'; /* 人名解析复用日报那一份（users 无 name 列、内置管理员不在表里） */
require_once __DIR__ . '/fee.php'; /* 冲减净额公式单一实现 */

/* 医生名解析依赖 lib/labels.php 的唯一实现；本库也被脚本/页面单独引入，故在此自带依赖 */
require_once __DIR__ . '/labels.php';
function comm_kinds(): array {
    return ['reg' => '挂号费', 'herb' => '中药费', 'drug' => '西药费', 'infusion' => '输液费',
        'treat' => '治疗费', 'exam' => '检查费', 'other' => '其他', 'all' => '整单'];
}

function comm_kind_cn(string $k): string {
    return comm_kinds()[$k] ?? $k;
}

function comm_status_cn(string $s): string {
    return ['draft' => '待审核', 'reviewed' => '已审核', 'paid' => '已发放', 'void' => '已作废'][$s] ?? $s;
}

function comm_rules(PDO $pdo): array {
    $rows = [];
    foreach ($pdo->query('SELECT * FROM comm_rules ORDER BY role, kind')->fetchAll() as $r) {
        $r['active'] = (int)$r['active'];
        $r['tier'] = $r['tier_json'] !== '' ? (json_decode((string)$r['tier_json'], true) ?: []) : [];
        $rows[] = $r;
    }
    return $rows;
}

/* 规则保存：比例 0-100、阶梯必须是 [{from,rate}] 且 from 递增（乱序的阶梯会算出莫名其妙的比例） */
function comm_rule_save(PDO $pdo, array $d, int $uid, string $uname): array {
    $id = (int)($d['id'] ?? 0);
    $kind = (string)($d['kind'] ?? '');
    if (!isset(comm_kinds()[$kind])) throw new InvalidArgumentException('项目类别不识别：' . $kind);
    $role = (string)($d['role'] ?? '');
    if (!in_array($role, ['doctor', 'cashier'], true)) throw new InvalidArgumentException('计提角色只能是 doctor/cashier');
    $rate = (float)($d['rate'] ?? 0);
    if ($rate < 0 || $rate > 100) throw new InvalidArgumentException('比例应在 0-100 之间（百分比）');
    $tierJson = '';
    $tierRaw = trim((string)($d['tier_json'] ?? ''));
    if ($tierRaw !== '') {
        $t = json_decode($tierRaw, true);
        if (!is_array($t) || !$t) throw new InvalidArgumentException('阶梯必须是 JSON 数组，如 [{"from":0,"rate":8}]');
        $last = -1; $norm = [];
        foreach ($t as $x) {
            if (!isset($x['from'], $x['rate'])) throw new InvalidArgumentException('阶梯每一项都要有 from 与 rate');
            $f = (float)$x['from']; $r2 = (float)$x['rate'];
            if ($f < 0) throw new InvalidArgumentException('阶梯起点不能为负');
            if ($r2 < 0 || $r2 > 100) throw new InvalidArgumentException('阶梯比例应在 0-100 之间');
            if ($f <= $last) throw new InvalidArgumentException('阶梯起点必须递增（不能重复或倒序）');
            $last = $f;
            $norm[] = ['from' => $f, 'rate' => $r2];
        }
        $tierJson = json_encode($norm, JSON_UNESCAPED_UNICODE);
    }
    /* active/note 是"可选字段"：接口局部调用（只改比例、不带 active）时不能把它们误伤成 0/空，
     * 否则改一次比例就把这条规则停用了（已踩过：保存中药规则把 active 写成 0，整项提成消失）。 */
    $hasActive = array_key_exists('active', $d);
    $hasNote = array_key_exists('note', $d);
    $note = $hasNote ? mb_substr(trim((string)$d['note']), 0, 200) : '';
    $active = $hasActive ? (int)!empty($d['active']) : 1;
    if ($id > 0) {
        if (!$hasActive || !$hasNote) {
            $cur = $pdo->prepare('SELECT active, note FROM comm_rules WHERE id=?');
            $cur->execute([$id]);
            $row = $cur->fetch();
            if ($row) {
                if (!$hasActive) $active = (int)$row['active'];
                if (!$hasNote) $note = (string)$row['note'];
            }
        }
        $pdo->prepare('UPDATE comm_rules SET kind=?, role=?, rate=?, tier_json=?, active=?, note=?, uid=?, uname=? WHERE id=?')
            ->execute([$kind, $role, $rate, $tierJson, $active, $note, $uid, mb_substr($uname, 0, 50), $id]);
    } else {
        /* 唯一键 (kind,role)：重复新增就更新既有那条，而不是报错 */
        $pdo->prepare('INSERT INTO comm_rules (kind, role, rate, tier_json, active, note, uid, uname) VALUES (?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE rate=VALUES(rate), tier_json=VALUES(tier_json), active=VALUES(active), note=VALUES(note)')
            ->execute([$kind, $role, $rate, $tierJson, $active, $note, $uid, mb_substr($uname, 0, 50)]);
    }
    return ['rules' => comm_rules($pdo)];
}

/* 阶梯取档：返回适用比例。basis 是毛额业绩（退费冲减不参与取档，按同一比例扣） */
function comm_tier_rate(array $tiers, float $basis): float {
    $rate = null;
    foreach ($tiers as $t) {
        if ($basis >= (float)$t['from']) $rate = (float)$t['rate'];
    }
    return $rate ?? 0.0;
}

function comm_period_range(string $period): array {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) throw new InvalidArgumentException('期间格式应为 YYYY-MM');
    $start = $period . '-01 00:00:00';
    $end = date('Y-m-d 00:00:00', strtotime($start . ' +1 month'));
    return [$start, $end];
}

/* 月度核算：先按人按项目累计基数与冲减，再按规则算比例与金额，最后落结算单 + 明细。
 * 重算会先删掉该期间明细再重建（同一期间只有一份结算单，不堆重复）。 */
function comm_calc(PDO $pdo, string $period, int $uid, string $uname, bool $force = false): array {
    [$start, $end] = comm_period_range($period);
    $st = $pdo->prepare('SELECT * FROM comm_settlements WHERE period=?');
    $st->execute([$period]);
    $old = $st->fetch();
    if ($old && $old['status'] === 'paid' && !$force) {
        throw new InvalidArgumentException('该期间提成已发放，重算会改掉已发出去的钱；确需重算请带 force=1');
    }
    $names = dr_doctor_names($pdo);

    /* 医生基数：已完成就诊的费用构成。退费就诊的费用记到冲减里 */
    $st = $pdo->prepare("SELECT id, doctor_id, reg_fee, herb_fee, drug_fee, treat_fee, pay_status
        FROM visits WHERE status='done' AND registered_at>=? AND registered_at<?");
    $st->execute([$start, $end]);
    $gross = []; $refund = []; $cnt = [];
    foreach ($st->fetchAll() as $v) {
        $pid = (int)$v['doctor_id'];
        $name = labels_doctor($pid, $names);
        $key = 'doctor|' . $pid;
        $isRefund = (string)$v['pay_status'] === 'refunded';
        foreach (['reg' => 'reg_fee', 'herb' => 'herb_fee', 'drug' => 'drug_fee', 'treat' => 'treat_fee'] as $k => $col) {
            $fee = (float)($v[$col] ?? 0);
            if ($fee <= 0) continue;
            $gross[$key][$k] = ($gross[$key][$k] ?? 0) + $fee;
            if ($isRefund) $refund[$key][$k] = ($refund[$key][$k] ?? 0) + $fee;
            $cnt[$key][$k] = ($cnt[$key][$k] ?? 0) + 1;
        }
        $gross[$key]['_name'] = $name;
    }
    /* 收费员基数：收费单实收（历史数据里收费单很少，为 0 属正常，页面/文档已写明） */
    $st = $pdo->prepare("SELECT operator, total, status FROM charge_orders WHERE paid_at>=? AND paid_at<? AND status IN ('paid','refunded')");
    $st->execute([$start, $end]);
    foreach ($st->fetchAll() as $o) {
        $op = trim((string)$o['operator']);
        if ($op === '') $op = '未记名';
        $key = 'cashier|' . $op;
        $gross[$key]['all'] = ($gross[$key]['all'] ?? 0) + (float)$o['total'];
        if ((string)$o['status'] === 'refunded') $refund[$key]['all'] = ($refund[$key]['all'] ?? 0) + (float)$o['total'];
        $cnt[$key]['all'] = ($cnt[$key]['all'] ?? 0) + 1;
        $gross[$key]['_name'] = $op;
    }

    /* 规则索引：kind 精确匹配优先，其次角色级 all */
    $rules = [];
    foreach (comm_rules($pdo) as $r) {
        if (!$r['active']) continue;
        $rules[$r['role']][$r['kind']] = $r;
    }
    $details = []; $basisTotal = 0.0; $refundTotal = 0.0; $amountTotal = 0.0; $persons = [];
    foreach ($gross as $key => $kinds) {
        [$role, $who] = explode('|', $key, 2);
        $name = (string)($kinds['_name'] ?? $who);
        foreach ($kinds as $k => $v) {
            if ($k === '_name') continue;
            $rule = $rules[$role][$k] ?? ($rules[$role]['all'] ?? null);
            if (!$rule) continue;
            $ref = (float)($refund[$key][$k] ?? 0);
            $net = fee_net($v, $ref, true); /* 冲减后不允许为负：退多了按 0 算，不把提成算成倒扣 */
            $rate = $rule['tier'] ? comm_tier_rate($rule['tier'], $v) : (float)$rule['rate'];
            $amt = round($net * $rate / 100, 2);
            $details[] = ['role' => $role, 'person_id' => $role === 'doctor' ? (int)$who : 0, 'person_name' => mb_substr($name, 0, 50),
                'kind' => $k, 'basis' => round($net, 2), 'refund_basis' => round($ref, 2), 'rate' => $rate, 'amount' => $amt,
                'cnt' => (int)($cnt[$key][$k] ?? 0),
                'note' => $rule['tier'] ? '阶梯适用' : ('固定比例 ' . $rate . '%')];
            $basisTotal += $net; $refundTotal += $ref; $amountTotal += $amt;
            $persons[$role . '|' . $name] = 1;
        }
    }
    if (!$details) throw new InvalidArgumentException('该期间没有可计提的数据（没有已完成就诊的费用构成）');

    $pdo->beginTransaction();
    try {
        if ($old) {
            $pdo->prepare('DELETE FROM comm_details WHERE settlement_id=?')->execute([(int)$old['id']]);
            $pdo->prepare('UPDATE comm_settlements SET status=\'draft\', basis_total=?, refund_total=?, amount_total=?, person_cnt=?, detail_cnt=?, uid=?, uname=?, reviewed_at=NULL, paid_at=NULL WHERE id=?')
                ->execute([round($basisTotal, 2), round($refundTotal, 2), round($amountTotal, 2), count($persons), count($details), $uid, mb_substr($uname, 0, 50), (int)$old['id']]);
            $sid = (int)$old['id'];
        } else {
            $pdo->prepare('INSERT INTO comm_settlements (period, status, basis_total, refund_total, amount_total, person_cnt, detail_cnt, uid, uname) VALUES (?,\'draft\',?,?,?,?,?,?,?)')
                ->execute([$period, round($basisTotal, 2), round($refundTotal, 2), round($amountTotal, 2), count($persons), count($details), $uid, mb_substr($uname, 0, 50)]);
            $sid = (int)$pdo->lastInsertId();
        }
        $ins = $pdo->prepare('INSERT INTO comm_details (settlement_id, period, role, person_id, person_name, kind, basis, refund_basis, rate, amount, cnt, note)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($details as $x) {
            $ins->execute([$sid, $period, $x['role'], $x['person_id'], $x['person_name'], $x['kind'], $x['basis'],
                $x['refund_basis'], $x['rate'], $x['amount'], $x['cnt'], mb_substr($x['note'], 0, 200)]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw new InvalidArgumentException('核算写入失败：' . $e->getMessage());
    }
    return ['period' => $period, 'settlement_id' => $sid, 'person_cnt' => count($persons), 'detail_cnt' => count($details),
        'basis_total' => round($basisTotal, 2), 'refund_total' => round($refundTotal, 2), 'amount_total' => round($amountTotal, 2),
        'recalc' => (bool)$old];
}

function comm_list(PDO $pdo, int $limit = 60): array {
    $limit = max(1, min(300, $limit));
    return $pdo->query("SELECT * FROM comm_settlements ORDER BY period DESC LIMIT $limit")->fetchAll();
}

function comm_get(PDO $pdo, string $period): array {
    $st = $pdo->prepare('SELECT * FROM comm_settlements WHERE period=?');
    $st->execute([$period]);
    $s = $st->fetch();
    if (!$s) throw new InvalidArgumentException('该期间还没有核算记录，先点核算');
    $st = $pdo->prepare('SELECT * FROM comm_details WHERE settlement_id=? ORDER BY role, person_name, kind');
    $st->execute([(int)$s['id']]);
    $rows = $st->fetchAll();
    /* 按人聚合，页面按人展示明细（逐项目展开） */
    $by = [];
    foreach ($rows as $r) {
        $k = $r['role'] . '|' . $r['person_name'];
        if (!isset($by[$k])) $by[$k] = ['role' => $r['role'], 'person_name' => $r['person_name'], 'items' => [], 'amount' => 0.0, 'basis' => 0.0, 'refund' => 0.0];
        $by[$k]['items'][] = ['kind' => $r['kind'], 'basis' => (float)$r['basis'], 'refund' => (float)$r['refund_basis'],
            'rate' => (float)$r['rate'], 'amount' => (float)$r['amount'], 'cnt' => (int)$r['cnt'], 'note' => $r['note']];
        $by[$k]['amount'] += (float)$r['amount'];
        $by[$k]['basis'] += (float)$r['basis'];
        $by[$k]['refund'] += (float)$r['refund_basis'];
    }
    foreach ($by as &$p) { $p['amount'] = round($p['amount'], 2); $p['basis'] = round($p['basis'], 2); $p['refund'] = round($p['refund'], 2); }
    unset($p);
    return ['settlement' => $s, 'persons' => array_values($by), 'details' => $rows];
}

/* 状态流转：draft → reviewed → paid；任何非 paid 状态可作废。
 * 不允许跳步——"没审核就发放"是最容易扯皮的地方，所以发放必须先从待审核变已审核。 */
function comm_status(PDO $pdo, string $period, string $to, int $uid, string $uname): array {
    if (!in_array($to, ['reviewed', 'paid', 'void', 'draft'], true)) throw new InvalidArgumentException('状态不识别：' . $to);
    $st = $pdo->prepare('SELECT * FROM comm_settlements WHERE period=?');
    $st->execute([$period]);
    $s = $st->fetch();
    if (!$s) throw new InvalidArgumentException('该期间还没有核算记录');
    $cur = (string)$s['status'];
    if ($to === $cur) throw new InvalidArgumentException('已经是' . comm_status_cn($cur) . '状态，不用再改');
    if ($to === 'paid' && $cur !== 'reviewed') throw new InvalidArgumentException('发放前必须先审核（当前 ' . comm_status_cn($cur) . '）');
    if ($to === 'reviewed' && $cur === 'paid') throw new InvalidArgumentException('已发放的单子不能再退回审核，先作废再重算');
    if ($to === 'draft' && $cur === 'paid') throw new InvalidArgumentException('已发放的单子不能直接退回草稿，先作废再重算');
    $sets = 'status=?'; $args = [$to];
    if ($to === 'reviewed') { $sets .= ', reviewed_at=NOW()'; }
    if ($to === 'paid') { $sets .= ', paid_at=NOW()'; }
    $args[] = $period;
    $pdo->prepare("UPDATE comm_settlements SET $sets WHERE period=?")->execute($args);
    return ['period' => $period, 'from' => $cur, 'to' => $to];
}

function comm_stats(PDO $pdo): array {
    $r = $pdo->query("SELECT COUNT(*) cnt, SUM(status='paid') paid, SUM(status='reviewed') reviewed, SUM(status='draft') draft,
        COALESCE(SUM(amount_total),0) amount FROM comm_settlements")->fetch() ?: [];
    $out = [];
    foreach (['cnt', 'paid', 'reviewed', 'draft'] as $k) $out[$k] = (int)($r[$k] ?? 0);
    $out['amount'] = round((float)($r['amount'] ?? 0), 2);
    $out['rule_cnt'] = (int)$pdo->query('SELECT COUNT(*) FROM comm_rules WHERE active=1')->fetchColumn();
    return $out;
}

function comm_export_rows(PDO $pdo, string $period): array {
    $st = $pdo->prepare('SELECT role, person_name, kind, basis, refund_basis, rate, amount, cnt, note FROM comm_details WHERE period=? ORDER BY role, person_name, kind');
    $st->execute([$period]);
    return $st->fetchAll();
}
