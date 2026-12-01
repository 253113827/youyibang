<?php
/* 有医帮 - 金额公式单一实现
 * 为什么抽出来：同一笔钱原先有四份算法各自写在自己的地方——
 *   ① 接诊保存（api.php opd_save）按「单价×数量，中药再×剂数」累计，写 visits 三列费用构成；
 *   ② 处方落库（api.php 同段）再算一遍每张处方的 total；
 *   ③ 收费单构造（api.php charge_build_items）又算一遍单价×数量×剂数，并且把输液单列一类；
 *   ④ 接诊页前端 calcTotals 自己算一遍「合计金额」。
 * 四份写法只要有一处漏掉剂数或分类，就会出现「页面合计 120 元、库里 total_fee 840 元」这种对不上的账。
 * 已踩过的就是这一条：前端 calcTotals 没乘剂数，中药方 7 剂时页面合计只有实际的 1/7，
 * 收费员看到的应收比库里少一大截。现在公式只在这里写一次，其余地方一律调这里。
 *
 * 口径（不是新造，是把原先各处的实际做法固化下来，避免改口径改出历史数据不一致）：
 *  - 单条金额 = 单价 × 数量 ×（中药再乘剂数）；外治按「单价×次数」走同一式子（qty 即次数）；
 *  - 分类：中药→中药费(herb)，西药/输液→西药费(drug)，外治→治疗费(treat)；
 *  - visits 没有独立的检查费列，检查与治疗一律并入 treat_fee（报表四类即 reg/herb/treat/drug）；
 *    收费单明细可以细分到「检查费/输液费」，那是单据口径，比报表细一层，两者不冲突；
 *  - 就诊合计 = 挂号费 + 中药费 + 西药费 + 治疗费（含检查），与历史导入的 total_fee 同一式子；
 *  - 净额 = 收款 − 退费。冲减基数时不允许出现负数（已退费的比收的还多会把提成算成倒扣）。
 * 本库不依赖 api.php，也不依赖 config.php：纯函数，可单独跑测试。 */

/* 分类口径：费用构成（写库/报表）与收费单（单据明细）分开两套，因为输液在库里没有独立列。
 * 分开写不是妥协，而是必须说明白——否则有人会以为输液费在报表里丢了。 */
function fee_kind_visit(): array {
    /* 写库口径：visits 只有 herb/drug/treat 三列，输液并入西药费 */
    return ['western' => 'drug', 'infusion' => 'drug', 'chinese' => 'herb', 'external' => 'treat'];
}

function fee_kind_order(): array {
    /* 单据口径：收费单明细允许把输液单列（收费员要看得出输液收了多少钱），报表汇总时再并回西药费 */
    return ['western' => ['drug', '西药'], 'infusion' => ['infusion', '输液'],
        'chinese' => ['herb', '中药'], 'external' => ['treat', '外治']];
}

function fee_type_cn(string $type): string {
    $m = ['western' => '西药', 'infusion' => '输液', 'chinese' => '中药', 'external' => '外治'];
    return $m[$type] ?? $type;
}

/* 单条处方行金额。$doses 只在中药生效（整方剂数，来自处方头），其余类型强制按 1。
 * 价格按 4 位小数取（中药每克价常有 0.03 这类），乘完再按 2 位小数收口，与库内 decimal(10,2) 一致。 */
function fee_line_amount(array $it, string $type = '', int $doses = 1): float {
    if ($type === '') $type = (string)($it['type'] ?? 'western');
    $price = (float)($it['price'] ?? 0);
    $qty = (float)($it['qty'] ?? 0);
    /* 外治的计量是「次数」不是「数量」：前端虽然把 qty 与 times 同步写，但历史数据/手工补录的条目
     * 只有 times 没有 qty，直接按 qty 算会算出 0 元（金额一致性自检就会报错，患者拿到 0 元的单子）。
     * 缺 qty 时回退 times；两者都没有才按 1 次。 */
    if ($type === 'external' && $qty <= 0) {
        $t = (float)($it['times'] ?? 0);
        $qty = $t > 0 ? $t : 1;
    }
    if ($price <= 0 || $qty <= 0) return 0.0;
    $d = $type === 'chinese' ? max(1, $doses) : 1;
    return round($price * $qty * $d, 2);
}

/* 检查/治疗项目金额：单价 × 次数。次数缺失或非法按 1 次（0 次等于没收钱，多半是没填）。 */
function fee_times_amount(array $it): float {
    $price = (float)($it['price'] ?? 0);
    $times = (float)($it['times'] ?? 1);
    if ($times <= 0) $times = 1;
    if ($price <= 0) return 0.0;
    return round($price * $times, 2);
}

