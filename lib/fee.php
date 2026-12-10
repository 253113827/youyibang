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

/* 单一入口：把挂号费/费用构成写回就诊，并按构成算出合计一起写。
 *
 * 为什么要这个入口：三处建就诊（建档即接诊、复诊挂号、预约到诊开单）的 INSERT 都没写 total_fee，
 * 于是挂号费在合计里消失了——线上 24 条就诊 total_fee 小于 reg_fee，物理上不可能
 * （合计比其中一项还小）；收费单已经收了 10 元挂号费，就诊合计却是 0，对账时两个数对不上。
 * 合计不是一个可以单独填的字段，它是构成算出来的：任何改 reg_fee 或改构成的动作都必须走这里，
 * 只改一列不改合计，账面就会出现两个收入数字。 */
function fee_visit_apply(PDO $pdo, int $vid, ?float $regFee = null, ?array $parts = null): array {
    $st = $pdo->prepare('SELECT reg_fee, herb_fee, drug_fee, treat_fee, total_fee FROM visits WHERE id=?');
    $st->execute([$vid]);
    $v = $st->fetch();
    if (!$v) return ['ok' => false, 'error' => '就诊不存在', 'visit_id' => $vid];
    $reg = $regFee === null ? round((float)$v['reg_fee'], 2) : round(max(0.0, $regFee), 2);
    $herb = $parts === null ? round((float)$v['herb_fee'], 2) : round(max(0.0, (float)($parts['herb'] ?? 0)), 2);
    $drug = $parts === null ? round((float)$v['drug_fee'], 2) : round(max(0.0, (float)($parts['drug'] ?? 0)), 2);
    $treat = $parts === null ? round((float)$v['treat_fee'], 2) : round(max(0.0, (float)($parts['treat'] ?? 0)), 2);
    $total = fee_visit_total($reg, $herb + $drug + $treat);
    $pdo->prepare('UPDATE visits SET reg_fee=?, herb_fee=?, drug_fee=?, treat_fee=?, total_fee=? WHERE id=?')
        ->execute([$reg, $herb, $drug, $treat, $total, $vid]);
    return ['ok' => true, 'visit_id' => $vid, 'reg_fee' => $reg, 'herb_fee' => $herb,
            'drug_fee' => $drug, 'treat_fee' => $treat, 'total_fee' => $total,
            'before' => round((float)$v['total_fee'], 2)];
}

/* 接诊保存时「费用构成该不该改」的判据（单一实现）。
 *
 * 为什么需要这个判据：save_opd 原先无条件用前端提交的 rx_items/aux/treatments 重算三列并写回。
 * 前端确实每次都提交（没处方时提交空数组），于是「保存病历」这个动作本身就把费用清零了——
 * 只要这位患者的费用来自历史导入（有 herb_fee 但没有处方行，线上 2680 条这种行），
 * 在接诊页点一次保存（哪怕只改主诉），中药费就从 520.23 变成 0，而且没有处方行可以重算回来。
 * 症状是静默的：保存成功、页面合计变成挂号费、收费台按处方算出的应收却还是原值，两边对不上。
 *
 * 口径（与第七十三章「取不到价是未定价不是 0 元」同一条）：
 *  - 费用构成只能由明细算出；**没有明细可依据时保留原值，不许静默归零**——那是「未知」不是「没有」；
 *  - 明细确实存在过（库里有处方行 / 检查治疗项）而这次提交是空的，才算「用户明确清空」，归零；
 *  - 客户端没提交某个分类时，这个分类一律不动（未提交≠清空）。
 * 判据要用写之前的库状态（pre），不能用写之后——处方行先被删掉再算，就永远判不出「本来有」。
 */
