<?php
/* 有医帮 - 药材取价与饮片档案单一实现（第七十三章）
 *
 * 为什么抽出来：同一味药的价格原先有两条互不相干的通道——
 *   ① herb_prices（供应商报价表，按克，548 味）：接诊页「价格来源」选某家供应商后批量取价；
 *   ② drug_dict（药品字典，饮片 23 味，price 按克）：发药按名称查档案、收费按字典价。
 * 两条通道各写各的价，同一味药差价能到 3 倍（金银花 报价 0.39 / 字典 0.12，柴胡 0.33 / 0.12，
 * 当归 0.39 / 0.20）。这不是四舍五入，是两套口径各说各话。
 *
 * 线上实况（第七十三章取证）：10 张中药处方 91 条条目里，79 条价格 0、90 条无 drug_id、
 * 5 张连剂数都没有；10 张处方对应的就诊里 9 张 herb_fee=0。患者拿到 0 元的中药方，
 * 发药页把每一条都标成「无档案」卡住——两个毛病是同一个根：取价和建档都不在这份数据里做。
 *
 * 口径（写死在这里，别再各写一份）：
 *  - 饮片售价按「供应商报价」取，字典价是院内旧定价，只作兜底；取到哪本账必须回报 src，
 *    不许把兜底价伪装成报价（第 70 章的老毛病：判据与执行不指向同一份数据，换个地方重演）；
 *  - 未选供应商时按字典价兜底，兜不到再退到最新报价，仍取不到就返回 src=none —— 0 元要看得见；
 *  - 炮制前缀（炒/姜/炙/酒/醋/盐/煅/麸炒/蜜/土炒/砂炒/煨/焦）与别名只在原名取不到价时降级使用，
 *    并在结果里标 norm=true：炮制品与生品价格本就不同，拿生品价顶炮制品是降级不是等价；
 *  - 已带价（price>0）的条目一律不覆盖，只补 0 元条目——手工改过的价不能被批量取价冲掉。
 * 本库只依赖 PDO，不依赖 api.php / config.php，可单独跑测试。
 */

require_once __DIR__ . '/stock.php';

/* 两本账的名字，给页面与自检引用，避免各处硬编码字符串 */
function herb_price_books(): array {
    return ['quote' => '供应商报价（herb_prices）', 'quote_any' => '他行报价（herb_prices 最新）',
            'dict' => '院内字典价（drug_dict）', 'manual' => '手工录入', 'none' => '未定价'];
}

/* 取价顺序：选了供应商按报价→他行→字典；没选供应商按字典→他行报价。
 * 两个顺序都写在这里，前端/后端都不许再自己排一遍。 */
function herb_price_order(string $supplier = ''): array {
    return $supplier !== '' ? ['quote', 'quote_any', 'dict'] : ['dict', 'quote_any'];
}

/* 名称候选：原名 → 剥炮制前缀 → 别名。别名表只收「原名两本账都查不到、目标名确实存在」的配对，
 * 每条都是线上核过的（第七十三章取证），不要往里塞没验过的猜测——猜错一次就是把别的药价挂上去。 */
function herb_name_candidates(string $name): array {
    $name = trim($name);
    if ($name === '') return [];
    $out = [$name];
    $prefixes = ['麸炒', '清炒', '土炒', '砂炒', '醋炒', '酒炒', '姜', '炒', '炙', '酒', '醋', '盐', '煅', '蜜', '煨', '焦'];
    foreach ($prefixes as $p) {
        if (mb_strpos($name, $p) === 0) {
            $rest = mb_substr($name, mb_strlen($p));
            if (mb_strlen($rest) >= 2 && $rest !== $name) { $out[] = $rest; break; }
        }
    }
    $alias = ['浙贝母' => '浙贝', '姜厚朴' => '厚朴', '云苓' => '茯苓', '银花' => '金银花', '二花' => '金银花'];
    if (isset($alias[$name]) && !in_array($alias[$name], $out, true)) $out[] = $alias[$name];
    return $out;
}

