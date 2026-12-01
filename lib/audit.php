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

/* 落一行审计（唯一写入实现）：取链尾、算行哈希、插入、同步锚，全部串行。
 * 为什么抽到这里：链口径（字段顺序、版本前缀、锚同步）一旦有两份写法，就会出现
 * "页面写的行能验过、脚本写的行验不过"——实测踩过：CLI 清理脚本原先自己拼 INSERT，
 * 结果 prev_hash/row_hash 留空，链上多出两条空哈希行。写入路径只留这一处。
 * 调用方只负责把字段数组拼好（uid/username/role 由调用方决定：页面取会话，CLI 写 cli/system）。
 * 返回新行 id（失败返回 0，不抛——审计失败不该挡住业务）。 */
function audit_log_insert(PDO $pdo, array $f): int {
    try {
        /* 取链尾与插入必须串行，否则并发请求会取到同一个链尾，后一条 prev_hash 与上一条行哈希不接，
         * 自检里就成了"假断链"。这里用 MySQL 用户级锁而不是事务：调用方已有 10 处自带事务，
         * 再开事务会直接抛错；GET_LOCK 与事务互不干扰，拿不到锁就等 3 秒。 */
        $locked = false;
        try { $locked = ((int)$pdo->query("SELECT GET_LOCK('audit_chain_write',3)")->fetchColumn()) === 1; } catch (Throwable $e) {}
        try {
            [, $prev] = audit_chain_tail($pdo);
            $f['prev_hash'] = $prev;
            $f['row_hash'] = audit_row_hash($f, $prev);
            $pdo->prepare('INSERT INTO audit_logs (uid, username, role, action, target_type, target_id, visit_id, patient_id, summary, before_json, after_json, diff_json, ip, created_at, prev_hash, row_hash)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    (int)($f['uid'] ?? 0), (string)($f['username'] ?? ''), (string)($f['role'] ?? ''),
                    (string)($f['action'] ?? ''), (string)($f['target_type'] ?? ''), (string)($f['target_id'] ?? ''),
                    (int)($f['visit_id'] ?? 0), (int)($f['patient_id'] ?? 0),
                    mb_substr((string)($f['summary'] ?? ''), 0, 250),
                    ((string)($f['before_json'] ?? '')) !== '' ? (string)$f['before_json'] : null,
                    ((string)($f['after_json'] ?? '')) !== '' ? (string)$f['after_json'] : null,
                    ((string)($f['diff_json'] ?? '')) !== '' ? (string)$f['diff_json'] : null,
                    mb_substr((string)($f['ip'] ?? ''), 0, 45), (string)($f['created_at'] ?? date('Y-m-d H:i:s')),
                    $f['prev_hash'], $f['row_hash'],
                ]);
            /* 同步链尾锚：哈希链查不出「删掉最后一行」，锚比链尾靠后就能发现 */
            audit_anchor_set($pdo, (int)$pdo->lastInsertId(), $f['row_hash']);
            return (int)$pdo->lastInsertId();
        } finally {
            if ($locked) { try { $pdo->query("SELECT RELEASE_LOCK('audit_chain_write')"); } catch (Throwable $e) {} }
        }
    } catch (Throwable $e) {
        return 0;
    }
}

/* 链尾锚：记录「最后一次写入到哪」。哈希链只能让后继行指认前驱行，删掉最后一行没有任何
 * 后继行指认它，链尾前移后自检照样通过——这是链式结构的固有限制。锚就是补这个洞：
 * 写入时同步更新锚，自检时拿锚和实际链尾比对，锚比链尾更靠后就说明尾巴被截掉了。
 * 诚实说明：锚也在库里（同一台机器），它防的是「误删/手滑删行」，防不了「连锚一起改」，
 * 后者要靠异地备份比对。 */
function audit_anchor_get(PDO $pdo): array {
    $r = $pdo->query('SELECT last_id, last_hash FROM audit_chain_anchor WHERE id=1')->fetch();
    return ['last_id' => (int)($r['last_id'] ?? 0), 'last_hash' => (string)($r['last_hash'] ?? '')];
}

function audit_anchor_set(PDO $pdo, int $lastId, string $lastHash): void {
    $pdo->prepare('INSERT INTO audit_chain_anchor (id, last_id, last_hash, updated_at) VALUES (1,?,?,?)
        ON DUPLICATE KEY UPDATE last_id=VALUES(last_id), last_hash=VALUES(last_hash), updated_at=VALUES(updated_at)')
        ->execute([$lastId, $lastHash, date('Y-m-d H:i:s')]);
}

/* 把锚对齐到当前链尾。只在初始化/回填时用，写入路径不许调它（写入路径自己知道新行 id）。 */
function audit_anchor_sync(PDO $pdo): array {
    [$id, $hash] = audit_chain_tail($pdo);
    if ($id === 0) { audit_anchor_set($pdo, 0, ''); return ['last_id' => 0, 'last_hash' => '']; }
    audit_anchor_set($pdo, $id, $hash);
    return ['last_id' => $id, 'last_hash' => $hash];
}

/* 链完整性自检。返回：
 *   broken_cnt   链接断（prev_hash 与上一条不接 / 指向不存在的哈希）
 *   tampered_cnt 内容被改（行哈希重算对不上）
 *   trimmed      链头被清理过（首条 prev_hash 指向已不存在的行）——这是合法操作，不算错
 *   empty_hash   没有哈希的行（未回填的历史行）
 *   tail_torn    尾部被截断（锚比实际链尾更靠后）——链本身看不出来，靠链尾锚发现
 *   anchor_stale 锚未对齐（锚为 0 或落后于链尾）——保护降级，不算错但要报
 *   ok           断链/篡改/空哈希/尾部截断四项全 0 才为真（trimmed 不影响 ok）
 * 说明：允许链头被清理（sec_purge 按留存期删旧日志是正常操作），但只允许"最前面一段"被删；
 * 中间删行会让后继指向不存在的哈希，那是断链；尾部删行没有后继指认，靠锚发现。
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
    $prev = null; $first = true; $lastHashId = 0;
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
        $lastHashId = (int)$r['id'];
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
    /* 尾部截断：锚比实际链尾更靠后，说明最后一段被删掉了——这一段没有任何后继行能指认它，
     * 光看链是看不出来的。锚未对齐（锚为 0 或落后于链尾）报 anchor_stale：不一定是被删，
     * 更可能是写入路径漏更新锚（保护降级），所以不算 ok=false，但要报出来。 */
    $anchor = audit_anchor_get($pdo);
    $tailTorn = $anchor['last_id'] > $lastHashId;
    $anchorStale = !$tailTorn && $anchor['last_id'] !== $lastHashId;

    return [
        'total' => count($rows),
        'broken_cnt' => $broken, 'broken_rows' => $brokenRows,
        'tampered_cnt' => $tampered, 'tampered_rows' => $tamperedRows,
        'empty_hash' => $emptyHash, 'empty_rows' => $emptyRows,
        'head_trimmed' => $trimmed,
        'tail_torn' => $tailTorn,
        'anchor_last_id' => $anchor['last_id'], 'tail_id' => $lastHashId,
        'anchor_stale' => $anchorStale,
        'ok' => $broken === 0 && $tampered === 0 && $emptyHash === 0 && !$tailTorn,
    ];
}
