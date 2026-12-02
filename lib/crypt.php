<?php
/* 有医帮 - 业务敏感字段加密（等保「数据保密性」：重要数据存储保密）
 *
 * 缺口在哪：病历正文、诊断这些字段一直是明文入库。库账号口令一旦泄露（或磁盘被拷走），
 * 患者病情全暴露。备份副本已经加密了（异地副本密文化），但"库里的那份"仍是明文——
 * 备份加密只护住了副本，护不住活库。
 *
 * 为什么选病历正文而不是手机号/身份证：手机号被 6 处 SQL 用来做 LIKE 模糊检索
 * （患者检索输入 138 就要出所有 138 开头的号码），加密后 LIKE 直接失效，得额外做盲索引；
 * 病历正文没有任何 SQL 模糊检索（只有按 case_id 取整份），加密不影响任何查询。
 * 先把"没有查询依赖、泄露代价最大"的那部分加密，比为了加密而改造检索更划算。
 *
 * 口径：
 *  - AES-256-GCM（openssl），密钥在库外文件 /www/backup/yyb_keys/data.key，站点根之外、
 *    0640 + 属组 www——web 能加解密、其他用户读不到，库账号更读不到；
 *  - 密文自带版本前缀 enc:v1:，明文照旧（历史行不迁移也能读）——加密是"新写入开始加密"，
 *    存量行用 scripts/crypt_backfill.php 一次性迁；
 *  - 取不到密钥时降级为明文（不挡业务），但状态接口会报出来，不当成"已加密"。
 *
 * 边界（诚实说明）：
 *  - 密钥在服务器上，root 能读；它防的是"拿到库/拿到备份的人"，不防 root；
 *  - 只加密病历正文与病历版本正文，诊断/处方/患者标识仍明文（查询依赖所致）；
 *  - 加密后无法在库里做正文全文检索（当前也没有，所以无影响）。
 */
declare(strict_types=1);

function crypt_key_path(): string {
    if (defined('DATA_KEY_FILE') && (string)DATA_KEY_FILE !== '') return (string)DATA_KEY_FILE;
    return '/www/backup/yyb_keys/data.key';
}

/* 取数据密钥。缺失则生成（0640 + 属组 www，与审计签名密钥同一套口径）。 */
function crypt_key(): string {
    static $cached = null;
    if ($cached !== null) return $cached;
    $path = crypt_key_path();
    if (is_file($path)) {
        $k = @file_get_contents($path);
        $cached = ($k === false) ? '' : trim($k);
        if ($cached !== '') return $cached;
    }
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    try { $k = bin2hex(random_bytes(32)); } catch (Throwable $e) { $cached = ''; return $cached; }
    if (@file_put_contents($path, $k) === false) { $cached = ''; return $cached; }
    @chmod($path, 0640);
    if (function_exists('posix_getgrnam')) {
        $g = @posix_getgrnam('www');
        if ($g && isset($g['gid'])) @chgrp($path, (int)$g['gid']);
    }
    $cached = $k;
    return $cached;
}

function crypt_ready(): bool { return crypt_key() !== ''; }

/* 密钥指纹：只报"哪把钥匙"，不泄露密钥 */
function crypt_key_fp(): string {
    $k = crypt_key();
    return $k === '' ? '' : substr(hash('sha256', $k), 0, 8);
}

/* 是否已是密文（看版本前缀，不解密） */
function crypt_is_enc(string $s): bool { return strncmp($s, 'enc:v1:', 7) === 0; }

/* 加密。空串原样返回（空值加密没有意义，还会让"没填"和"填了空"分不清）。
 * 密钥缺失时返回明文——降级但不假装加密：crypt_ready() 会报 false。 */
function crypt_enc(string $plain): string {
    if ($plain === '') return '';
    if (crypt_is_enc($plain)) return $plain;   /* 已加密的不重复加密（幂等，回填脚本可反复跑） */
    $k = crypt_key();
    if ($k === '') return $plain;
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false) return $plain;          /* 加密失败不丢数据：宁可明文，不可丢 */
    return 'enc:v1:' . base64_encode($iv . $tag . $ct);
}

/* 解密。非密文原样返回（历史明文行照旧可读）；密钥不对/数据损坏返回 null，
 * 由调用方决定怎么报——不能把"解不开"悄悄当成空串，那会让病历看起来被清空了。 */