/* 处方整方合计（一条处方一个剂量口径，与 prescriptions.total 同一式子） */
function fee_rx_total(array $items, string $type = 'western', int $doses = 1): float {
    $sum = 0.0;
    foreach ($items as $it) $sum += fee_line_amount($it, $type, $doses);
    return round($sum, 2);
}

/* 一次就诊的费用构成：返回 herb/drug/treat/total 与逐行明细。
 * 逐行明细是给收费单/对账用的，分类合计是给写库用的，两者由同一式子算出来，不会各说各话。 */
function fee_compose(array $rx, array $auxItems = [], array $trtItems = []): array {
    $out = ['herb' => 0.0, 'drug' => 0.0, 'treat' => 0.0, 'total' => 0.0, 'lines' => []];
    $map = fee_kind_visit();
    foreach ($rx as $it) {
        $type = (string)($it['type'] ?? 'western');
        $doses = $type === 'chinese' ? max(1, (int)($it['doses'] ?? 1)) : 1;
        $amt = fee_line_amount($it, $type, $doses);
        if ($amt <= 0) continue;
        $kind = $map[$type] ?? 'drug';
        $out[$kind] = round($out[$kind] + $amt, 2);
        $out['total'] = round($out['total'] + $amt, 2);
        $out['lines'][] = ['kind' => $kind, 'type' => $type, 'amount' => $amt];
    }
    /* 检查与治疗都进治疗费：visits 无检查费列，报表口径里检查费并进治疗费 */
    foreach ([$auxItems, $trtItems] as $arr) {
        foreach ($arr as $it) {
            $amt = fee_times_amount($it);
            if ($amt <= 0) continue;
            $out['treat'] = round($out['treat'] + $amt, 2);
            $out['total'] = round($out['total'] + $amt, 2);
            $out['lines'][] = ['kind' => 'treat', 'type' => 'item', 'amount' => $amt];
        }
    }
    return $out;
}

/* 就诊合计：挂号费 + 费用构成合计。挂号费单列是因为它先于处方产生（建就诊时就定），
 * 历史导入的 total_fee 也是这个式子，实时接诊不能算成另一个数。 */
function fee_visit_total(float $regFee, float $goodsTotal): float {
    return round(max(0.0, $regFee) + max(0.0, $goodsTotal), 2);
}

/* 净额 = 收款 − 退费。$floorZero=true 时不允许为负（用于提成基数冲减，退多了按 0 算而不是倒扣）。 */
function fee_net(float $gross, float $refund, bool $floorZero = false): float {
    $n = round($gross - $refund, 2);
    return $floorZero ? max(0.0, $n) : $n;
}

/* 数据级自检：找出「有实际费用（中药/西药/治疗）但 total_fee 与费用构成对不上」的就诊。
 * 为什么需要这个自检：公式抽成一份只保证新写入一致，历史数据与半路失败的写入仍可能对不上；
 * 报表按 total_fee 求和、提成按费用构成求和，一旦两者不等，同一张库就会算出两个收入数字。
 * 口径说明：只查「有费用」的行。只有挂号费且未接诊的就诊 total_fee=0 属正常（挂号费未结算），
 * 不算不一致——把它算进去反而会把「挂号费比总收入还高」的怪数字带回来。 */
function fee_selfcheck(PDO $pdo, int $limit = 20): array {
    $sql = "SELECT COUNT(*) c FROM visits
        WHERE (herb_fee+drug_fee+treat_fee)>0 AND ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee))>0.01";
    $mismatch = (int)$pdo->query($sql)->fetchColumn();
    $st = $pdo->prepare("SELECT id, registered_at, status, reg_fee, herb_fee, drug_fee, treat_fee, total_fee,
        ROUND(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee),2) diff FROM visits
        WHERE (herb_fee+drug_fee+treat_fee)>0 AND ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee))>0.01
        ORDER BY ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee)) DESC LIMIT " . max(1, $limit));
    $st->execute();
    /* 另一条口径：处方表 total 与「单价×数量×剂数」重算是否一致（处方表自己记的金额不能自成一套） */
    $rxBad = 0; $rxRows = [];
    /* 必须 fetchAll()：foreach 直接遍历 PDOStatement 走的是内部 fetch，
     * 不经过取数层子类覆写的 fetch()，处方明细会拿到密文 → json_decode 失败 → 金额算成 0，
     * 自检就会报一堆"存 731.22、算 0"的假账（这条曾把线上自检打成 FAIL）。 */
    foreach ($pdo->query('SELECT id, visit_id, type, items, doses, total FROM prescriptions')->fetchAll() as $r) {
        $items = json_decode((string)$r['items'], true) ?: [];
        $calc = fee_rx_total($items, (string)$r['type'], (int)($r['doses'] ?? 0));
        if (abs($calc - (float)$r['total']) > 0.01) {
            $rxBad++;
            if (count($rxRows) < $limit) $rxRows[] = ['id' => (int)$r['id'], 'visit_id' => (int)$r['visit_id'],
                'type' => (string)$r['type'], 'stored' => round((float)$r['total'], 2), 'calc' => $calc];
        }
    }
    return ['visit_mismatch' => $mismatch, 'visit_rows' => $st->fetchAll(),
        'rx_mismatch' => $rxBad, 'rx_rows' => $rxRows,
        'ok' => $mismatch === 0 && $rxBad === 0];
}

