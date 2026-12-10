<?php
/* 有医帮 · 患者简拼回填（一次性脚本，可重复运行）
 * 用途：为存量患者生成 py_abbr，支撑拼音简拼搜索（lcx → 李晨曦）。
 * 运行：php scripts/backfill_pinyin.php
 * 口径：只写 py_abbr，不动其他字段；空姓名跳过；已是正确值的不重复写（幂等）。
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/pinyin.php';

$pdo = db();
$total = 0; $changed = 0; $skipped = 0;
$st = $pdo->query("SELECT id, name, py_abbr FROM patients ORDER BY id");
$upd = $pdo->prepare("UPDATE patients SET py_abbr=? WHERE id=?");
foreach ($st->fetchAll() as $r) {
    $total++;
    $name = trim((string)$r['name']);
    if ($name === '') { $skipped++; continue; }
    $abbr = py_abbr($name);
    if ($abbr === '') { $skipped++; continue; }
    if ((string)($r['py_abbr'] ?? '') === $abbr) continue;
    $upd->execute([$abbr, (int)$r['id']]);
    $changed++;
}
echo "total={$total} changed={$changed} skipped={$skipped}\n";
