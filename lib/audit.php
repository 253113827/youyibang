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

/* ---------------- 行签名（HMAC，密钥不在库里） ----------------
 * 为什么链之外还要签名：哈希链是「自己算自己的」，谁拿到库谁就能改一行、把后面整段重算，
 * 链照样验得过。DBA 或拿到 MySQL 口令的人改库，链拦不住——因为算法和输入都在库里。
 * HMAC 把密钥挪出库（放 open_basedir 内、站点根之外的文件，0600），改行的人不知道密钥，
 * 就算把 row_hash 整段重算，也签不出对得上的 row_sig。这是链之外的一层独立凭据。
 * 诚实边界：密钥文件在服务器上，root 能读——它防的是「改库的人」，不防「拿到 root 的人」。
 * 那层要靠异地副本回执比对（链锚行哈希）与异地留档。 */
function audit_key_path(): string {
    if (defined('AUDIT_KEY_FILE') && (string)AUDIT_KEY_FILE !== '') return (string)AUDIT_KEY_FILE;
    /* 默认放在站点根之外、open_basedir 白名单之内：/www/backup/ 已在白名单里，
     * 单独开一个 yyb_keys 子目录，避免和备份文件的清理/轮转混在一起（备份脚本按 *.sql.gz 清理）。 */
    return '/www/backup/yyb_keys/audit.key';
}

/* 取签名密钥。文件不存在则生成（random_bytes 32 字节，0600）。
 * 取不到就返回空串——签名降级而不是报错：审计写入不能因为密钥问题挡住业务。 */
function audit_key(): string {
    static $cached = null;
    if ($cached !== null) return $cached;
    $path = audit_key_path();
    if (is_file($path)) {
        $k = @file_get_contents($path);
        $cached = ($k === false) ? '' : trim($k);
        if ($cached !== '') return $cached;
    }
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    try { $k = bin2hex(random_bytes(32)); } catch (Throwable $e) { $cached = ''; return $cached; }
    if (@file_put_contents($path, $k) === false) { $cached = ''; return $cached; }
    /* 权限口径：0640 + 属组给 web 进程（www）。0600 只有属主能读——密钥是 root/CLI 建的，
     * 网页进程就读不到，签名会静默降级成"未签名行"（实测踩过：页面上报 130 行签名不符）。
     * 640 让 web 能核验、但不该能改写（写密钥是 CLI 的事）；其他用户一位不给。 */
    @chmod($path, 0640);
    if (function_exists('posix_getgrnam')) {
        $g = @posix_getgrnam('www');
        if ($g && isset($g['gid'])) @chgrp($path, (int)$g['gid']);
    }
    $cached = $k;
    return $cached;
}

/* 密钥指纹（8 位）：只用于判断「密钥有没有被换过」，不泄露密钥本身。
 * 换过密钥 → 老行全部签不出对得上的签名，自检要能说清是换钥而不是被改。 */
function audit_key_fp(): string {
    $k = audit_key();
    return $k === '' ? '' : substr(hash('sha256', $k), 0, 8);
}

/* 一条审计记录的行签名。payload 与行哈希同一份口径（字段顺序写死），再加 prev。 */
function audit_row_sig(array $f, string $prev): string {
    $k = audit_key();
    if ($k === '') return '';
    return hash_hmac('sha256', audit_row_payload($f) . '|' . $prev, $k);
}

/* 签名密钥建档指纹：首次签名时把指纹记下来，日后自检能判断「密钥被换过」。 */
function audit_key_meta_get(PDO $pdo): array {
    try {
        $r = $pdo->query('SELECT key_fp, created_at FROM audit_key_meta WHERE id=1')->fetch();
    } catch (Throwable $e) { return ['key_fp' => '', 'created_at' => '']; }
    return ['key_fp' => (string)($r['key_fp'] ?? ''), 'created_at' => (string)($r['created_at'] ?? '')];
}

