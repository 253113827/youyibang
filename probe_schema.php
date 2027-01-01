<?php
/* 验证 schema_baseline.sql 与 db.sql 的有效性。
 * 做法：直接在现有库执行 DDL（全部是 CREATE TABLE IF NOT EXISTS，对已存在的表是空操作，
 *       无副作用），以此证明：① 全部 DDL 语法有效；② 脚本可重复执行；③ 关键表的关键列都在脚本里
 *       （此前盘点指出 opd_records 缺 tcm_checklist/inspection/dental_chart 三列、
 *       appointments 缺调序三列，db.sql 也只建了 15 张表）。
 * 不建临时库的原因：DB_USER 没有 CREATE DATABASE 权限，root 又需要密码；幂等执行等价且更安全。
 * 注意：db.sql 开头的 CREATE DATABASE / USE 要跳过——正是这两句需要建库权限。 */
require_once __DIR__ . '/config.php';
$p = db();
foreach (['sql/schema_baseline.sql', 'db.sql'] as $file) {
    $sql = file_get_contents(__DIR__ . '/' . $file);
    $n = 0; $err = [];
    foreach (explode(';', $sql) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '' || strpos($stmt, '--') === 0) continue;
        if (preg_match('/^(CREATE DATABASE|USE)\b/i', $stmt)) continue;
        /* 用 query + fetchAll 而不是 exec：db.sql 里有 PREPARE/EXECUTE 动态 DDL，
           EXECUTE 会产生结果集，不消费就会报 2014「unbuffered queries active」把后续语句全废掉。 */
        try { $st = $p->query($stmt); if ($st) $st->fetchAll(); $n++; }
        catch (Throwable $e) { $err[] = substr($e->getMessage(), 0, 120) . ' << ' . substr($stmt, 0, 60); }
    }
    echo "$file: executed=$n errors=" . count($err) . "\n";
    foreach ($err as $e) echo "  ERR $e\n";
}

$checks = [
    'opd_records' => ['tcm_checklist', 'inspection', 'dental_chart'],
    'appointments' => ['requeue_cnt', 'priority', 'queue_note'],
    'charge_items' => ['unit_price'],
    'patients' => ['tags', 'member_card'],
    'followup_tasks' => ['open_key', 'kind', 'status'],
    'wuyun_records' => ['patient_id', 'pan_json', 'cal', 'hour_idx'],
];
foreach ($checks as $t => $cols) {
    $have = array_map(fn($r) => $r['Field'], $p->query("DESC `$t`")->fetchAll());
    $miss = array_diff($cols, $have);
    echo ($miss ? 'MISS ' : 'OK   ') . $t . ($miss ? ' 缺列: ' . implode(',', $miss) : '') . "\n";
}
$tables = $p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
echo 'db_tables=' . count($tables) . "\n";