/* 单味取价：返回 price/src/supplier/matched/norm/unit。src 是这本价的出处，页面必须照抄给人看。 */
function herb_price_lookup(PDO $pdo, string $name, string $supplier = ''): array {
    $none = ['price' => 0.0, 'src' => 'none', 'supplier' => '', 'matched' => '', 'norm' => false, 'unit' => '克'];
    $cands = herb_name_candidates($name);
    if (!$cands) return $none;
    $q1 = $pdo->prepare('SELECT price, supplier, unit FROM herb_prices WHERE name = ? AND supplier = ? LIMIT 1');
    $q2 = $pdo->prepare('SELECT price, supplier, unit FROM herb_prices WHERE name = ? ORDER BY updated_at DESC, id DESC LIMIT 1');
    $q3 = $pdo->prepare("SELECT price FROM drug_dict WHERE name = ? AND type = 'chinese' LIMIT 1");
    foreach ($cands as $i => $n) {
        foreach (herb_price_order($supplier) as $src) {
            if ($src === 'quote') {
                if ($supplier === '') continue;
                $q1->execute([$n, $supplier]);
                $r = $q1->fetch();
                if ($r) return ['price' => (float)$r['price'], 'src' => 'quote', 'supplier' => (string)$r['supplier'],
                                 'matched' => $n, 'norm' => $i > 0, 'unit' => (string)($r['unit'] ?: '克')];
            } elseif ($src === 'quote_any') {
                $q2->execute([$n]);
                $r = $q2->fetch();
                if ($r) return ['price' => (float)$r['price'], 'src' => 'quote_any', 'supplier' => (string)$r['supplier'],
                                 'matched' => $n, 'norm' => $i > 0, 'unit' => (string)($r['unit'] ?: '克')];
            } else {
                $q3->execute([$n]);
                $p = $q3->fetchColumn();
                if ($p !== false) return ['price' => (float)$p, 'src' => 'dict', 'supplier' => '',
                                         'matched' => $n, 'norm' => $i > 0, 'unit' => '克'];
            }
        }
    }
    return $none;
}

/* 饮片档案：按名称（含候选名）查字典。中药条目要发药就得挂上档案，
 * 原先 91/91 条 drug_id 为空，发药页把整张方都标成「无档案」——档案不是可选项。 */
function herb_archive_get(PDO $pdo, string $name): ?array {
    $st = $pdo->prepare("SELECT id, name, spec, unit, price, stock FROM drug_dict WHERE name = ? AND type = 'chinese' LIMIT 1");
    foreach (herb_name_candidates($name) as $n) {
        $st->execute([$n]);
        $r = $st->fetch();
        if ($r) return $r;
    }
    return null;
}

/* 补建单味档案：价取报价（不取字典——字典里还没有这味，谈不上字典价）。
 * $dry=true 只报将建，不写库；补建是显式动作，不许在保存病历时偷偷建 548 味药。 */
function herb_archive_ensure(PDO $pdo, string $name, float $price = 0.0, bool $dry = true): array {
    $have = herb_archive_get($pdo, $name);
    if ($have) return ['name' => $name, 'id' => (int)$have['id'], 'created' => false];
    if ($dry) return ['name' => $name, 'id' => 0, 'created' => true];
    $pdo->prepare("INSERT INTO drug_dict (name, spec, manufacturer, type, unit, price, stock, min_stock) VALUES (?,?,?,?,?,?,0,0)")
        ->execute([$name, '', '', 'chinese', 'g', round($price, 2)]);
    return ['name' => $name, 'id' => (int)$pdo->lastInsertId(), 'created' => true];
}

/* 批量补建：报价表里有、字典里没有的饮片。返回将建清单、已建清单，以及「两本账价差」清单
 * （价差单列而不覆盖——字典价可能是院内定价，静默改写等于偷偷涨价）。
 * $only 非空时只处理指定药名（测试与定向补建都用它，免得跑一次就把 500 多味全建上）。 */
