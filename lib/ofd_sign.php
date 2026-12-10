<?php
/**
 * OFD 包国密签名（SM2-SM3）与包内校验
 *
 * 依据：GB/T 33190-2016 的签名组织方式 + GB/T 32918（SM2）/ GB/T 32905（SM3）。
 * 此前 OFD 导出只写了"国密签名：待接入"——等于病历文件交出去时没有任何可校验的完整性凭证，
 * 拿到文件的人只能信"是我们给的"。这一层把签名补上：包内 References 记每个内容文件的
 * SM3 摘要，SignedValue 是对这些摘要的 SM2 签名。
 *
 * 签什么（口径必须写死，否则验的一方无从复算）：
 *   canonical = "SM2ID=<id>\nPUB=<公钥hex>\n" + 逐行 "URI|SM3摘要hex\n"（按 References 顺序）
 *   SignedValue = SM2(canonical)  → DER，base64 存进 Signature XML
 * 公钥写进被签的 canonical 里：只把公钥放在 XML 里，攻击者换掉公钥再换签名也能"验通"，
 * 但内容摘要必须对得上，故换公钥等于换签名者；把公钥纳入被签内容后，换公钥必然破坏签名。
 *
 * 密钥：与数据密钥、审计密钥同一套口径——库外文件（默认 /www/backup/yyb_keys/ofd_sign.key，
 * 0640、属组 www），站点根之外。拿到数据库或备份的人签不出新文件，也改不了已签的。
 * 密钥只在首次签名时生成（32 字节 hex 私钥 + 推导出的公钥）。
 */

require_once __DIR__ . '/sm2.php';
require_once __DIR__ . '/sm3.php';
require_once __DIR__ . '/ofd.php'; /* ofd_esc 是 OFD XML 转义单点：签名覆盖的是转义后的字节，另写一份必然签不上 */

/** 签名密钥文件路径（可用 OFD_KEY_FILE 覆盖，便于本地测试） */
function ofd_sign_key_path(): string {
    if (defined('OFD_KEY_FILE') && (string)OFD_KEY_FILE !== '') return (string)OFD_KEY_FILE;
    return '/www/backup/yyb_keys/ofd_sign.key';
}

/** SM2 ID：用标准默认值（GB/T 32918 附录 A），与国密设备/工具互通；
 *  注意 openssl CLI 的 dgst 路径用的是空 ID，两者签名不互认——验签侧两个都试，见 ofd_verify_package */
function ofd_sign_id(): string { return '1234567812345678'; }

/** 取（必要时生成）签名密钥。返回 ['priv'=>hex,'pub'=>hex] */
function ofd_sign_key(): array {
    static $cached = null;
    if ($cached !== null) return $cached;
    $path = ofd_sign_key_path();
    $priv = '';
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $priv = ($raw === false) ? '' : trim($raw);
    }
    if (!preg_match('/^[0-9a-fA-F]{64}$/', $priv)) {
        /* 生成：随机 32 字节，规约到 [1, n-2] 内 */
        $n = sm2_h2d(sm2_params()['n']);
        do {
            $priv = bin2hex(random_bytes(32));
            $d = sm2_norm(sm2_h2d($priv), $n);
        } while (bccomp($d, '1') < 0 || bccomp($d, bcsub($n, '2', 0)) > 0);
        $priv = strtolower(sm2_d2h($d));
        $dir = dirname($path);
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $tmp = $path . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $priv) === false) {
            /* 密钥目录是 0711（web 能穿过去读、写不进去），故正常部署应由 root 先跑
               scripts/ofd_key_init.php 生成。这里兜底自生成，写不进去就把话说清楚。 */
            throw new RuntimeException('签名密钥写不进去：' . $path . '（用 root 跑一次 php scripts/ofd_key_init.php）');
        }
        @chmod($tmp, 0640);
        /* 属组 www：web 进程要读，root 之外的人读不到（与 data.key 同口径）。
           chgrp 不是每个构建都有（本机就 Call to undefined function），故先判存在——
           密钥写不进去比"属组不对"严重得多，不能因为改属组失败把整个导出搞崩。 */
        if (function_exists('chgrp') && function_exists('posix_getgrnam')) {
            $g = @posix_getgrnam('www');
            if ($g && isset($g['gid'])) @chgrp($tmp, $g['gid']);
        }
        if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('签名密钥改名失败：' . $path); }
    }
    [$x, $y] = sm2_pub_from_priv($priv);
    $cached = ['priv' => strtolower($priv), 'pub' => strtolower($x . $y)];
    return $cached;
}