function fee_opd_parts(PDO $pdo, int $vid, array $opt = []): array {
    $rxPosted = !empty($opt['rx_posted']);
    $auxPosted = !empty($opt['aux_posted']);
    $trtPosted = !empty($opt['trt_posted']);
    $rxItems = is_array($opt['rx_items'] ?? null) ? $opt['rx_items'] : [];
    $auxItems = is_array($opt['aux_items'] ?? null) ? $opt['aux_items'] : [];
    $trtItems = is_array($opt['trt_items'] ?? null) ? $opt['trt_items'] : [];

    /* 现值：构成列是这次要决定改不改的对象 */
    $st = $pdo->prepare('SELECT reg_fee, herb_fee, drug_fee, treat_fee FROM visits WHERE id=?');
    $st->execute([$vid]);
    $cur = $st->fetch();
    if (!$cur) return ['ok' => false, 'error' => '就诊不存在'];
    $parts = ['herb' => round((float)$cur['herb_fee'], 2), 'drug' => round((float)$cur['drug_fee'], 2),
              'treat' => round((float)$cur['treat_fee'], 2)];

    /* 写之前的状态：调用方应当传入（保存流程里处方行与病历都先写后算）；测试可直接让函数自己读 */
    if (isset($opt['pre']['had_rx'])) {
        $hadRx = (int)$opt['pre']['had_rx'];
        $preAux = is_array($opt['pre']['aux'] ?? null) ? $opt['pre']['aux'] : [];
        $preTrt = is_array($opt['pre']['trt'] ?? null) ? $opt['pre']['trt'] : [];
    } else {
        $hadRx = (int)$pdo->query('SELECT COUNT(*) FROM prescriptions WHERE visit_id=' . $vid)->fetchColumn();
        $st = $pdo->prepare('SELECT auxiliary_exam, treatments FROM opd_records WHERE visit_id=?');
        $st->execute([$vid]);
        $r = $st->fetch();
        $preAux = json_decode((string)($r['auxiliary_exam'] ?? ''), true) ?: [];
        $preTrt = json_decode((string)($r['treatments'] ?? ''), true) ?: [];
    }

    $kept = []; $src = [];
    /* 中药/西药：由处方条目算 */
    if ($rxPosted) {
        if ($rxItems) {
            $f = fee_compose($rxItems, [], []);
            $parts['herb'] = $f['herb']; $parts['drug'] = $f['drug'];
            $src['herb'] = 'posted';
        } elseif ($hadRx > 0) {
            $parts['herb'] = 0.0; $parts['drug'] = 0.0;
            $src['herb'] = 'cleared';   /* 本来有处方行、这次提交为空 = 用户明确清空 */
        } else {
            $kept[] = 'herb'; $kept[] = 'drug'; $src['herb'] = 'kept';  /* 本来就没有处方明细 */
        }
    } else {
        $kept[] = 'herb'; $kept[] = 'drug'; $src['herb'] = 'kept';      /* 未提交 = 不动 */
    }

    /* 检查/治疗：由检查项与治疗项算（两者合并进治疗费，visits 没有检查费列） */
    if ($auxPosted || $trtPosted) {
        $aux = $auxPosted ? $auxItems : $preAux;   /* 只提交一边时，另一边按库里的明细算，不许当成 0 */
        $trt = $trtPosted ? $trtItems : $preTrt;
        if (!$aux && !$trt) {
            if ($preAux || $preTrt) { $parts['treat'] = 0.0; $src['treat'] = 'cleared'; }
            else { $kept[] = 'treat'; $src['treat'] = 'kept'; }
        } else {
            $parts['treat'] = fee_compose([], $aux, $trt)['treat'];
            $src['treat'] = 'posted';
        }
    } else {
        $kept[] = 'treat'; $src['treat'] = 'kept';
    }

    return ['ok' => true, 'parts' => $parts, 'kept' => $kept, 'src' => $src,
            'had_rx' => $hadRx, 'rx_cleared' => $rxPosted && !$rxItems && $hadRx > 0];
}

/* 净额 = 收款 − 退费。$floorZero=true 时不允许为负（用于提成基数冲减，退多了按 0 算而不是倒扣）。 */
function fee_net(float $gross, float $refund, bool $floorZero = false): float {
    $n = round($gross - $refund, 2);
    return $floorZero ? max(0.0, $n) : $n;
}