function herb_archive_sync(PDO $pdo, bool $dry = true, int $limit = 0, array $only = []): array {
    /* 每味取「最新一次报价」作为建档价，与 herb_price_lookup 的 quote_any 同一口径（updated_at 最新）。
     * 不用 MAX(price)：同一味不同供应商报价高低不等，取最高会把建档价抬成别家的价。 */
    $rows = [];
    $stq = $pdo->query('SELECT name, price, supplier FROM herb_prices WHERE name <> "" ORDER BY updated_at DESC, id DESC');
    foreach ($stq->fetchAll() as $r) if (!isset($rows[$r['name']])) $rows[$r['name']] = $r;
    ksort($rows);
    $dict = [];
    foreach ($pdo->query("SELECT id, name, price FROM drug_dict WHERE type='chinese'") as $r)
        $dict[$r['name']] = $r;
    $create = []; $exist = 0; $covered = 0; $diff = [];
    foreach ($rows as $r) {
        $n = (string)$r['name'];
        if ($only && !in_array($n, $only, true)) continue;
        if (isset($dict[$n])) {
            $exist++;
            $dp = (float)$dict[$n]['price']; $qp = (float)$r['price'];
            if ($dp > 0 && $qp > 0 && abs($dp - $qp) > 0.0001) $diff[] = ['name' => $n, 'dict' => $dp, 'quote' => $qp];
            continue;
        }
        /* 降级能挂上的不另建：炒白术靠白术档案就能发药，硬给它建一条 0 库存的空档案，
         * 发药反而先匹配到空档案、报「库存不足」——比不建更糟。这里的判据必须与
         * herb_archive_ensure 同一份（都用 herb_archive_get），否则预检说「要建 3 味」、
         * 真建说「建了 17 味」，两边永远对不上（第七十三章踩过这个坑）。 */
        if (herb_archive_get($pdo, $n)) { $covered++; continue; }
        $create[] = ['name' => $n, 'price' => (float)$r['price'], 'supplier' => (string)$r['supplier']];
    }
    $made = [];
    if (!$dry) {
        foreach ($create as $c) {
            if ($limit > 0 && count($made) >= $limit) break;
            $r = herb_archive_ensure($pdo, $c['name'], $c['price'], false);
            if ($r['created']) $made[] = $c['name'];
        }
    }
    return ['dry' => $dry, 'will_create' => $create, 'created' => $made,
            'exist' => $exist, 'covered' => $covered, 'price_diff' => array_slice($diff, 0, 50), 'diff_cnt' => count($diff)];
}

/* 处方条目规范化：把「取价」「建档」「空名」三件事一次做完，并如实回报。
 * 返回的 zero / no_archive 是给人看的告警清单——保存成功不等于计价成功，
 * 0 元条目必须在响应里点名，否则患者拿着 0 元的方子走了，谁也不知道。 */
function herb_rx_normalize(PDO $pdo, array $items, string $supplier = ''): array {
    $out = ['items' => [], 'filled' => 0, 'kept' => 0, 'blank' => 0,
            'zero' => [], 'no_archive' => [], 'norm' => [], 'src' => []];
    foreach ($items as $it) {
        $name = trim((string)($it['name'] ?? ''));
        if ($name === '') { $out['blank']++; continue; } /* 空名条目剔除：落库只会给发药与收费添乱 */
        $type = (string)($it['type'] ?? 'western');
        if ($type === 'chinese') {
            $price = (float)($it['price'] ?? 0);
            if ($price <= 0) {
                $lk = herb_price_lookup($pdo, $name, $supplier);
                if ($lk['price'] > 0) {
                    $it['price'] = $lk['price'];
                    $out['filled']++;
                } else {
                    $out['zero'][] = $name;
                }
                $it['price_src'] = $lk['src'];
                if ($lk['norm']) { $it['price_name'] = $lk['matched']; $out['norm'][] = $name . '→' . $lk['matched']; }
                $out['src'][$lk['src']] = (int)($out['src'][$lk['src']] ?? 0) + 1;
            } else {
                $out['kept']++;
                if (empty($it['price_src'])) $it['price_src'] = 'manual';
            }
            if (empty($it['drug_id'])) {
                $a = herb_archive_get($pdo, $name);
                if ($a) { $it['drug_id'] = (int)$a['id']; }
                else { $out['no_archive'][] = $name; }
            }
        }
        $out['items'][] = $it;
    }
    return $out;
}

/* 处方里实际用过的饮片名（去重）。补建档案按这个范围建，不按整张报价表建：
 * 报价表 548 味里绝大多数还没开过方，全建进去会让库存页多出五百多条「未入库」的噪音行，
 * 真正需要档案的是「已经在方子上出现过」的那几十味。 */
function herb_rx_names(PDO $pdo): array {
    require_once __DIR__ . '/rx_crypt.php';
    $out = [];
    foreach ($pdo->query("SELECT items FROM prescriptions WHERE type='chinese'") as $r) {
        $arr = json_decode((string)rx_items_dec($r['items']), true);
        if (!is_array($arr)) continue;
        foreach ($arr as $it) {
            $n = trim((string)($it['name'] ?? ''));
            if ($n !== '') $out[$n] = 1;
        }
    }
    return array_keys($out);
}

