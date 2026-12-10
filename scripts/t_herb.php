<?php
/* 有医帮 - 药材取价与饮片档案行为验证（CLI）
 *
 * 验的都是「不报错但不成立」的那类事：
 *   ① 取不到价必须回报 src=none，不许静默按 0 收（原先前端未选价格源就整方归零）；
 *   ② 取价要说出价从哪本账来：指定供应商→报价、未指定→字典兜底、只有他行报价→他行；
 *   ③ 已带价的条目不许被批量取价冲掉（手工改过的价不能被覆盖）；
 *   ④ 炮制前缀降级取价必须标 norm=true 并记下实际匹配到的药名（炒X→X 扣的是生品）；
 *   ⑤ 条目要挂上饮片档案，无档案的要进 no_archive 清单，不许沉默地留在 drug_id=null；
 *   ⑥ 空名条目剔除而不是落库；
 *   ⑦ 补建档案 dry 不写库、真建能查到（报价表有、字典无的饮片才建）。
 *
 * 造数、验完自清理。输出 OK 或 FAIL:原因。
 */
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/herb.php';

$pdo = db();
$made = ['herb' => [], 'dict' => []];
$tag = '药价验证' . date('His');

function t_chk(bool $cond, string $msg): void {
    global $bad;
    if (!$cond) $bad[] = $msg;
}

$bad = [];
try {
    /* ---- 造数：两条报价（不同供应商）+ 两条饮片档案 ---- */
    $q1 = $tag . '甲';   /* 只在这家供应商有报价 */
    $q2 = $tag . '乙';   /* 只有他行报价 */
    $q3 = $tag . '丙';   /* 只有字典价 */
    $q4 = $tag . '丁';   /* 两本账都没有 */
    $supA = '测试供应商A' . date('His');
    $supB = '测试供应商B' . date('His');

    $ins = $pdo->prepare('INSERT INTO herb_prices (supplier, name, price, unit, updated_at) VALUES (?,?,?,?,NOW())');
    $ins->execute([$supA, $q1, 0.3300, '克']); $made['herb'][] = (int)$pdo->lastInsertId();
    $ins->execute([$supB, $q2, 0.4400, '克']); $made['herb'][] = (int)$pdo->lastInsertId();
    /* 炮制前缀降级：炒X 无报价、X 有报价 */
    $q5 = $tag . '戊';
    $ins->execute([$supA, $q5, 0.5500, '克']); $made['herb'][] = (int)$pdo->lastInsertId();

    $insD = $pdo->prepare("INSERT INTO drug_dict (name, spec, manufacturer, type, unit, price, stock, min_stock) VALUES (?,?,?,?,?,?,?,?)");
    $insD->execute([$q1, '', '', 'chinese', 'g', 0.1200, 0, 0]); $made['dict'][] = (int)$pdo->lastInsertId();
    $insD->execute([$q3, '', '', 'chinese', 'g', 0.1800, 0, 0]); $made['dict'][] = (int)$pdo->lastInsertId();

    /* ---- ② 取价出处 ---- */
    $a = herb_price_lookup($pdo, $q1, $supA);
    t_chk($a['src'] === 'quote' && abs($a['price'] - 0.33) < 1e-9, '指定供应商时未按该家报价取价');
    $b = herb_price_lookup($pdo, $q1, '');
    t_chk($b['src'] === 'dict' && abs($b['price'] - 0.12) < 1e-9, '未指定供应商时未按字典价兜底');
    $c = herb_price_lookup($pdo, $q2, '');
    t_chk($c['src'] === 'quote_any' && abs($c['price'] - 0.44) < 1e-9, '只有他行报价时未退到报价取价');
    $d = herb_price_lookup($pdo, $q4, $supA);
    t_chk($d['src'] === 'none' && $d['price'] == 0.0, '两本账都没有时应报 src=none');

    /* ---- ④ 炮制前缀降级 ---- */
    $e = herb_price_lookup($pdo, '炒' . $q5, '');
    t_chk($e['price'] > 0 && $e['norm'] === true && $e['matched'] === $q5, '炮制前缀降级取价未标记 norm 或未记实际匹配名');

    /* ---- ① ③ ⑥ 条目规范化 ---- */
    $items = [
        ['name' => $q1, 'type' => 'chinese', 'qty' => 10, 'price' => 0, 'drug_id' => null],
        ['name' => $q3, 'type' => 'chinese', 'qty' => 5, 'price' => 9.99, 'drug_id' => null], /* 已带价，不许覆盖 */
        ['name' => $q4, 'type' => 'chinese', 'qty' => 3, 'price' => 0, 'drug_id' => null],      /* 未定价，必须点名 */
        ['name' => '', 'type' => 'chinese', 'qty' => 1, 'price' => 0, 'drug_id' => null],      /* 空名，必须剔除 */
    ];
    $n = herb_rx_normalize($pdo, $items, $supA);
    t_chk(count($n['items']) === 3, '空名条目没有被剔除');
    t_chk($n['blank'] === 1, '空名条目计数不对');
    t_chk($n['filled'] === 1, '未定价条目没有被补价');
    t_chk($n['kept'] === 1 && abs((float)$n['items'][1]['price'] - 9.99) < 1e-9, '已带价的条目被批量取价覆盖');
    t_chk(in_array($q4, $n['zero'], true), '未定价条目没有进 zero 清单（静默按 0 收）');
    t_chk($n['items'][2]['price_src'] === 'none', '未定价条目的 price_src 不是 none');
    t_chk($n['items'][0]['price_src'] === 'quote', '按供应商取价的条目 price_src 不是 quote');

    /* ---- ⑤ 档案回填 ---- */
    t_chk((int)$n['items'][0]['drug_id'] === $made['dict'][0], '有档案的条目未回填 drug_id');
    t_chk(in_array($q4, $n['no_archive'], true), '无档案条目没有进 no_archive 清单');

    /* ---- ⑦ 补建档案 ---- */
    $dry = herb_archive_sync($pdo, true, 0, [$q2]);
    $willHave = false;
    foreach ($dry['will_create'] as $x) if ($x['name'] === $q2) $willHave = true;
    t_chk($willHave, '补建预检没列出报价表有、字典无的饮片');
    t_chk(herb_archive_get($pdo, $q2) === null, '补建预检（dry）却写了库');
    $real = herb_archive_sync($pdo, false, 0, [$q2]);
    $created = in_array($q2, $real['created'], true);
    t_chk($created, '真补建没建出该味档案');
    $arc = herb_archive_get($pdo, $q2);
    t_chk($arc !== null && abs((float)$arc['price'] - 0.44) < 1e-9, '补建的档案价不是最新报价');
    /* 补建时顺带把测试档案收进清理清单：只清本次新建的，不动线上原有档案 */
    if ($created) $made['dict'][] = (int)$arc['id'];

    if ($bad) { echo 'FAIL:' . implode('；', $bad) . "\n"; } else { echo "OK\n"; }
} catch (Throwable $e) {
    echo 'FAIL:' . $e->getMessage() . "\n";
} finally {
    /* 自清理：每条单独 try，清理语句自己抛错不许中断后面所有删除 */
    $del = function (PDO $pdo, string $sql) { try { $pdo->exec($sql); } catch (Throwable $e) { } };
    foreach ($made['herb'] as $id) $del($pdo, "DELETE FROM herb_prices WHERE id=$id");
    foreach ($made['dict'] as $id) $del($pdo, "DELETE FROM drug_dict WHERE id=$id");
}
