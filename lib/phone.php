<?php
/* 有医帮 - 手机号库内加密与盲索引（等保「存储保密」：手机号不能明摆着）
 *
 * 缺口在哪：病历自由文本加密之后，库里最明摆着的就是手机号——396 份档案里有 393 个号码，
 * 加上预约、营销名单、快递收件电话，库账号一旦泄露（或磁盘被拷走），患者是谁、怎么联系，
 * 一眼看全。上一轮之所以跳过手机号，是因为它被 6 处 SQL 拿去做 LIKE 模糊检索
 * （患者检索输入 138 就要出所有 138 开头的号码），加密后 LIKE 直接失效。
 *
 * 怎么解决"加密了还要能模糊搜"：
 *  - 手机号本体走 AES-256-GCM（与病历同一套密钥体系，见 lib/crypt.php）入库；
 *  - 另建盲索引表 phone_idx：对号码的每个 3~11 位数字子串算 HMAC-SHA256（密钥由数据密钥
 *    派生，域分离串 phone-bidx-v1），存 idx_hash/patient_id/len。检索"138"时算 HMAC("138")
 *    去查索引，等价于原来的 phone LIKE '%138%'——前缀、尾号、中间段全都能搜；
 *  - 等值场景（导入查重、微信登录、预约对档）用 patients.phone_h（整号 HMAC 列）直接比；
 *  - 1~2 位数字（"13"）几乎人人命中，索引里存这么短的串是白占空间，退化为全表解密过滤
 *    （396 份档案的量级，几毫秒）。
 *
 * 泄露面（诚实说明）：索引只泄露"哪些患者共用同一段数字"，不泄露号码本身；拿到库但拿不到
 * 密钥的人，能算出某串数字的 HMAC 才能反查（3 位子串只有 1000 种可能，等于没泄露什么）。
 *
 * 边界：
 *  - 密钥在服务器上，root 能读——防的是"拿到库/拿到备份的人"，不防 root；
 *  - 盲索引只覆盖 3~11 位数字串，超长（带国家码 8613800138000）走全表解密；
 *  - 预约表/营销名单/快递收件电话仍是明文副本（业务过程表，不是主档，见 docs/architecture.md）；
 *  - 号码里没有数字（"未登记"）→ phone_h 为空，等值查重不参与，索引也不建行。
 */
declare(strict_types=1);
require_once __DIR__ . '/crypt.php';
require_once __DIR__ . '/name.php'; /* 本文件 phone_lookup_id() 带姓名查档时要拼 name_h（加密后 name=? 永不命中）。
                                     * phone.php 不依赖 name.php 反向，单向引用不成环。 */

/* 号码归一：只留数字。带空格/横线/括号的写法统一成同一串，否则同一号码会被当成两个。 */
function phone_norm(string $s): string {
    return preg_replace('/\D+/', '', $s) ?? '';
}

/* 盲索引密钥：由数据密钥派生，域分离——同一把数据密钥不会让"手机号索引"和"字段加密"
 * 共用同一份密钥材料（一个被攻破不牵连另一个）。 */
function phone_bidx_key(): string {
    static $cached = null;
    if ($cached !== null) return $cached;
    $k = crypt_key();
    $cached = $k === '' ? '' : hash('sha256', 'phone-bidx-v1|' . $k, true);
    return $cached;
}

/* 整号盲索引（等值/查重）。空号返回空串——让"没填"在索引里也一致。 */
function phone_h(string $plain): string {
    $d = phone_norm($plain);
    if ($d === '') return '';
    $k = phone_bidx_key();
    if ($k === '') return '';
    return substr(hash_hmac('sha256', 'h|' . $d, $k), 0, 32);
}

/* 子串盲索引：号码的每个 3~11 位数字子串 → hash => len。
 * 一个 11 位号码产 45 行（396 个号码约 1.7 万行），够小；换来"输入任意 3 位以上片段都能命中"，
 * 与原来的 LIKE '%kw%' 语义等价。 */
function phone_sub_hashes(string $digits): array {
    $k = phone_bidx_key();
    if ($k === '' || strlen($digits) < 3) return [];
    $out = [];
    $n = strlen($digits);
    for ($len = 3; $len <= $n; $len++) {
        for ($i = 0; $i + $len <= $n; $i++) {
            $out[substr(hash_hmac('sha256', 's|' . substr($digits, $i, $len), $k), 0, 32)] = $len;
        }
    }
    return $out;
}

/* 号码加密（空串原样，与 crypt_enc 口径一致）。 */
function phone_enc(string $plain): string { return crypt_enc($plain); }

/* 号码解密读侧：解不开时给占位而不是空串——"电话空了"比"电话解不开"更误导人。 */
function phone_dec(?string $stored): string {
    if ($stored === null || $stored === '') return '';
    return crypt_dec_or($stored);
}

/* 写入字段包：手机号本体与盲索引必须同一次写入（分两次写会出现"号码加密了、索引还是旧号"
 * 的错位，检索按旧号命中，看起来像"改不了"）。 */
function phone_fields(string $plain): array {
    return ['phone' => phone_enc($plain), 'phone_h' => phone_h($plain)];
}

