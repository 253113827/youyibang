<?php
/* 回填审计日志哈希链（存量行）。
 *
 * 背景：audit_logs 加了 prev_hash/row_hash 两列之后，历史行这两列是空的。空哈希行不参与链接判定
 * （audit_chain_check 里把空行当「未回填」跳过，不连带把后面的行判错），但空行本身查不出有没有被改过。
 * 这个脚本按 id 顺序把存量行逐条补上链，补完 audit_chain_check 才能 ok=true。
 *
 * 为什么用脚本而不是一条 SQL：行哈希是 15 个字段定序拼出来的 sha256，且每行依赖上一行结果，
 * 只能一行一行算；SQL 里没有现成的 sha256(concat) 串链写法（能写但不可读）。
 *
 * 口径：与线上写入完全同一套函数（lib/audit.php 的 audit_seed_hash/audit_row_hash），
 * 不另写一份，否则回填出来的链和以后新增的行接不上。
 *
 * 已带哈希的行一律跳过（不重算）：重算会改变它的 row_hash，让后继行的 prev_hash 全部失效。
 * 也就是说这个脚本只补空，不修错；真要修错得整段重算，那是另一件事，不在这里悄悄做。
 *
 * 用法：
 *   php scripts/backfill_audit_chain.php            # dry-run（默认，只读，只报会补多少行）
 *   php scripts/backfill_audit_chain.php --apply    # 实际写入
 * 幂等：复跑时已无空哈希行，补 0 条。
 */
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/audit.php';

$apply = in_array('--apply', $argv, true);
$pdo = db();

$total = (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
$empty = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE row_hash=''")->fetchColumn();

echo "audit_logs 共 {$total} 行，其中无哈希 {$empty} 行。\n";
if ($empty === 0) {
    /* 无空行也要对齐链尾锚：锚是「尾部截断」的唯一探测手段，不对齐等于没装 */
    $a = audit_anchor_sync($pdo);
    echo "无需回填。链尾锚已对齐：last_id={$a['last_id']}\n";
    exit(0);
}

/* 从链尾起算：已有哈希的最后一行为起点；全空则从种子起链。 */
[, $prev] = audit_chain_tail($pdo);
$tailId = (int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM audit_logs WHERE row_hash<>''")->fetchColumn();
echo "起点：id>{$tailId}，prev=" . substr($prev, 0, 16) . "…\n";

$rows = $pdo->query("SELECT id, uid, username, role, action, target_type, target_id, visit_id, patient_id,
    summary, before_json, after_json, diff_json, ip, created_at
    FROM audit_logs WHERE id > {$tailId} ORDER BY id")->fetchAll();

if (!$apply) {
    echo "\n[dry-run] 将补 " . count($rows) . " 行，前 5 行预览：\n";
    foreach (array_slice($rows, 0, 5) as $r) {
        $h = audit_row_hash($r, $prev);
        echo sprintf("  id=%d %s %s → row_hash=%s…\n", (int)$r['id'], $r['created_at'], $r['action'], substr($h, 0, 16));
        $prev = $h;
    }
    echo "\n确认无误后加 --apply 写入。\n";
    exit(0);
}

$st = $pdo->prepare('UPDATE audit_logs SET prev_hash=?, row_hash=? WHERE id=?');
$pdo->beginTransaction();
$n = 0;
try {
    foreach ($rows as $r) {
        $h = audit_row_hash($r, $prev);
        $st->execute([$prev, $h, (int)$r['id']]);
        $prev = $h;
        $n++;
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    echo "回填失败，已回滚：" . $e->getMessage() . "\n";
    exit(1);
}
echo "已回填 {$n} 行。\n";
$a = audit_anchor_sync($pdo);
echo "链尾锚已对齐：last_id={$a['last_id']}\n";

/* 回填后立刻自检，把结果摆出来，不用另外跑一次 */
$c = audit_chain_check($pdo);
echo sprintf("自检：total=%d 断链=%d 篡改=%d 空哈希=%d 链头被清理=%s ok=%s\n",
    $c['total'], $c['broken_cnt'], $c['tampered_cnt'], $c['empty_hash'],
    $c['head_trimmed'] ? '是' : '否', $c['ok'] ? 'true' : 'false');
if (!$c['ok']) {
    foreach (array_slice($c['broken_rows'], 0, 5) as $b) echo "  断链 id={$b['id']} expect={$b['expect_prev']} stored={$b['stored_prev']}\n";
    foreach (array_slice($c['tampered_rows'], 0, 5) as $t) echo "  篡改 id={$t['id']} {$t['created_at']} {$t['action']}\n";
    exit(1);
}