/* 数据级自检：找出「有实际费用（中药/西药/治疗）但 total_fee 与费用构成对不上」的就诊。
 * 为什么需要这个自检：公式抽成一份只保证新写入一致，历史数据与半路失败的写入仍可能对不上；
 * 报表按 total_fee 求和、提成按费用构成求和，一旦两者不等，同一张库就会算出两个收入数字。
 * 口径说明：第一类只查「有费用」的行。只有挂号费且未接诊的就诊 total_fee=0 属正常（挂号费未结算），
 * 不算构成不符——把它算进去反而会把「挂号费比总收入还高」的怪数字带回来。
 * 但那条豁免正好盖住了缺陷本身：三处建就诊不写 total_fee，于是「挂号费 200、合计 10」这类
 * 物理上不可能的行被豁免挡在外面，永远查不出来。所以第四类单独查「合计小于挂号费」，
 * 只算 done/in_visit（取消的挂号费要退，合计 0 是对的）。 */
function fee_selfcheck(PDO $pdo, int $limit = 20): array {
    $sql = "SELECT COUNT(*) c FROM visits
        WHERE (herb_fee+drug_fee+treat_fee)>0 AND ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee))>0.01";
    $mismatch = (int)$pdo->query($sql)->fetchColumn();
    $st = $pdo->prepare("SELECT id, registered_at, status, reg_fee, herb_fee, drug_fee, treat_fee, total_fee,
        ROUND(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee),2) diff FROM visits
        WHERE (herb_fee+drug_fee+treat_fee)>0 AND ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee))>0.01
        ORDER BY ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee)) DESC LIMIT " . max(1, $limit));
    $st->execute();
    /* 第四类：合计小于挂号费（单项比合计还大，物理上不可能）。建就诊没写合计的行都在这一类里。 */
    $regBad = (int)$pdo->query("SELECT COUNT(*) FROM visits
        WHERE status IN ('done','in_visit') AND reg_fee > total_fee + 0.01")->fetchColumn();
    $stReg = $pdo->prepare("SELECT id, registered_at, status, reg_fee, herb_fee, drug_fee, treat_fee, total_fee,
        ROUND(reg_fee-total_fee,2) gap FROM visits
        WHERE status IN ('done','in_visit') AND reg_fee > total_fee + 0.01
        ORDER BY (reg_fee-total_fee) DESC LIMIT " . max(1, $limit));
    $stReg->execute();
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
        'reg_gt_total' => $regBad, 'reg_rows' => $stReg->fetchAll(),
        'rx_mismatch' => $rxBad, 'rx_rows' => $rxRows,
        'ok' => $mismatch === 0 && $rxBad === 0 && $regBad === 0];
}

/* 修复通道：把「合计小于构成和」的就诊按构成重算合计。
 * 只补不削——合计大于构成和的行不动：那种情况多半是构成列被后续动作清空了（如处方被删），
 * 削掉合计等于把已收款改小，账面上更难看。修复写审计，改了多少条、每条前后值都留痕。 */
function fee_total_fix(PDO $pdo, bool $dry = true, int $limit = 0): array {
    $rows = $pdo->query("SELECT id, status, reg_fee, herb_fee, drug_fee, treat_fee, total_fee FROM visits
        WHERE status IN ('done','in_visit') AND ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee))>0.01
          AND total_fee < (reg_fee+herb_fee+drug_fee+treat_fee)
        ORDER BY id")->fetchAll();
    $fixed = []; $before = 0.0; $after = 0.0;
    foreach ($rows as $r) {
        if ($limit > 0 && count($fixed) >= $limit) break;
        $calc = fee_visit_total((float)$r['reg_fee'], (float)$r['herb_fee'] + (float)$r['drug_fee'] + (float)$r['treat_fee']);
        if ($dry) { $fixed[] = ['id' => (int)$r['id'], 'status' => $r['status'], 'stored' => round((float)$r['total_fee'], 2), 'calc' => $calc]; continue; }
        $res = fee_visit_apply($pdo, (int)$r['id']);
        if (!empty($res['ok'])) {
            $before += (float)$res['before']; $after += (float)$res['total_fee'];
            $fixed[] = ['id' => (int)$r['id'], 'status' => $r['status'], 'stored' => round((float)$res['before'], 2), 'calc' => $calc];
        }
    }
    return ['dry' => $dry, 'cnt' => count($fixed), 'rows' => $fixed,
            'before_sum' => round($before, 2), 'after_sum' => round($after, 2),
            'delta' => round($after - $before, 2)];
}

