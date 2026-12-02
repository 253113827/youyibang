<?php
/* 有医帮 · 姓名与身份证盲索引（AES-256-GCM 字段加密 + HMAC 盲索引）
 *
 * 为什么这两列必须加密：病历、处方、手机号都加密之后，库里最明摆着的患者标识就是**姓名**和
 * **身份证号**。姓名 + 诊断 = 这个人得了什么病——拿到库的人不用看病历，扫一眼 patients 表
 * 就知道"张某某，糖尿病"。身份证更直接：号里有出生日期、性别、户籍地，还能做三要素比对。
 *
 * 难点不在加密，在**加密之后那些 SQL 全失效**，而失效是不报错的：
 *  - `name LIKE '%kw%'` 模糊检索（患者列表、接诊页搜索、会员、保险对账）→ 一条都命中不了；
 *  - `GROUP BY id_card HAVING COUNT(*)>1`（重复建档检测）→ AES-GCM 每次加密的 IV 不同，
 *    同一号码的密文不一样，分组直接把同一个人拆成 N 个；
 *  - `id_card<>''`（"有没有身份证"）→ 密文永远非空，判断恒真；
 *  - `ORDER BY name` → 按密文排，顺序等于随机；
 *  - `WHERE name=?`（三要素比对、按号找档）→ 等值比较永远不等。
 * 所以这一层同时给三样东西：加密本体、**子串盲索引**（撑模糊检索）、**整值盲索引**
 * （撑等值/分组/判空）。口径与 lib/phone.php 一致：密钥由数据密钥派生并域分离
 * （`name-bidx-v1` / `id-bidx-v1`），一个域被攻破不牵连另一个。
 *
 * 代价（诚实说明）：盲索引会泄露"哪些患者共用同一段字符/同一段号码"，不泄露原文；
 * 索引是明文表，拿到库的人能按索引做等值/子串匹配，但反推不出姓名本身。
 * 姓名索引把每个 1~6 字子串都记一行（396 份档案约 2400 行），换来"输入任意片段都能命中"；
 * 身份证索引记 4~18 位数字子串（每份约 120 行）。4 位以下的身份证片段走退化路径（全表解密过滤），
 * 档案量级在千以内，代价几毫秒——好过为了短串把索引撑大一倍。
 *
 * 与手机号那层的另一个共同点：**写回必须显式加密**。取数层（lib/fetch_decrypt.php）白名单
 * 里加了 name/id_card，读出来是明文，谁把明文直接 UPDATE 回去，库里就留一条明文。
 */

require_once __DIR__ . '/crypt.php';

/* 归一化：去掉所有空白（含全角空格）——"李 晨 曦"与"李晨曦"必须索引到同一个值，
 * 否则同一个人输两次名字就查不到对方。 */
function name_norm(string $s): string {
    $s = preg_replace('/[\s\x{3000}]+/u', '', $s);
    return $s === null ? '' : $s;
}

/* 身份证归一化：只留数字与 X（末位可能是 X），统一大写。
 * 不校验校验位——校验是业务层的事，这里只负责"同一个号归一成同一个串"。 */
function id_norm(string $s): string {
    $s = preg_replace('/[^0-9Xx]/', '', $s);
    return $s === null ? '' : strtoupper($s);
}

function name_bidx_key(): string {
    static $cached = null;
    if ($cached !== null) return $cached;
    $k = crypt_key();
    $cached = $k === '' ? '' : hash('sha256', 'name-bidx-v1|' . $k, true);
    return $cached;
}

function id_bidx_key(): string {
    static $cached = null;
    if ($cached !== null) return $cached;
    $k = crypt_key();
    $cached = $k === '' ? '' : hash('sha256', 'id-bidx-v1|' . $k, true);
    return $cached;
}

/* 整值盲索引（等值、分组、判空）。空值返回空串——"没填"在索引里也一致，
 * 这样 `id_h<>''` 才能当作"有没有身份证"来用（密文永远非空，不能拿它判）。 */
function name_h(string $plain): string {
    $v = name_norm($plain);
    if ($v === '') return '';
    $k = name_bidx_key();
    if ($k === '') return '';
    return substr(hash_hmac('sha256', 'h|' . $v, $k), 0, 32);
}

function id_h(string $plain): string {
    $v = id_norm($plain);
    if ($v === '') return '';
    $k = id_bidx_key();
    if ($k === '') return '';
    return substr(hash_hmac('sha256', 'h|' . $v, $k), 0, 32);
}

/* 姓名子串索引：1~6 字的所有子串（含单字）。
 * 单字也要索引——中文检索经常只输一个姓（"李"），不索引单字就等于"输一个字查不到人"。 */
