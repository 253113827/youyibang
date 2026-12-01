<?php
/* 有医帮 - 审计日志哈希链（唯一实现）
 *
 * 为什么要有这个文件：audit_logs 此前是一张普通表——有人直接 UPDATE 一行改掉摘要、或删掉一行，
 * 谁也看不出来。审计记录是"谁在什么时候改了什么"的唯一凭据，改得动就等于没有凭据。
 * 加了链之后三类篡改都能被查出来：
 *   · 改内容 → 行哈希重算对不上；
 *   · 删中间一行 → 后继的 prev_hash 指向一个不存在的哈希（链接断）；
 *   · 改链接 → prev_hash 与上一条的行哈希不接。
 *
 * 口径与 EMR 病历链一致（lib/emr.php 的 content_hash|prev_hash 做法）：sha256(payload|prevHash)，
 * 首条以种子哈希起链。这里给 payload 加版本前缀 `v1`，日后要改字段口径时不至于让老行全部判错。
 *
 * 并发边界（诚实说明）：取链尾与插入不在同一把锁里（MySQL 5.7 无 ADD COLUMN IF NOT EXISTS 那套
 * 限制不适用于这里，但取尾用 FOR UPDATE 对空表锁不到行）。门诊审计写入频率低且同一请求内串行，
 * 实测未出现分叉；真出现时 audit_chain_check 会把分叉报成"链接断"，不会静默放过。
 */
declare(strict_types=1);

/* 链种子：由 EMR 种子派生，不另立常量——种子只有一个来源，避免两处口径各写一份 */
function audit_seed_hash(): string {
    $base = defined('EMR_SEED') ? (string)EMR_SEED : 'youyibang-audit-genesis';
    return hash('sha256', $base . ':audit-chain');
}

/* 一条审计记录的行哈希。$f 是入库字段数组，$prev 是上一条行哈希（首条传种子）。
 * 字段顺序写死：改顺序等于改口径，会让全部历史行判错，所以这里不接受调用方自己拼。 */
function audit_row_hash(array $f, string $prev): string {
    $payload = implode('|', [
        'v1',
        (string)($f['uid'] ?? 0),
        (string)($f['username'] ?? ''),
        (string)($f['role'] ?? ''),
        (string)($f['action'] ?? ''),
        (string)($f['target_type'] ?? ''),
        (string)($f['target_id'] ?? ''),
        (string)($f['visit_id'] ?? 0),
        (string)($f['patient_id'] ?? 0),
        (string)($f['summary'] ?? ''),
        (string)($f['before_json'] ?? ''),
        (string)($f['after_json'] ?? ''),
        (string)($f['diff_json'] ?? ''),
        (string)($f['ip'] ?? ''),
        (string)($f['created_at'] ?? ''),
    ]);
    return hash('sha256', $payload . '|' . $prev);
}

/* 取链尾：返回 [id, row_hash]。空表返回 [0, 种子]。 */
function audit_chain_tail(PDO $pdo): array {
    $st = $pdo->query('SELECT id, row_hash FROM audit_logs ORDER BY id DESC LIMIT 1');
    $r = $st ? $st->fetch() : null;
    if (!$r) return [0, audit_seed_hash()];
    return [(int)$r['id'], (string)$r['row_hash'] !== '' ? (string)$r['row_hash'] : audit_seed_hash()];
}

/* 链完整性自检。返回：
 *   broken_cnt   链接断（prev_hash 与上一条不接 / 指向不存在的哈希）
 *   tampered_cnt 内容被改（行哈希重算对不上）
 *   trimmed      链头被清理过（首条 prev_hash 指向已不存在的行）——这是合法操作，不算错
 *   empty_hash   没有哈希的行（未回填的历史行）
 *   ok           三项计数全 0 才为真（trimmed 不影响 ok）
 * 说明：允许链头被清理（sec_purge 按留存期删旧日志是正常操作），但只允许"最前面一段"被删；
 * 中间删行会让后继指向不存在的哈希，那是断链。
 */
function audit_chain_check(PDO $pdo, int $limit = 20): array {
    $limit = max(1, $limit);
    $rows = $pdo->query('SELECT id, uid, username, role, action, target_type, target_id, visit_id, patient_id,
        summary, before_json, after_json, diff_json, ip, created_at, prev_hash, row_hash
        FROM audit_logs ORDER BY id')->fetchAll();
    $hashes = [];
    foreach ($rows as $r) $hashes[(string)$r['row_hash']] = true;

    $broken = 0; $tampered = 0; $emptyHash = 0; $trimmed = false;
    $brokenRows = []; $tamperedRows = []; $emptyRows = [];
    $prev = null; $first = true;
    foreach ($rows as $r) {
        $stored = (string)$r['row_hash'];
        $pv = (string)$r['prev_hash'];
        if ($stored === '') {
            $emptyHash++;
            if (count($emptyRows) < $limit) $emptyRows[] = ['id' => (int)$r['id'], 'created_at' => (string)$r['created_at']];
            /* 未回填的行不参与链接判定：把它的哈希当空串继续，避免连带把后面全部判错 */
            $prev = '';
            $first = false;
            continue;
        }
        if ($first) {
            /* 首条：允许指向种子，或指向已删掉的旧行（链头被清理） */
            if ($pv !== audit_seed_hash() && !isset($hashes[$pv])) $trimmed = true;
        } else {
            if ($pv !== $prev) {
                $broken++;
                if (count($brokenRows) < $limit) $brokenRows[] = ['id' => (int)$r['id'], 'expect_prev' => $prev, 'stored_prev' => $pv];
            }
        }
        $calc = audit_row_hash($r, $pv);
        if ($calc !== $stored) {
            $tampered++;
            if (count($tamperedRows) < $limit) $tamperedRows[] = ['id' => (int)$r['id'], 'created_at' => (string)$r['created_at'], 'action' => (string)$r['action']];
        }
        $prev = $stored;
        $first = false;
    }
    return [
        'total' => count($rows),
        'broken_cnt' => $broken, 'broken_rows' => $brokenRows,
        'tampered_cnt' => $tampered, 'tampered_rows' => $tamperedRows,
        'empty_hash' => $emptyHash, 'empty_rows' => $emptyRows,
        'head_trimmed' => $trimmed,
        'ok' => $broken === 0 && $tampered === 0 && $emptyHash === 0,
    ];
}