/* 收费单快照自检：收费单是「钱到底收了多少」的唯一凭据，它自己的应收与明细必须自洽。
 * 为什么单列一条：fee_selfcheck 查的是就诊表与处方表（业务侧金额），收费单是收款侧快照，
 * 两者口径不同——收费单一旦被后续修改（补收、改价、明细被单独改一行）就会出现
 * 「应收 574.20、明细加起来 309.20」这种账，打印件与明细各说一套，对账时才发现。
 * 五类检查：
 *   ① 应收 ≠ 明细合计（含完全没有明细却应收>0 的裸单：打印/核销无从解释这笔钱）
 *   ② 明细金额 ≠ 单价×数量（明细行自己记的金额不能自成一套）
 *   ③ 已收单 paid−找零 ≠ 应收（钱箱里的数与该收的数对不上）
 *   ④ 已收款/已退费单缺 paid_at（日报按 paid_at 归日，缺了这笔钱不进任何一天）
 *   ⑤ 已退费单缺 refund_at（日报按 refund_at 归日，缺了退费永远扣不回来）
 * 未收（pending）单不查第③项：还没收钱，paid 本就可以是 0。
 * ① 原先带 `o.total > 0` 过滤，把「应收 0、明细却有金额」的单整类挡在门外——0 应收不等于
 * 没有应收，那正是明细被加过、应收没跟上的形状。 */