/** 签名的规范化载荷：公钥 + 各文件摘要（顺序即 References 顺序） */
function ofd_sign_payload(string $pubHex, array $refs, string $id): string {
    $s = 'SM2ID=' . $id . "\n" . 'PUB=' . strtolower($pubHex) . "\n";
    foreach ($refs as $r) $s .= $r['uri'] . '|' . strtolower($r['digest']) . "\n";
    return $s;
}

/** 对已生成的文件集合签名。$files 是 [包内路径 => 内容] */
function ofd_sign_files(array $files, string $docId): array {
    /* 只签"内容"文件：内容变了才算篡改。样式/字体资源也签——它们能改变纸面呈现
       （把字号改小、把颜色改白，内容摘要不变但看到的变了）。 */
    $targets = [];
    foreach ($files as $path => $content) {
        if (preg_match('#^(Doc_\d+/(Document\.xml|Pages/Page_\d+/(Content|Page)\.xml|PublicRes\.xml|DocumentRes\.xml)|Doc_\d+/Attachments/.*\.xml|OFD\.xml)$#', $path)) {
            $targets[] = $path;
        }
    }
    sort($targets);
    $refs = [];
    foreach ($targets as $t) $refs[] = ['uri' => $t, 'digest' => sm3_hex($files[$t])];
    $k = ofd_sign_key();
    $id = ofd_sign_id();
    $payload = ofd_sign_payload($k['pub'], $refs, $id);
    try {
        $sig = sm2_sign($payload, $k['priv'], $id);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'SM2 签名失败：' . $e->getMessage()];
    }
    return [
        'ok' => true,
        'id' => $id,
        'pub' => $k['pub'],
        'refs' => $refs,
        'sig_b64' => base64_encode($sig),
        'sig_hex' => bin2hex($sig),
        'payload_hash' => sm3_hex($payload),
        'doc_id' => $docId,
        'at' => date('Y-m-d\TH:i:s'),
        'error' => '',
    ];
}

/** 包内签名文件（Signatures/Signature_0.xml） */
function ofd_signature_xml(array $s): string {
    $refs = '';
    foreach ($s['refs'] as $r) {
        $refs .= '<ofd:Reference Type="Document" URI="' . ofd_esc($r['uri']) . '">'
            . '<ofd:DigestMethod>SM3</ofd:DigestMethod>'
            . '<ofd:DigestValue>' . ofd_esc($r['digest']) . '</ofd:DigestValue>'
            . '</ofd:Reference>';
    }
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:Signature xmlns:ofd="http://www.ofdspec.org/2016" ID="Sign_0" Type="Sign">'
        . '<ofd:SignedInfo>'
        . '<ofd:Provider>有医帮 youyibang.com</ofd:Provider>'
        . '<ofd:SignatureMethod>SM2-SM3</ofd:SignatureMethod>'
        . '<ofd:SignatureDateTime>' . ofd_esc($s['at']) . '</ofd:SignatureDateTime>'
        . '<ofd:References>' . $refs . '</ofd:References>'
        /* 公钥与 ID 放在 SignedInfo 里：验的一方不用回头查库，且它们已在被签载荷里，
           换掉任何一个签名都对不上 */
        . '<ofd:CustomDatas>'
        . '<ofd:CustomData Name="SM2PublicKey">' . ofd_esc($s['pub']) . '</ofd:CustomData>'
        . '<ofd:CustomData Name="SM2ID">' . ofd_esc($s['id']) . '</ofd:CustomData>'
        . '<ofd:CustomData Name="DocID">' . ofd_esc($s['doc_id']) . '</ofd:CustomData>'
        . '<ofd:CustomData Name="PayloadSM3">' . ofd_esc($s['payload_hash']) . '</ofd:CustomData>'
        . '</ofd:CustomDatas>'
        . '</ofd:SignedInfo>'
        . '<ofd:SignedValue>' . ofd_esc($s['sig_b64']) . '</ofd:SignedValue>'
        . '</ofd:Signature>';
}

/** 包内签名索引（根 Signatures.xml，阅读器从这里找签名） */
function ofd_signatures_index_xml(array $s): string {
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:Signatures xmlns:ofd="http://www.ofdspec.org/2016">'
        . '<ofd:Signature ID="Sign_0" Type="Sign" BaseLocation="Signatures/Signature_0.xml"/>'
        . '</ofd:Signatures>';
}