function name_sub_hashes(string $name): array {
    $k = name_bidx_key();
    $v = name_norm($name);
    if ($k === '' || $v === '') return [];
    $chars = preg_split('//u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $n = count($chars);
    if ($n > 6) $n = 6;                 // 名字超过 6 字（少数民族名）只索引前 6 字，避免索引膨胀
    $out = [];
    for ($len = 1; $len <= $n; $len++) {
        for ($i = 0; $i + $len <= $n; $i++) {
            $sub = implode('', array_slice($chars, $i, $len));
            $out[substr(hash_hmac('sha256', 's|' . $sub, $k), 0, 32)] = $len;
        }
    }
    return $out;
}

/* 身份证子串索引：4~18 位数字子串。短于 4 位的查询走退化路径（见 id_search_ids）。 */
function id_sub_hashes(string $idc): array {
    $k = id_bidx_key();
    $d = id_norm($idc);
    if ($k === '' || strlen($d) < 4) return [];
    $out = [];
    $n = strlen($d);
    for ($len = 4; $len <= $n; $len++) {
        for ($i = 0; $i + $len <= $n; $i++) {
            $out[substr(hash_hmac('sha256', 's|' . substr($d, $i, $len), $k), 0, 32)] = $len;
        }
    }
    return $out;
}

/* 加密本体。空串原样返回（与 crypt_enc 口径一致），保证"没填"不被加密成一段密文。 */
function name_enc(string $plain): string {
    $v = name_norm($plain);
    return $v === '' ? '' : crypt_enc($v);
}

function id_enc(string $plain): string {
    $v = id_norm($plain);
    return $v === '' ? '' : crypt_enc($v);
}

/* 读侧解密：解不开给占位文字而不是空串——"姓名空了"比"姓名解不开"更误导人
 * （空姓名会让页面显示成一格空白，看起来像数据丢了）。 */
function name_dec(?string $stored): string {
    if ($stored === null || $stored === '') return '';
    return crypt_dec_or($stored, '［姓名密文无法解密］');
}

function id_dec(?string $stored): string {
    if ($stored === null || $stored === '') return '';
    return crypt_dec_or($stored, '［证件号密文无法解密］');
}

/* 写入字段包：密文与盲索引必须同一次写入（分两次写会出现"名字改了、索引还是旧名"的错位，
 * 检索按旧名命中，看起来像"改不了"）。 */
function name_fields(string $plain): array {
    return ['name' => name_enc($plain), 'name_h' => name_h($plain)];
}

function id_fields(string $plain): array {
    return ['id_card' => id_enc($plain), 'id_h' => id_h($plain)];
}

/* 重建某患者的姓名子串索引（先删后插：改名、或从空名变成有名字，旧索引必须清掉）。 */
function name_index_sync(PDO $pdo, int $pid, string $plain): int {
    if ($pid <= 0) return 0;
    $pdo->prepare('DELETE FROM name_idx WHERE patient_id=?')->execute([$pid]);
    $rows = name_sub_hashes($plain);
    if (!$rows) return 0;
    $st = $pdo->prepare('INSERT IGNORE INTO name_idx (idx_hash, patient_id, len) VALUES (?,?,?)');
    $n = 0;
    foreach ($rows as $h => $len) { $st->execute([$h, $pid, (int)$len]); $n++; }
    return $n;
}

function id_index_sync(PDO $pdo, int $pid, string $plain): int {
    if ($pid <= 0) return 0;
    $pdo->prepare('DELETE FROM id_idx WHERE patient_id=?')->execute([$pid]);
    $rows = id_sub_hashes($plain);
    if (!$rows) return 0;
    $st = $pdo->prepare('INSERT IGNORE INTO id_idx (idx_hash, patient_id, len) VALUES (?,?,?)');
    $n = 0;
    foreach ($rows as $h => $len) { $st->execute([$h, $pid, (int)$len]); $n++; }
    return $n;
}

/* 姓名检索：查询串 → 患者 id 清单。返回 null = 姓名这一路不参与匹配（空串）；
 * 返回空数组 = 有串但谁都不命中。两者不能混，混了就会把"没输"当成"零结果"。
 * 超过 6 字的查询走退化路径（索引只索引 1~6 字子串）。 */
function name_search_ids(PDO $pdo, string $kw): ?array {
    $v = name_norm($kw);
    if ($v === '') return null;
    $k = name_bidx_key();
    $chars = preg_split('//u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $n = count($chars);
    if ($k !== '' && $n <= 6) {
        $h = substr(hash_hmac('sha256', 's|' . $v, $k), 0, 32);
        $st = $pdo->prepare('SELECT DISTINCT patient_id FROM name_idx WHERE idx_hash=?');
        $st->execute([$h]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    /* 退化路径：超长串，或索引不可用（无密钥）——全表解密过滤。 */
    $out = [];
    foreach ($pdo->query("SELECT id, name FROM patients")->fetchAll() as $r) {
        if ($v !== '' && str_contains(name_norm(name_dec((string)$r['name'])), $v)) $out[] = (int)$r['id'];
    }
    return $out;
}

/* 身份证检索：同构。3 位以下（或索引不可用）走退化路径。 */
function id_search_ids(PDO $pdo, string $kw): ?array {
    $d = id_norm($kw);
    if ($d === '') return null;
    $k = id_bidx_key();
    $n = strlen($d);
    if ($k !== '' && $n >= 4 && $n <= 18) {
        $h = substr(hash_hmac('sha256', 's|' . $d, $k), 0, 32);
        $st = $pdo->prepare('SELECT DISTINCT patient_id FROM id_idx WHERE idx_hash=?');
        $st->execute([$h]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    $out = [];
    foreach ($pdo->query("SELECT id, id_card FROM patients WHERE id_h<>''")->fetchAll() as $r) {
        if ($d !== '' && str_contains(id_norm(id_dec((string)$r['id_card'])), $d)) $out[] = (int)$r['id'];
    }
    return $out;
}

/* 按证件号找患者（等值）：三要素比对、微信登录对档、重复建档合并共用这一处。
 * 加密之后 `WHERE id_card=?` 一条都命中不了，所以必须走 id_h。 */
function id_lookup_id(PDO $pdo, string $idc, bool $withDeleted = false): int {
    $h = id_h($idc);
    if ($h === '') return 0;
    $sql = 'SELECT id FROM patients WHERE id_h=?';
    if (!$withDeleted) $sql .= ' AND is_deleted=0';
    $sql .= ' ORDER BY id LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute([$h]);
    return (int)$st->fetchColumn();
}

/* 按姓名找患者（等值）：姓名 + 手机号/证件号对档时用。 */
function name_lookup_ids(PDO $pdo, string $name, bool $withDeleted = false): array {
    $h = name_h($name);
    if ($h === '') return [];
    $sql = 'SELECT id FROM patients WHERE name_h=?';
    if (!$withDeleted) $sql .= ' AND is_deleted=0';
    $sql .= ' ORDER BY id';
    $st = $pdo->prepare($sql);
    $st->execute([$h]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/* 覆盖面与查重统计。全部按盲索引算——按密文 GROUP BY 会把同一个人算成 N 个不同的人。 */
function name_stats(PDO $pdo): array {
    $q = function (string $sql) use ($pdo): int {
        try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
    };
    return [
        'encrypted'   => $q("SELECT COUNT(*) FROM patients WHERE name LIKE 'enc:v1:%'"),
        'plain'       => $q("SELECT COUNT(*) FROM patients WHERE name<>'' AND name NOT LIKE 'enc:v1:%'"),
        'no_index'    => $q("SELECT COUNT(*) FROM patients WHERE name<>'' AND (name_h='' OR name_h IS NULL)"),
        'index_rows'  => $q("SELECT COUNT(*) FROM name_idx"),
        'id_encrypted'=> $q("SELECT COUNT(*) FROM patients WHERE id_card LIKE 'enc:v1:%'"),
        'id_plain'    => $q("SELECT COUNT(*) FROM patients WHERE id_card<>'' AND id_card NOT LIKE 'enc:v1:%'"),
        'id_no_index' => $q("SELECT COUNT(*) FROM patients WHERE id_card<>'' AND (id_h='' OR id_h IS NULL)"),
        'id_index_rows'=> $q("SELECT COUNT(*) FROM id_idx"),
        'id_present'  => $q("SELECT COUNT(*) FROM patients WHERE id_h<>''"),
        /* 同名不同人（正常）与同号多人（可疑）——同号多人必须看得见 */
        'name_shared' => $q("SELECT COUNT(*) FROM (SELECT name_h FROM patients WHERE name_h<>'' GROUP BY name_h HAVING COUNT(*)>1) t"),
        'id_shared'   => $q("SELECT COUNT(*) FROM (SELECT id_h FROM patients WHERE id_h<>'' GROUP BY id_h HAVING COUNT(*)>1) t"),
    ];
}

/* 自检：加密了但索引缺失/索引指向已删患者（迁移中断、绕过 *_fields 手写 SQL 的后遗症）。
 * 只报数不修——修法在 scripts/name_backfill.php，跑一次即可。 */
function name_check(PDO $pdo): array {
    $s = name_stats($pdo);
    $stale = 0; $staleId = 0;
    try {
        $stale = (int)$pdo->query("SELECT COUNT(DISTINCT i.patient_id) FROM name_idx i
            LEFT JOIN patients p ON p.id=i.patient_id WHERE p.id IS NULL OR p.name_h=''")->fetchColumn();
        $staleId = (int)$pdo->query("SELECT COUNT(DISTINCT i.patient_id) FROM id_idx i
            LEFT JOIN patients p ON p.id=i.patient_id WHERE p.id IS NULL OR p.id_h=''")->fetchColumn();
    } catch (Throwable $e) {}
    return ['stats' => $s, 'stale_pids' => $stale, 'stale_id_pids' => $staleId,
        'ok' => $s['plain'] === 0 && $s['no_index'] === 0 && $stale === 0
                && $s['id_plain'] === 0 && $s['id_no_index'] === 0 && $staleId === 0];
}
