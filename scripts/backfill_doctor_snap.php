<?php
/* 回填就诊记录的医生姓名快照（一次性，幂等）。
 * 为什么不用 SQL 回填：内置管理员不在 users 表（uid=1 是历史默认接诊人），SQL 的 JOIN 拿不到它，
 * 实测 3256 条历史就诊全是 uid=1，JOIN 回填一行都没填上。口径必须与 lib/labels.php 一致
 * （真名→账号名→ADMIN_USER 常量兜底→留空），所以回填只能走 PHP 那份实现，不能另写一份 SQL。
 * 用法：php scripts/backfill_doctor_snap.php [--dry]
 * 只补空值，不覆盖已有快照——复跑不会把已经冻结的名字改掉。 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/labels.php';

$dry = in_array('--dry', $argv, true);
$pdo = db();
$rows = $pdo->query("SELECT id, doctor_id FROM visits WHERE doctor_name_snap='' ORDER BY id")->fetchAll();
if (!$rows) { echo "无待回填记录\n"; exit(0); }
$up = $pdo->prepare('UPDATE visits SET doctor_name_snap=? WHERE id=? AND doctor_name_snap=\'\'');
$filled = 0; $blank = 0; $byDoc = [];
foreach ($rows as $r) {
    $name = labels_doctor_now($pdo, (int)$r['doctor_id']);
    if ($name === '') { $blank++; continue; }
    if (!$dry) $up->execute([$name, (int)$r['id']]);
    $filled++;
    $byDoc[$name] = ($byDoc[$name] ?? 0) + 1;
}
echo ($dry ? '[dry] ' : '') . "待回填 " . count($rows) . " 条：已填 {$filled}，取不到名字留空 {$blank}\n";
foreach ($byDoc as $n => $c) echo "  {$n}: {$c}\n";
if ($blank > 0) echo "  留空的记录打印时会回退实时解析（补了真名仍能正确显示）\n";