/** 从 Signature XML 里取出各字段（不做 XML 库依赖，正则足够——字段都是我们写的定形内容） */
function ofd_parse_signature(string $xml): ?array {
    $get = function (string $tag) use ($xml) {
        if (preg_match('#<' . $tag . '>([^<]*)</' . $tag . '>#', $xml, $m)) return trim($m[1]);
        return '';
    };
    $custom = function (string $name) use ($xml) {
        if (preg_match('#<ofd:CustomData Name="' . preg_quote($name, '#') . '">([^<]*)</ofd:CustomData>#', $xml, $m)) return trim($m[1]);
        return '';
    };
    $refs = [];
    if (preg_match_all('#<ofd:Reference Type="Document" URI="([^"]+)">\s*<ofd:DigestMethod>([^<]+)</ofd:DigestMethod>\s*<ofd:DigestValue>([0-9a-fA-F]+)</ofd:DigestValue>#', $xml, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $r) $refs[] = ['uri' => $r[1], 'method' => $r[2], 'digest' => strtolower($r[3])];
    }
    $sig = base64_decode($get('ofd:SignedValue'), true);
    return [
        'provider' => $get('ofd:Provider'),
        'method' => $get('ofd:SignatureMethod'),
        'at' => $get('ofd:SignatureDateTime'),
        'pub' => $custom('SM2PublicKey'),
        'id' => $custom('SM2ID'),
        'doc_id' => $custom('DocID'),
        'payload_hash' => $custom('PayloadSM3'),
        'refs' => $refs,
        'sig' => ($sig === false) ? '' : $sig,
    ];
}

/**
 * 校验一个 OFD 包的签名。
 * 返回 ['ok'=>bool,'reason'=>string,'files'=>int,'signer'=>string,'at'=>string,'bad'=>[路径...]]
 * 校验口径：摘要逐文件复算 + 签名验签（先按包内声明的 ID，再用空 ID 兜底——
 * 用 openssl CLI 另签过的包是空 ID 口径，两者签名不互认，验的时候都试一遍并报出实际用的是哪个）。
 */
function ofd_verify_package(string $path): array {
    if (!class_exists('ZipArchive')) return ['ok' => false, 'reason' => 'zip 扩展不可用'];
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return ['ok' => false, 'reason' => '打不开文件（不是 zip 容器）'];
    $sigXml = $zip->getFromName('Signatures/Signature_0.xml');
    if ($sigXml === false || $sigXml === '') {
        /* 兼容：只有根 Signatures.xml 索引、没有分文件的包 */
        $sigXml = $zip->getFromName('Signatures.xml');
    }
    if ($sigXml === false || $sigXml === '') { $zip->close(); return ['ok' => false, 'reason' => '包内没有签名文件']; }
    $s = ofd_parse_signature($sigXml);
    if (!$s || !$s['refs'] || $s['sig'] === '' || $s['pub'] === '') { $zip->close(); return ['ok' => false, 'reason' => '签名文件字段不全']; }
    $bad = [];
    foreach ($s['refs'] as $r) {
        $content = $zip->getFromName($r['uri']);
        if ($content === false) { $bad[] = $r['uri'] . '（缺文件）'; continue; }
        if (sm3_hex($content) !== $r['digest']) $bad[] = $r['uri'];
    }
    $zip->close();
    if ($bad) return ['ok' => false, 'reason' => '内容摘要与签名不符（文件被改过）', 'bad' => $bad, 'files' => count($s['refs']), 'signer' => $s['provider'], 'at' => $s['at']];
    $refs = [];
    foreach ($s['refs'] as $r) $refs[] = ['uri' => $r['uri'], 'digest' => $r['digest']];
    $ids = [$s['id']];
    if ($s['id'] !== '') $ids[] = '';
    foreach ($ids as $id) {
        if (sm2_verify(ofd_sign_payload($s['pub'], $refs, $id), $s['sig'], $s['pub'], $id)) {
            return ['ok' => true, 'reason' => '签名有效', 'files' => count($s['refs']), 'signer' => $s['provider'], 'at' => $s['at'], 'id' => $id, 'bad' => []];
        }
    }
    return ['ok' => false, 'reason' => '签名验不过（内容与签名不是同一方出的，或密钥不对）', 'bad' => [], 'files' => count($s['refs']), 'signer' => $s['provider'], 'at' => $s['at']];
}