function charge_check(PDO $pdo, int $limit = 20): array {
    $limit = max(1, $limit);
    /* ① 应收与明细合计：用 LEFT JOIN 才能把裸单（没有任何明细）也带出来。
     * 两种形状都要报：有明细但合计不符（含应收 0）、没有明细却应收>0。 */
    $badSql = "((i.s IS NOT NULL AND ABS(o.total-i.s) > 0.01) OR (i.s IS NULL AND o.total > 0))";
    $bareSql = "SELECT COUNT(*) FROM charge_orders o
        LEFT JOIN (SELECT order_id, ROUND(SUM(amount),2) s FROM charge_items GROUP BY order_id) i ON i.order_id=o.id
        WHERE " . $badSql;
    $bare = (int)$pdo->query($bareSql)->fetchColumn();
    $st1 = $pdo->prepare("SELECT o.id, o.order_no, o.visit_id, o.status, o.total, COALESCE(i.s,0) items_sum,
        ROUND(o.total-COALESCE(i.s,0),2) diff, (i.s IS NULL) no_items
        FROM charge_orders o
        LEFT JOIN (SELECT order_id, ROUND(SUM(amount),2) s FROM charge_items GROUP BY order_id) i ON i.order_id=o.id
        WHERE " . $badSql . "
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
    /* ④ 已收款/已退费单缺 paid_at：日报按 paid_at 归日，缺了这笔钱不进任何一天——钱收了、
     * 报表上却没有，且不会报错。退费单的 paid_at 同样要查（收款与退费是两笔事实）。 */
    $stampSql = "SELECT COUNT(*) FROM charge_orders WHERE status IN ('paid','refunded') AND paid_at IS NULL";
    $stampBad = (int)$pdo->query($stampSql)->fetchColumn();
    $st4 = $pdo->prepare("SELECT id, order_no, visit_id, status, total FROM charge_orders
        WHERE status IN ('paid','refunded') AND paid_at IS NULL ORDER BY id DESC LIMIT " . $limit);
    $st4->execute();
    /* ⑤ 已退费单缺 refund_at：退费按 refund_at 归日单列，缺了净额永远扣不回来。 */
    $rfSql = "SELECT COUNT(*) FROM charge_orders WHERE status='refunded' AND refund_at IS NULL";
    $rfBad = (int)$pdo->query($rfSql)->fetchColumn();
    $st5 = $pdo->prepare("SELECT id, order_no, visit_id, total, paid_at FROM charge_orders
        WHERE status='refunded' AND refund_at IS NULL ORDER BY id DESC LIMIT " . $limit);
    $st5->execute();
    return ['order_mismatch' => $bare, 'order_rows' => $st1->fetchAll(),
        'item_mismatch' => $itemBad, 'item_rows' => $st2->fetchAll(),
        'paid_mismatch' => $payBad, 'paid_rows' => $st3->fetchAll(),
        'stamp_mismatch' => $stampBad, 'stamp_rows' => $st4->fetchAll(),
        'refund_stamp_mismatch' => $rfBad, 'refund_stamp_rows' => $st5->fetchAll(),
        'ok' => $bare === 0 && $itemBad === 0 && $payBad === 0 && $stampBad === 0 && $rfBad === 0];
}

/* 收费单修复：只动「还没收钱」的单子。
 * 为什么修复范围这么窄：`total` 在未收款单上只是报价（建单/重建时由明细算出），可以按明细
 * 重算；一旦收了钱，`total` 就成了收款凭据——钱箱里实际发生的是 paid−找零，改 total 会让
 * 「实收−找零=应收」这条恒等式当场破掉（第③类凭空多出来一条）。所以已收款/已退费的单子
 * 一律只报不动。
 * ② 明细金额错不动：明细是凭据（单价×数量是算术，金额是实际收的），改哪一个都可能错。
 * ④⑤ 缺时间戳不动：时间不能猜——从 created_at 推或从审计里翻都是替事实编一个值。 */
function charge_recon_fix(PDO $pdo, bool $dry = true, int $uid = 0, string $uname = 'system'): array {
    $c = charge_check($pdo, 500);
    $fixed = 0; $delta = 0; $skip = [];
    foreach ($c['order_rows'] as $row) {
        $st = (string)$row['status'];
        if ($st !== 'pending') {
            $skip[] = ['order_id' => (int)$row['id'], 'order_no' => (string)$row['order_no'],
                'why' => '已收款/已退费的单子，应收是收款凭据（钱箱里的数才是事实），只报不动'];
            continue;
        }
        $calc = round((float)$row['items_sum'], 2);
        if ($dry) { $fixed++; $delta += ($calc - (float)$row['total']); continue; }
        $pdo->beginTransaction();
        try {
            $s = $pdo->prepare('SELECT * FROM charge_orders WHERE id=? FOR UPDATE');
            $s->execute([(int)$row['id']]);
            $o = $s->fetch();
            if (!$o || (string)$o['status'] !== 'pending') { $pdo->rollBack(); continue; }
            $pdo->prepare('UPDATE charge_orders SET total=? WHERE id=?')->execute([$calc, (int)$row['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $fixed++; $delta += ($calc - (float)$row['total']);
    }
    /* ② 明细金额错、④⑤ 缺时间戳都只报不动，逐类进 skip 让人看见 */
    if ($c['item_mismatch'] > 0) $skip[] = ['why' => '明细金额与单价×数量不符 ' . $c['item_mismatch'] . ' 条（明细是凭据，只报不动）'];
    if ($c['paid_mismatch'] > 0) $skip[] = ['why' => '已收单实收−找零与应收不符 ' . $c['paid_mismatch'] . ' 张（钱箱事实，只报不动）'];
    if ($c['stamp_mismatch'] > 0) $skip[] = ['why' => '已收款/已退费单缺收款时间 ' . $c['stamp_mismatch'] . ' 张（时间不能猜，只报不动）'];
    if ($c['refund_stamp_mismatch'] > 0) $skip[] = ['why' => '已退费单缺退费时间 ' . $c['refund_stamp_mismatch'] . ' 张（时间不能猜，只报不动）'];
    return ['dry' => $dry, 'fixed' => $fixed, 'delta' => round($delta, 2), 'skipped' => count($skip),
            'skip_rows' => array_slice($skip, 0, 20),
            'before' => ['order_mismatch' => $c['order_mismatch'], 'item_mismatch' => $c['item_mismatch'],
                'paid_mismatch' => $c['paid_mismatch'], 'stamp_mismatch' => $c['stamp_mismatch'],
                'refund_stamp_mismatch' => $c['refund_stamp_mismatch']]];
}