/* 重建某患者的子串索引（先删后插：号码改了、或从空号变成有号，旧索引必须清掉）。 */
function phone_index_sync(PDO $pdo, int $pid, string $plain): int {
    if ($pid <= 0) return 0;
    $pdo->prepare('DELETE FROM phone_idx WHERE patient_id=?')->execute([$pid]);
    $rows = phone_sub_hashes(phone_norm($plain));
    if (!$rows) return 0;
    $st = $pdo->prepare('INSERT IGNORE INTO phone_idx (idx_hash, patient_id, len) VALUES (?,?,?)');
    $n = 0;
    foreach ($rows as $h => $len) { $st->execute([$h, $pid, (int)$len]); $n++; }
    return $n;
}

/* 检索：查询串 → 患者 id 清单。返回 null 表示"电话这一路不参与匹配"（串里没有数字）。
 * 返回空数组表示"有数字但谁都不命中"——两者不能混，混了就会把"没输数字"当成"零结果"。 */
function phone_search_ids(PDO $pdo, string $kw): ?array {
    $d = phone_norm($kw);
    if ($d === '') return null;
    $k = phone_bidx_key();
    $n = strlen($d);
    if ($k !== '' && $n >= 3 && $n <= 11) {
        $h = substr(hash_hmac('sha256', 's|' . $d, $k), 0, 32);
        $st = $pdo->prepare('SELECT DISTINCT patient_id FROM phone_idx WHERE idx_hash=?');
        $st->execute([$h]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    /* 退化路径：1~2 位数字，或超长串（带国家码），或索引不可用（无密钥）。
     * 全表解密过滤——档案量级在千以内，代价几毫秒，好过为了短串把索引撑大一倍。 */
    $out = [];
    foreach ($pdo->query("SELECT id, phone FROM patients WHERE phone<>''")->fetchAll() as $r) {
        if (str_contains(phone_norm(phone_dec((string)$r['phone'])), $d)) $out[] = (int)$r['id'];
    }
    return $out;
}

/* 按号码找患者（等值）：导入查重、微信登录、预约对档共用这一处，
 * 避免每个调用方各写一条 `WHERE phone=?`——加密之后那种写法一条都命中不了。 */
function phone_lookup_id(PDO $pdo, string $phone, string $name = '', bool $withDeleted = false): int {
    $h = phone_h($phone);
    if ($h === '') return 0;
    $sql = 'SELECT id FROM patients WHERE phone_h=?';
    $args = [$h];
    if (!$withDeleted) $sql .= ' AND is_deleted=0';
    if ($name !== '') { $sql .= ' AND name_h=?'; $args[] = name_h($name); } /* 姓名加密后 name=? 永不命中，走盲索引 */
    $sql .= ' ORDER BY id LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return (int)$st->fetchColumn();
}

/* 覆盖面与查重统计（患者页"共 N 份档案、M 个手机号、其中 K 个号下挂了不止一个姓名"用）。
 * 全部按 phone_h 算——按密文 GROUP BY 会把同一号码算成 N 个不同号码。 */
function phone_stats(PDO $pdo): array {
    $q = function (string $sql) use ($pdo): int {
        try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
    };
    return [
        'phones'       => $q("SELECT COUNT(DISTINCT phone_h) FROM patients WHERE is_deleted=0 AND phone_h<>''"),
        'shared_phone' => $q("SELECT COUNT(*) FROM (SELECT phone_h FROM patients WHERE is_deleted=0 AND phone_h<>'' GROUP BY phone_h HAVING COUNT(DISTINCT name_h)>1) t"), /* 按姓名盲索引算：姓名加密后 COUNT(DISTINCT name) 会把同一个人算成不同人 */
        'encrypted'    => $q("SELECT COUNT(*) FROM patients WHERE phone LIKE 'enc:v1:%'"),
        'plain'        => $q("SELECT COUNT(*) FROM patients WHERE phone<>'' AND phone NOT LIKE 'enc:v1:%'"),
        'no_index'     => $q("SELECT COUNT(*) FROM patients WHERE phone<>'' AND (phone_h='' OR phone_h IS NULL)"),
        'index_rows'   => $q("SELECT COUNT(*) FROM phone_idx"),
    ];
}

/* 自检：号码加密了但索引缺失/索引对不上号（迁移中断、绕过 phone_fields 手写 SQL 的后遗症）。
 * 只报数不修——修法在 scripts/phone_backfill.php，跑一次即可。 */
function phone_check(PDO $pdo): array {
    $s = phone_stats($pdo);
    $stale = 0;
    try {
        /* 索引里有、但对应患者已无号码（号码被清空后没清索引） */
        $stale = (int)$pdo->query("SELECT COUNT(DISTINCT i.patient_id) FROM phone_idx i
            LEFT JOIN patients p ON p.id=i.patient_id WHERE p.id IS NULL OR p.phone=''")->fetchColumn();
    } catch (Throwable $e) {}
    return ['stats' => $s, 'stale_pids' => $stale,
        'ok' => $s['plain'] === 0 && $s['no_index'] === 0 && $stale === 0];
}
