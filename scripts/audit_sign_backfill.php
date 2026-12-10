<?php
/* 补签审计行签名（存量行）。
 *
 * 背景：行签名是后加的——哈希链是"自己算自己的"，拿到库的人改一行再把后面整段重算，链照样验得过；
 * 签名把密钥挪到库外文件，改行的人算不出 HMAC。列加上之后，存量行的 row_sig 是空的，
 * 自检会把它们当"未签名历史行"报出来（不算篡改，但也没保护）。这个脚本按 id 顺序补签。
 *
 * 口径：与线上写入同一套函数（lib/audit.php 的 audit_row_payload/audit_row_sig）。
 * 签名用的 prev 取库里存的值，不重算链——重算链是 backfill_audit_chain.php 的事，
 * 两件事混在一起做，出问题分不清是谁改坏的。
 *
 * 已签的行一律跳过（不重签）：重签会把"改过行但没改签名"的情况悄悄抹平，那就白防了。
 * 也就是说这个脚本只补空，不修错；真要修错得先查清为什么签不上，再单独处理。
 *
 * 用法：
 *   php scripts/audit_sign_backfill.php            # dry-run（默认，只读）
 *   php scripts/audit_sign_backfill.php --apply    # 实际写入
 * 幂等：复跑时已无空签名行，补 0 条。
 */
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/audit.php';

if (PHP_SAPI !== 'cli') { echo "本脚本只能 CLI 运行\n"; exit(1); }

$apply = in_array('--apply', $argv, true);
$pdo = db();

$key = audit_key();
if ($key === '') {
    echo "取不到签名密钥（" . audit_key_path() . "）：无法补签。先确认该文件可读、或让首次写入自动生成。\n";
    exit(1);
}
echo "签名密钥在位，指纹 " . audit_key_fp() . "（密钥文件 " . audit_key_path() . "）\n";

if (!audit_has_col($pdo, 'audit_logs', 'row_sig')) {
    echo "audit_logs 没有 row_sig 列：先跑 sql/migrate_audit_sig.sql\n";
    exit(1);
}

$total = (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
$unsigned = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE row_sig=''")->fetchColumn();
echo "audit_logs 共 {$total} 行，其中未签名 {$unsigned} 行。\n";

if ($unsigned === 0) {
    audit_key_meta_set($pdo, audit_key_fp());
    echo "无需补签。密钥指纹已登记。\n";
    exit(0);
}

$rows = $pdo->query("SELECT id, uid, username, role, action, target_type, target_id, visit_id, patient_id,
    summary, before_json, after_json, diff_json, ip, created_at, prev_hash
    FROM audit_logs WHERE row_sig='' ORDER BY id")->fetchAll();

if (!$apply) {
    echo "\n[dry-run] 将补签 " . count($rows) . " 行，前 5 行预览：\n";
    foreach (array_slice($rows, 0, 5) as $r) {
        echo sprintf("  id=%d %s %s → row_sig=%s…\n", (int)$r['id'], $r['created_at'], $r['action'],
            substr(audit_row_sig($r, (string)$r['prev_hash']), 0, 16));
    }
    echo "\n确认无误后加 --apply 写入。\n";
    exit(0);
}

$st = $pdo->prepare('UPDATE audit_logs SET row_sig=? WHERE id=?');
$pdo->beginTransaction();
$n = 0;
try {
    foreach ($rows as $r) {
        $st->execute([audit_row_sig($r, (string)$r['prev_hash']), (int)$r['id']]);
        $n++;
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    echo "补签失败，已回滚：" . $e->getMessage() . "\n";
    exit(1);
}
audit_key_meta_set($pdo, audit_key_fp());
echo "已补签 {$n} 行，密钥指纹已登记。\n";

/* 补签后立刻自检，把结果摆出来 */
$c = audit_chain_check($pdo);
echo sprintf("自检：total=%d 断链=%d 篡改=%d 空哈希=%d 签名不符=%d 未签名=%d ok=%s\n",
    $c['total'], $c['broken_cnt'], $c['tampered_cnt'], $c['empty_hash'],
    $c['sig_bad_cnt'], $c['sig_legacy'], $c['ok'] ? 'true' : 'false');
if (!$c['ok']) {
    foreach (array_slice($c['broken_rows'], 0, 5) as $b) echo "  断链 id={$b['id']} expect={$b['expect_prev']} stored={$b['stored_prev']}\n";
    foreach (array_slice($c['tampered_rows'], 0, 5) as $t) echo "  篡改 id={$t['id']} {$t['created_at']} {$t['action']}\n";
    foreach (array_slice($c['sig_bad_rows'], 0, 5) as $s) echo "  签名不符 id={$s['id']} {$s['created_at']} {$s['action']}\n";
    exit(1);
}
