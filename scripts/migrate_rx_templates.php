<?php
/* 旧处方模板（rx_templates）迁移到完整模板（opd_templates）。
 *
 * 背景：rx_templates 只存「处方 items」那半截模板，是旧版接诊页（已删的 reception_old_ui.php）
 * 的唯一数据源；新版模板 opd_templates 存完整模板（病历要点+处方+检查+治疗）。旧表里还剩
 * 一条数据，删掉怕丢医生攒过的方子，留着又没有任何入口能用到它——属于「死资产」。
 *
 * 为什么用脚本而不是一条 SQL：这条数据的形态需要人先看一眼再决定——
 *   · 模板名是「1」（占位名，不是给人看的）；
 *   · items 里混着一行空的中药（name 为空），直接搬过去会让医生点开模板看到一个空白行；
 *   · 三味西药的 price 全是 0（没和药品字典挂上），搬过去金额会是 0，需要知道这件事。
 * 所以默认 dry-run：只打印「会怎么搬、搬完长什么样」，不写库；确认无误再加 --apply。
 *
 * 用法：
 *   php scripts/migrate_rx_templates.php            # dry-run（默认，只读）
 *   php scripts/migrate_rx_templates.php --apply    # 实际写入 opd_templates
 * 幂等：已迁移过的行（opd_templates 里存在同名 [迁移] 标记）会跳过，重复执行不会堆重复模板。
 */
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

$apply = in_array('--apply', $argv, true);

$pdo = db();
$rows = $pdo->query('SELECT id, doctor_id, name, items, created_at FROM rx_templates ORDER BY id')->fetchAll();
if (!$rows) { echo "旧模板表为空，无需迁移。\n"; exit(0); }

/* 已迁移清单：按「[迁移] 旧模板#id」标记识别，避免重复写入 */
$done = [];
foreach ($pdo->query("SELECT name FROM opd_templates WHERE name LIKE '[迁移]%'")->fetchAll() as $r) {
    if (preg_match('/旧模板#(\d+)/', (string)$r['name'], $m)) $done[(int)$m[1]] = true;
}

$plan = [];
foreach ($rows as $r) {
    $id = (int)$r['id'];
    $items = json_decode((string)$r['items'], true);
    if (!is_array($items)) $items = [];

    /* 清洗：丢掉空行（name 为空）与数量/单价全无的行——这类行搬进模板只会让医生看到空白 */
    $keep = []; $dropped = 0; $noPrice = 0;
    foreach ($items as $it) {
        $nm = trim((string)($it['name'] ?? ''));
        if ($nm === '') { $dropped++; continue; }
        if ((float)($it['price'] ?? 0) <= 0) $noPrice++;
        $keep[] = $it;
    }

    /* 模板名：占位名（纯数字/空）换成可读名，其余保留原名 */
    $rawName = trim((string)$r['name']);
    $readable = ($rawName === '' || preg_match('/^\d+$/', $rawName)) ? ('旧模板#' . $id) : $rawName;
    $newName = '[迁移] ' . $readable . ' · ' . count($keep) . '味';

    $plan[] = [
        'id' => $id, 'doctor_id' => (int)$r['doctor_id'], 'raw_name' => $rawName,
        'new_name' => $newName, 'items_cnt' => count($items), 'keep_cnt' => count($keep),
        'dropped' => $dropped, 'no_price' => $noPrice,
        'migrated' => isset($done[$id]),
        'json' => json_encode($keep, JSON_UNESCAPED_UNICODE),
    ];
}

echo "== 旧处方模板迁移" . ($apply ? '（写入）' : '（dry-run，不写库）') . " ==\n";
foreach ($plan as $p) {
    printf("rx_templates#%d  医生%d  原名「%s」\n", $p['id'], $p['doctor_id'], $p['raw_name']);
    printf("  → opd_templates 名「%s」\n", $p['new_name']);
    printf("  items 共 %d 行：保留 %d、丢弃空行 %d、单价为 0 的 %d 行\n",
        $p['items_cnt'], $p['keep_cnt'], $p['dropped'], $p['no_price']);
    if ($p['dropped'] > 0) echo "  注意：丢弃的空行是 name 为空的占位行（旧版接诊页会留一行空中药）\n";
    if ($p['no_price'] > 0) echo "  注意：单价为 0 说明没和药品字典挂上，搬过去模板金额仍是 0，需医生重存一次取价\n";
    if ($p['migrated']) echo "  状态：已迁移过，跳过\n";
    echo "\n";
}

if (!$apply) { echo "dry-run 结束。确认无误后执行：php scripts/migrate_rx_templates.php --apply\n"; exit(0); }

$st = $pdo->prepare('INSERT INTO opd_templates (doctor_id, name, category, rx_items, use_cnt)
    VALUES (?, ?, ?, ?, 0)');
$n = 0;
foreach ($plan as $p) {
    if ($p['migrated']) continue;
    $st->execute([$p['doctor_id'], $p['new_name'], '迁移', $p['json']]);
    $n++;
    printf("已写入 opd_templates#%d ← rx_templates#%d\n", (int)$pdo->lastInsertId(), $p['id']);
}
echo "完成：写入 {$n} 条。旧表 rx_templates 保留不动（留作来源凭证），新表按「[迁移]」前缀可追溯。\n";