function audit_key_meta_set(PDO $pdo, string $fp): void {
    if ($fp === '') return;
    try {
        $pdo->prepare('INSERT INTO audit_key_meta (id, key_fp, created_at) VALUES (1,?,?)
            ON DUPLICATE KEY UPDATE key_fp=VALUES(key_fp)')->execute([$fp, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {}
}

/* 列是否存在：老库在迁移前没有 row_sig 列，写入路径要能在没有该列时不报错地降级
 * （否则 INSERT 抛错 → 审计整行写不进去，比"没有签名"严重得多）。 */
function audit_has_col(PDO $pdo, string $table, string $col): bool {
    static $cache = [];
    $k = $table . '.' . $col;
    if (isset($cache[$k])) return $cache[$k];
    try {
        $st = $pdo->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE ?');
        $st->execute([$col]);
        $cache[$k] = (bool)$st->fetch();
    } catch (Throwable $e) { $cache[$k] = false; }
    return $cache[$k];
}

/* 一条审计记录的规范化 payload。抽出来是为了让行哈希与行签名共用同一份字段顺序——
 * 两处各写一遍字段列表，迟早有一处漏字段，签出来的东西和哈希覆盖的内容就不是同一件事。 */
function audit_row_payload(array $f): string {
    return implode('|', [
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
}

/* 一条审计记录的行哈希。$f 是入库字段数组，$prev 是上一条行哈希（首条传种子）。
 * 字段顺序写死：改顺序等于改口径，会让全部历史行判错，所以这里不接受调用方自己拼。 */
function audit_row_hash(array $f, string $prev): string {
    return hash('sha256', audit_row_payload($f) . '|' . $prev);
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
            /* 签名与哈希同口径：同一份 payload，密钥来自库外文件。
             * 密钥取不到时 row_sig 留空（降级为"未签名行"，自检会报出来，不当成篡改）。 */
            $sig = audit_row_sig($f, $prev);
            $hasSig = audit_has_col($pdo, 'audit_logs', 'row_sig');
            $cols = 'uid, username, role, action, target_type, target_id, visit_id, patient_id, summary, before_json, after_json, diff_json, ip, created_at, prev_hash, row_hash';
            $vals = [
                (int)($f['uid'] ?? 0), (string)($f['username'] ?? ''), (string)($f['role'] ?? ''),
                (string)($f['action'] ?? ''), (string)($f['target_type'] ?? ''), (string)($f['target_id'] ?? ''),
                (int)($f['visit_id'] ?? 0), (int)($f['patient_id'] ?? 0),
                mb_substr((string)($f['summary'] ?? ''), 0, 250),
                ((string)($f['before_json'] ?? '')) !== '' ? (string)$f['before_json'] : null,
                ((string)($f['after_json'] ?? '')) !== '' ? (string)$f['after_json'] : null,
                ((string)($f['diff_json'] ?? '')) !== '' ? (string)$f['diff_json'] : null,
                mb_substr((string)($f['ip'] ?? ''), 0, 45), (string)($f['created_at'] ?? date('Y-m-d H:i:s')),
                $f['prev_hash'], $f['row_hash'],
            ];
            if ($hasSig) { $cols .= ', row_sig'; $vals[] = $sig; }
            $pdo->prepare('INSERT INTO audit_logs (' . $cols . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ')')
                ->execute($vals);
            /* 先把新行 id 取出来：下面 audit_key_meta_set 也会写库（INSERT ... ON DUPLICATE KEY UPDATE），
             * 它会把 lastInsertId 冲掉——实测踩过：锚被写成 last_id=0，自检报「锚未对齐」。
             * 顺序错了不会报错，只会静默降级保护，所以 id 必须在任何其他写库动作之前抓。 */
            $newId = (int)$pdo->lastInsertId();
            /* 首次签名时记下密钥指纹：日后换过密钥，自检能说清是换钥而不是被改 */
            if ($hasSig && $sig !== '') audit_key_meta_set($pdo, audit_key_fp());
            /* 同步链尾锚：哈希链查不出「删掉最后一行」，锚比链尾靠后就能发现 */
            audit_anchor_set($pdo, $newId, $f['row_hash']);
            /* 顺手把锚点写到库外文件（见 audit_anchor_file_write 的说明）。
             * 写失败只降级成「库外锚落后」，不挡业务、不抛错。 */
            audit_anchor_file_write($pdo, 'audit:' . (string)($f['action'] ?? ''));
            return $newId;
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

/* ---------------- 库外锚点（链尾哈希挪出库） ----------------
 * 为什么还要这一层：库内锚（audit_chain_anchor）在同一台机器同一个库里，它防的是
 * 「误删/手滑删行」，防不了「连锚一起改」——谁改了最后几行、把链尾锚顺手改成新链尾，
 * 自检照样通过。异地副本回执能比对，但要等每日拉取，且依赖另一台机器在位。
 *
 * 库外锚点把「链尾到哪一行、哈希是什么」写成一份签名文件，放在站点根之外（默认与签名密钥
 * 同目录 /www/backup/yyb_keys/，0640/0660）。要点：
 *   · 文件带 HMAC 签名（密钥同 audit.key），改文件的人不知道密钥，改完签不出来；
 *   · 文件与库内锚双向比对：只改库 → 库外锚比实际链尾靠后，报「尾部被截」；
 *     只改文件 → 签名不符或与库内锚不一致；
 *     两边都改 → 还得知道密钥才能重签，否则签名不符。**要瞒过去得同时改三处且知道密钥。**
 *   · 每次审计写入后顺手锚定（门诊审计频率低，一次小文件写可接受）；写失败只降级，不挡业务。
 *
 * 诚实边界：文件仍在同一台机器上。它把「改库的人」和「改文件的人」都挡住了，但 root 两个都改
 * 仍然能瞒——那层只能靠异地副本回执（已有）与异地留档。所以这条是「提高篡改成本到要同时改三处」，
 * 不是「不可篡改」。
 */
function audit_anchor_file_path(): string {
    if (defined('AUDIT_ANCHOR_FILE') && (string)AUDIT_ANCHOR_FILE !== '') return (string)AUDIT_ANCHOR_FILE;
    /* 与签名密钥同目录：站点根之外、open_basedir 白名单内，备份轮转不碰这个目录 */
    return '/www/backup/yyb_keys/audit_anchor.json';
}

/* 锚点文件的签名口径：字段顺序写死，改顺序等于改口径 */
function audit_anchor_sig(array $a): string {
    $k = audit_key();
    if ($k === '') return '';
    $payload = implode('|', ['v1', (string)$a['last_id'], (string)$a['last_hash'],
        (string)$a['rows'], (string)$a['ts'], (string)$a['why']]);
    return hash_hmac('sha256', $payload, $k);
}

/* 写锚点文件。返回是否写成（写失败只降级，不影响审计写入本身）。
 * 权限 0660 + 属组 www：网页进程也要能写（审计写入发生在网页请求里），
 * 而密钥文件是 0640（网页只读不改）——两者用途不同，权限不同是对的。 */
function audit_anchor_file_write(PDO $pdo, string $why = ''): bool {
    try {
        [$id, $hash] = audit_chain_tail($pdo);
        $rows = (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
        $a = ['v' => 1, 'last_id' => $id, 'last_hash' => $hash, 'rows' => $rows,
              'ts' => date('Y-m-d H:i:s'), 'why' => mb_substr($why, 0, 80), 'key_fp' => audit_key_fp()];
        $a['sig'] = audit_anchor_sig($a);
        $path = audit_anchor_file_path();
        $dir = dirname($path);
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $json = json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) return false;
        /* 先写临时文件再改名：写到一半被读走会读到半截 JSON */
        $tmp = $path . '.tmp';
        if (@file_put_contents($tmp, $json) === false) return false;
        @chmod($tmp, 0660);
        if (function_exists('posix_getgrnam')) {
            $g = @posix_getgrnam('www');
            if ($g && isset($g['gid'])) @chgrp($tmp, (int)$g['gid']);
        }
        return @rename($tmp, $path);
    } catch (Throwable $e) { return false; }
}

function audit_anchor_file_read(): array {
    $path = audit_anchor_file_path();
    if (!is_file($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') return [];
    $a = json_decode($raw, true);
    return is_array($a) ? $a : [];
}

/* 库外锚点比对。返回：
 *   ok       true 一致 / false 不一致 / null 无法比对（没文件、没签名、落后）
 *   state    ok|no_file|unsigned|sig_bad|file_behind|file_ahead|hash_mismatch|db_behind|db_ahead
 *   msg      人话说明（安全中心直接显示）
 *   file/db/tail  三方各自的值，便于举证
 * 口径：只有「文件在位且签名有效、文件与库内锚、与实际链尾三者完全一致」才判一致。
 * 落后（有写入但没锚定）判"无法比对"而不是"不一致"——那是保护降级，不是被改。 */
function audit_anchor_file_check(PDO $pdo): array {
    $file = audit_anchor_file_read();
    [$tid, $thash] = audit_chain_tail($pdo);
    $db = audit_anchor_get($pdo);
    $tail = ['last_id' => $tid, 'last_hash' => $thash];
    $base = ['file' => $file, 'db' => $db, 'tail' => $tail];

    if (!$file) return ['ok' => null, 'state' => 'no_file', 'msg' => '库外锚点文件不存在（CLI 跑 scripts/audit_anchor.php --write 建立）'] + $base;
    if ((string)($file['sig'] ?? '') === '') return ['ok' => null, 'state' => 'unsigned', 'msg' => '库外锚点文件没有签名（签名密钥取不到，保护降级）'] + $base;
    $expect = audit_anchor_sig($file);
    if ($expect === '' || !hash_equals($expect, (string)$file['sig'])) {
        return ['ok' => false, 'state' => 'sig_bad', 'msg' => '库外锚点签名不符：文件被改过，或签名密钥被换过'] + $base;
    }
    $fid = (int)($file['last_id'] ?? 0); $fhash = (string)($file['last_hash'] ?? '');
    if ($fid > $tid) {
        return ['ok' => false, 'state' => 'file_ahead',
            'msg' => '库外锚点比实际链尾靠后 ' . ($fid - $tid) . ' 行：尾部被截掉了'] + $base;
    }
    if ($fid < $tid) {
        return ['ok' => null, 'state' => 'file_behind',
            'msg' => '库外锚点落后链尾 ' . ($tid - $fid) . ' 行（自上次锚定后有写入，保护降级）'] + $base;
    }
    if ($fhash !== $thash) {
        return ['ok' => false, 'state' => 'hash_mismatch',
            'msg' => '库外锚点与链尾同一行但哈希不一致：这段历史被重算过'] + $base;
    }
    if ((int)$db['last_id'] !== $fid || (string)$db['last_hash'] !== $fhash) {
        return ['ok' => false, 'state' => ((int)$db['last_id'] < $fid ? 'db_behind' : 'db_ahead'),
            'msg' => '库内锚与库外锚不一致（库内锚 ' . (int)$db['last_id'] . ' 行 / 库外 ' . $fid . ' 行）：连锚一起改过'] + $base;
    }
    return ['ok' => true, 'state' => 'ok',
        'msg' => '库外锚点与库内锚、实际链尾三方一致（第 ' . $fid . ' 行，' . (int)($file['rows'] ?? 0) . ' 行记录，锚定于 ' . (string)($file['ts'] ?? '—') . '）'] + $base;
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
    $hasSig = audit_has_col($pdo, 'audit_logs', 'row_sig');
    $rows = $pdo->query('SELECT id, uid, username, role, action, target_type, target_id, visit_id, patient_id,
        summary, before_json, after_json, diff_json, ip, created_at, prev_hash, row_hash'
        . ($hasSig ? ', row_sig' : ", '' AS row_sig") . '
        FROM audit_logs ORDER BY id')->fetchAll();
    $hashes = [];
    foreach ($rows as $r) $hashes[(string)$r['row_hash']] = true;

    $broken = 0; $tampered = 0; $emptyHash = 0; $trimmed = false;
    $sigBad = 0; $sigLegacy = 0; $sigOk = 0;
    $brokenRows = []; $tamperedRows = []; $emptyRows = []; $sigRows = [];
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
        /* 行签名核验：密钥在库外，改行的人算不出来。三种情况分开报——
         * 空签名=签名功能上线前的老行（合法，不当篡改）；签名不符=行被改过或密钥被换；
         * 相符=没问题。签名不符但行哈希全对，说明改的人是"重算了哈希但签不出 HMAC"。 */
        $sig = (string)($r['row_sig'] ?? '');
        if ($sig === '') {
            $sigLegacy++;
        } elseif (audit_row_sig($r, $pv) === $sig) {
            $sigOk++;
        } else {
            $sigBad++;
            if (count($sigRows) < $limit) $sigRows[] = ['id' => (int)$r['id'], 'created_at' => (string)$r['created_at'], 'action' => (string)$r['action']];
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

    /* 换钥识别：签名不符的行占全部已签名行的大头，那更像是密钥被换过（而不是每行都被改）。
     * 换钥不等于篡改，但旧行从此只能靠哈希链与异地回执，得说清楚。 */
    $signedTotal = $sigOk + $sigBad;
    $keySwap = $sigBad > 0 && $signedTotal > 0 && $sigBad === $signedTotal;
    $meta = audit_key_meta_get($pdo);
    $fpNow = audit_key_fp();
    $keyFpMismatch = $meta['key_fp'] !== '' && $fpNow !== '' && $meta['key_fp'] !== $fpNow;

    return [
        'total' => count($rows),
        'broken_cnt' => $broken, 'broken_rows' => $brokenRows,
        'tampered_cnt' => $tampered, 'tampered_rows' => $tamperedRows,
        'empty_hash' => $emptyHash, 'empty_rows' => $emptyRows,
        'head_trimmed' => $trimmed,
        'tail_torn' => $tailTorn,
        'anchor_last_id' => $anchor['last_id'], 'tail_id' => $lastHashId,
        'anchor_stale' => $anchorStale,
        'sig_ok' => $sigOk, 'sig_bad_cnt' => $sigBad, 'sig_bad_rows' => $sigRows,
        'sig_legacy' => $sigLegacy,
        'sig_key' => $fpNow !== '', 'sig_key_fp' => $fpNow, 'sig_key_fp_saved' => $meta['key_fp'],
        'sig_key_swap' => $keySwap || $keyFpMismatch,
        /* 签名不符要让 ok 变 false：只重算哈希不改签名的篡改，链是看不出来的 */
        'ok' => $broken === 0 && $tampered === 0 && $emptyHash === 0 && !$tailTorn && $sigBad === 0,
    ];
}

/* 签名覆盖情况（给安全中心 KPI 用，不做全表核验——那是自检的事）。
 * 返回签名行数/未签名行数/密钥指纹/是否换过钥，用于回答"签名到底生效了没有"。 */
function audit_sig_status(PDO $pdo): array {
    $total = 0; $signed = 0;
    try {
        $total = (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
        if (audit_has_col($pdo, 'audit_logs', 'row_sig')) {
            $signed = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE row_sig<>''")->fetchColumn();
        }
    } catch (Throwable $e) {}
    $fp = audit_key_fp();
    $meta = audit_key_meta_get($pdo);
    return [
        'key' => $fp !== '',
        'key_fp' => $fp,
        'key_fp_saved' => $meta['key_fp'],
        'key_swap' => $meta['key_fp'] !== '' && $fp !== '' && $meta['key_fp'] !== $fp,
        'signed' => $signed,
        'unsigned' => max(0, $total - $signed),
        'total' => $total,
    ];
}