/* 收费单快照自检：收费单是「钱到底收了多少」的唯一凭据，它自己的应收与明细必须自洽。
 * 为什么单列一条：fee_selfcheck 查的是就诊表与处方表（业务侧金额），收费单是收款侧快照，
 * 两者口径不同——收费单一旦被后续修改（补收、改价、明细被单独改一行）就会出现
 * 「应收 574.20、明细加起来 309.20」这种账，打印件与明细各说一套，对账时才发现。
 * 三类检查：
 *   ① 应收 ≠ 明细合计（含完全没有明细却应收>0 的裸单：打印/核销无从解释这笔钱）
 *   ② 明细金额 ≠ 单价×数量（明细行自己记的金额不能自成一套）
 *   ③ 已收单 paid−找零 ≠ 应收（钱箱里的数与该收的数对不上）
 * 未收（pending）单不查第③项：还没收钱，paid 本就可以是 0。 */
function charge_check(PDO $pdo, int $limit = 20): array {
    $limit = max(1, $limit);
    /* ① 应收与明细合计：用 LEFT JOIN 才能把裸单（没有任何明细）也带出来 */
    $bareSql = "SELECT COUNT(*) FROM charge_orders o
        LEFT JOIN (SELECT order_id, ROUND(SUM(amount),2) s FROM charge_items GROUP BY order_id) i ON i.order_id=o.id
        WHERE o.total > 0 AND (i.s IS NULL OR ABS(o.total-i.s) > 0.01)";
    $bare = (int)$pdo->query($bareSql)->fetchColumn();
    $st1 = $pdo->prepare("SELECT o.id, o.order_no, o.visit_id, o.total, COALESCE(i.s,0) items_sum,
        ROUND(o.total-COALESCE(i.s,0),2) diff, (i.s IS NULL) no_items
        FROM charge_orders o
        LEFT JOIN (SELECT order_id, ROUND(SUM(amount),2) s FROM charge_items GROUP BY order_id) i ON i.order_id=o.id
        WHERE o.total > 0 AND (i.s IS NULL OR ABS(o.total-i.s) > 0.01)
        ORDER BY ABS(o.total-COALESCE(i.s,0)) DESC LIMIT " . $limit);
    $st1->execute();
    /* ② 明细行金额与单价×数量 */
    $itemSql = "SELECT COUNT(*) FROM charge_items WHERE ABS(ROUND(qty*unit_price,2)-amount) > 0.01";
    $itemBad = (int)$pdo->query($itemSql)->fetchColumn();
    $st2 = $pdo->prepare("SELECT id, order_id, kind, name, qty, unit_price, amount,
        ROUND(qty*unit_price,2) calc FROM charge_items
        WHERE ABS(ROUND(qty*unit_price,2)-amount) > 0.01
        ORDER BY ABS(ROUND(qty*unit_price,2)-amount) DESC LIMIT " . $limit);
    $st2->execute();
    /* ③ 已收单：实收减找零必须等于应收（找零是收多了退给患者的，不属于收入） */
    $paySql = "SELECT COUNT(*) FROM charge_orders WHERE status='paid' AND ABS(paid-change_amt-total) > 0.01";
    $payBad = (int)$pdo->query($paySql)->fetchColumn();
    $st3 = $pdo->prepare("SELECT id, order_no, visit_id, total, paid, change_amt,
        ROUND(paid-change_amt-total,2) diff FROM charge_orders
        WHERE status='paid' AND ABS(paid-change_amt-total) > 0.01
        ORDER BY ABS(paid-change_amt-total) DESC LIMIT " . $limit);
    $st3->execute();
    return ['order_mismatch' => $bare, 'order_rows' => $st1->fetchAll(),
        'item_mismatch' => $itemBad, 'item_rows' => $st2->fetchAll(),
        'paid_mismatch' => $payBad, 'paid_rows' => $st3->fetchAll(),
        'ok' => $bare === 0 && $itemBad === 0 && $payBad === 0];
}