function crypt_dec(string $stored): ?string {
    if ($stored === '' || !crypt_is_enc($stored)) return $stored;
    $k = crypt_key();
    if ($k === '') return null;
    $raw = base64_decode(substr($stored, 7), true);
    if ($raw === false || strlen($raw) < 28) return null;
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ct = substr($raw, 28);
    $plain = openssl_decrypt($ct, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

/* 读侧兜底：解不开时返回占位提示而不是空串——页面上"病历空了"比"病历解不开"更容易误导人。 */
function crypt_dec_or(string $stored, string $fallback = '［密文无法解密］'): string {
    $p = crypt_dec($stored);
    return $p === null ? $fallback : $p;
}

/* 加密状态（给安全中心 KPI 用）：密钥在位与否、已加密/仍明文的行数。
 * 行数用前缀计数，不解密——只想知道"覆盖面"，不想为此扫全表解密。 */
function crypt_status(PDO $pdo): array {
    $enc = 0; $plain = 0;
    try {
        $enc = (int)$pdo->query("SELECT COUNT(*) FROM records WHERE content_md LIKE 'enc:v1:%'")->fetchColumn();
        $plain = (int)$pdo->query("SELECT COUNT(*) FROM records WHERE content_md<>'' AND content_md NOT LIKE 'enc:v1:%'")->fetchColumn();
        $enc += (int)$pdo->query("SELECT COUNT(*) FROM emr_records WHERE content_md LIKE 'enc:v1:%'")->fetchColumn();
        $plain += (int)$pdo->query("SELECT COUNT(*) FROM emr_records WHERE content_md<>'' AND content_md NOT LIKE 'enc:v1:%'")->fetchColumn();
    } catch (Throwable $e) {}
    /* 门诊病历自由文本列（主诉/现病史/过敏史/体格检查/诊断/医嘱）的覆盖面。
     * 单列出来是因为"正文加密了、诊断还明摆着"这种半拉子状态最容易被当成已完成——
     * 一个数字（正文）看着全绿，另一个数字（临床文本）还是满屏明文。 */
    $clEnc = 0; $clPlain = 0;
    try {
        foreach (['chief_complaint', 'present_illness', 'allergy_history', 'physical_exam', 'diagnosis', 'notes'] as $c) {
            $clEnc += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c LIKE 'enc:v1:%'")->fetchColumn();
            $clPlain += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c<>'' AND $c NOT LIKE 'enc:v1:%'")->fetchColumn();
        }
    } catch (Throwable $e) {}
    /* 门诊病历结构化列（望诊/检查/治疗/四诊勾选/牙位图）的覆盖面。单列出来是因为这五列
     * 是"望诊结果、做了什么检查、哪颗牙坏了"，同样是病情；只看六列文本会以为病历全锁了。 */
    $cjEnc = 0; $cjPlain = 0;
    try {
        foreach (['inspection', 'auxiliary_exam', 'treatments', 'tcm_checklist', 'dental_chart'] as $c) {
            $cjEnc += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c LIKE 'enc:v1:%'")->fetchColumn();
            $cjPlain += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c IS NOT NULL AND $c<>'' AND $c NOT LIKE 'enc:v1:%'")->fetchColumn();
        }
    } catch (Throwable $e) {}
    /* 处方明细：'开了什么药'本身就泄露病情（抗抑郁药/抗病毒药/降糖药），
     * 拿到库的人不用看病历、看一张处方就知道这个人大概怎么了。单列出来是因为
     * 它和病历是同一件事的两面，只加密病历不加密处方，等于锁了诊断单、把药袋敞着。 */
    $rxEnc = 0; $rxPlain = 0;
    try {
        $rxEnc = (int)$pdo->query("SELECT COUNT(*) FROM prescriptions WHERE items LIKE 'enc:v1:%'")->fetchColumn();
        $rxPlain = (int)$pdo->query("SELECT COUNT(*) FROM prescriptions WHERE items IS NOT NULL AND items<>'' AND items NOT LIKE 'enc:v1:%'")->fetchColumn();
    } catch (Throwable $e) {}
    /* 手机号（主档）：库里最明摆着的患者标识。单列出来是因为它和临床文本是两种风险——
     * 病历泄露病情，号码泄露"这个人是谁、怎么联系"，后者对患者更直观。 */
    $phEnc = 0; $phPlain = 0; $phIdx = 0;
    try {
        $phEnc = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE phone LIKE 'enc:v1:%'")->fetchColumn();
        $phPlain = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE phone<>'' AND phone NOT LIKE 'enc:v1:%'")->fetchColumn();
        $phIdx = (int)$pdo->query("SELECT COUNT(*) FROM phone_idx")->fetchColumn();
    } catch (Throwable $e) {}
    /* 姓名与证件号（主档）：号码加密之后，库里最明摆着的患者标识就是这两列。
     * 姓名 + 诊断 = 这个人得了什么病；身份证号里有出生日期、性别、户籍地。
     * 口径见 lib/name.php（这一层不 require 它，避免与 name.php 的 require 成环，
     * 所以这里直接按密文前缀数行——和 phone 那段同一种写法）。 */
    $nmEnc = 0; $nmPlain = 0; $nmIdx = 0;
    $idEnc = 0; $idPlain = 0; $idIdx = 0; $idPresent = 0;
    try {
        $nmEnc = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE name LIKE 'enc:v1:%'")->fetchColumn();
        $nmPlain = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE name<>'' AND name NOT LIKE 'enc:v1:%'")->fetchColumn();
        $nmIdx = (int)$pdo->query("SELECT COUNT(*) FROM name_idx")->fetchColumn();
        $idEnc = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE id_card LIKE 'enc:v1:%'")->fetchColumn();
        $idPlain = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE id_card<>'' AND id_card NOT LIKE 'enc:v1:%'")->fetchColumn();
        $idIdx = (int)$pdo->query("SELECT COUNT(*) FROM id_idx")->fetchColumn();
        $idPresent = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE id_h<>''")->fetchColumn();
    } catch (Throwable $e) {}
    return ['key' => crypt_ready(), 'key_fp' => crypt_key_fp(), 'encrypted' => $enc, 'plain' => $plain,
        'clin_encrypted' => $clEnc, 'clin_plain' => $clPlain,
        'clin_json_encrypted' => $cjEnc, 'clin_json_plain' => $cjPlain,
        'rx_encrypted' => $rxEnc, 'rx_plain' => $rxPlain,
        'phone_encrypted' => $phEnc, 'phone_plain' => $phPlain, 'phone_index' => $phIdx,
        'name_encrypted' => $nmEnc, 'name_plain' => $nmPlain, 'name_index' => $nmIdx,
        'id_encrypted' => $idEnc, 'id_plain' => $idPlain, 'id_index' => $idIdx, 'id_present' => $idPresent];
}