/* 补建范围：处方里用过的药名 + 取价时归一化命中的报价名。
 * 为什么要加后半段：方上写「姜厚朴」，报价表里叫「厚朴」，降级取价能取到价，但档案在「厚朴」
 * 名下——只按处方原名建档案，姜厚朴永远挂不上（取得到价、发不出药）。所以把命中名一并纳入，
 * 建的是「厚朴」的档案，姜厚朴靠降级匹配挂上去。 */
function herb_rx_archive_names(PDO $pdo): array {
    $out = [];
    foreach (herb_rx_names($pdo) as $n) {
        $out[$n] = 1;
        $lk = herb_price_lookup($pdo, $n, '');
        if ($lk['matched'] !== '' && ($lk['src'] === 'quote' || $lk['src'] === 'quote_any')) $out[$lk['matched']] = 1;
    }
    return array_keys($out);
}

/* 数据级自检：全库中药条目的计价与建档覆盖率。给「药材两本账」卡片用，也给 verify.sh 线上复算。
 * 建档分两个口径报，不要混：
 *  - no_archive：按名称（含炮制前缀/别名降级）查不到饮片档案 —— 这才是「发不出去」的原因；
 *  - stored_null：条目里的 drug_id 列为空 —— 存量数据的历史痕迹，补建档案不会回头改历史行。
 * 只报 stored_null 会让人以为补档没用（补完列还是空），只报 no_archive 又会掩盖「档案没挂到条目上」。
 * 价格同理：0 元条目按条目自带 price 判，不看字典价——处方存的是开方当时的价格快照。 */
function herb_ledger_scan(PDO $pdo, int $sample = 5): array {
    require_once __DIR__ . '/rx_crypt.php';
    $rxn = 0; $line = 0; $zero = 0; $noArc = 0; $storedNull = 0; $blank = 0; $noDoses = 0;
    $zeroSample = []; $noArcSample = []; $names = [];
    $st = $pdo->query("SELECT id, visit_id, items, doses, total FROM prescriptions WHERE type='chinese' ORDER BY id");
    foreach ($st->fetchAll() as $r) {
        $rxn++;
        if (!(int)$r['doses']) $noDoses++;
        $arr = json_decode((string)rx_items_dec($r['items']), true);
        if (!is_array($arr)) continue;
        foreach ($arr as $it) {
            $line++;
            $n = trim((string)($it['name'] ?? ''));
            if ($n === '') { $blank++; continue; }
            $names[$n] = 1;
            if ((float)($it['price'] ?? 0) <= 0) {
                $zero++;
                if (count($zeroSample) < $sample) $zeroSample[] = ['visit_id' => (int)$r['visit_id'], 'name' => $n];
            }
            if (empty($it['drug_id'])) $storedNull++;
            if (!herb_archive_get($pdo, $n)) {
                $noArc++;
                if (count($noArcSample) < $sample) $noArcSample[] = ['visit_id' => (int)$r['visit_id'], 'name' => $n];
            }
        }
    }
    /* 有价无药 / 有药无价：报价表与字典的覆盖差，是「补档案」该补多少的底数 */
    $quote = $pdo->query('SELECT COUNT(DISTINCT name) FROM herb_prices WHERE name <> ""')->fetchColumn();
    $dict = $pdo->query("SELECT COUNT(*) FROM drug_dict WHERE type='chinese'")->fetchColumn();
    $onlyQuote = (int)$pdo->query("SELECT COUNT(DISTINCT h.name) FROM herb_prices h
        WHERE h.name <> '' AND NOT EXISTS (SELECT 1 FROM drug_dict d WHERE d.name=h.name AND d.type='chinese')")->fetchColumn();
    $onlyDict = (int)$pdo->query("SELECT COUNT(*) FROM drug_dict d WHERE d.type='chinese'
        AND NOT EXISTS (SELECT 1 FROM herb_prices h WHERE h.name=d.name)")->fetchColumn();
    return ['rx_cnt' => $rxn, 'line' => $line, 'zero' => $zero, 'no_archive' => $noArc,
            'stored_null' => $storedNull, 'blank' => $blank, 'no_doses' => $noDoses, 'name_cnt' => count($names),
            'quote_names' => (int)$quote, 'dict_names' => (int)$dict,
            'only_quote' => $onlyQuote, 'only_dict' => $onlyDict,
            'zero_sample' => $zeroSample, 'no_archive_sample' => $noArcSample,
            'ok' => $zero === 0 && $noArc === 0 && $blank === 0];
}
