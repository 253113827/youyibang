<?php
/**
 * SM2 数字签名（GB/T 32918.2-2016）纯 PHP 实现
 *
 * 为什么自己写：PHP 的 openssl_sign 对 SM2 键直接失败（实测返回 false、签名长度 0），
 * 而 OpenSSL 的 SM2 签名要求带 SM2 ID 预处理（ZA），PHP 的 openssl_sign 没有暴露这个入口。
 * 走 CLI（openssl dgst -sm3 -sign）虽然能用，但把签名绑在了"机器上装了 openssl 命令"上，
 * 而且每次导出都要 fork 一个进程。故用 bcmath 自己实现，并用 openssl CLI 交叉验证——
 * 我们签的能被 openssl 验通、openssl 签的能被我们验通，才算对。
 *
 * 范围：签名与验签、公钥推导、DER 编解码。不做加密/密钥交换（OFD 签名只用签名）。
 * 默认 ID 取 "1234567812345678"（GB/T 32918 附录 A 的默认值，也是 OpenSSL 的默认值），
 * 与 openssl CLI 交叉验证时两边必须用同一个 ID，否则签名对不上。
 *
 * 依赖：bcmath（服务器与本地都有）。不依赖 gmp、不依赖 openssl 扩展。
 */

/* sm2p256v1 曲线参数（GB/T 32918.5） */
function sm2_params(): array {
    static $p = null;
    if ($p !== null) return $p;
    $p = [
        'p'  => 'FFFFFFFEFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF00000000FFFFFFFFFFFFFFFF',
        'a'  => 'FFFFFFFEFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF00000000FFFFFFFFFFFFFFFC',
        'b'  => '28E9FA9E9D9F5E344D5A9E4BCF6509A7F39789F515AB8F92DDBCBD414D940E93',
        'n'  => 'FFFFFFFEFFFFFFFFFFFFFFFFFFFFFFFF7203DF6B21C6052B53BBF40939D54123',
        'gx' => '32C4AE2C1F1981195F9904466A39C9948FE30BBFF2660BE1715A4589334C74C7',
        'gy' => 'BC3736A2F4F6779C59BDCEE36B692153D0A9877CC62A474002DF32E52139F0A0',
    ];
    return $p;
}

/* ---------- 大数工具（hex ↔ 十进制，bcmath 上做模运算） ---------- */

function sm2_h2d(string $hex): string {
    $hex = preg_replace('/^0x/i', '', trim($hex));
    if ($hex === '' || !preg_match('/^[0-9a-fA-F]+$/', $hex)) return '0';
    if (strlen($hex) % 2) $hex = '0' . $hex;
    $d = '0';
    for ($i = 0; $i < strlen($hex); $i += 2) {
        $d = bcadd(bcmul($d, '256', 0), (string)hexdec(substr($hex, $i, 2)), 0);
    }
    return $d;
}

function sm2_d2h(string $dec, int $bytes = 32): string {
    $dec = trim($dec);
    if ($dec === '' || bccomp($dec, '0') <= 0) return str_repeat('0', $bytes * 2);
    $h = '';
    while (bccomp($dec, '0') > 0) {
        $r = (int)bcmod($dec, '256');
        $h = str_pad(dechex($r), 2, '0', STR_PAD_LEFT) . $h;
        $dec = bcdiv($dec, '256', 0);
    }
    if (strlen($h) < $bytes * 2) $h = str_pad($h, $bytes * 2, '0', STR_PAD_LEFT);
    return $h;
}

/** 模运算归一（bcmod 对负数返回负值，必须补正） */
function sm2_norm(string $a, string $m): string {
    $r = bcmod($a, $m);
    if (bccomp($r, '0') < 0) $r = bcadd($r, $m, 0);
    return $r;
}
function sm2_mulmod(string $a, string $b, string $m): string { return sm2_norm(bcmul($a, $b, 0), $m); }
function sm2_addmod(string $a, string $b, string $m): string { return sm2_norm(bcadd($a, $b, 0), $m); }
function sm2_submod(string $a, string $b, string $m): string { return sm2_norm(bcsub($a, $b, 0), $m); }
/** 模逆：p 与 n 都是素数，费马小定理直接给 a^(m-2) mod m */
function sm2_invmod(string $a, string $m): string {
    $a = sm2_norm($a, $m);
    if (bccomp($a, '0') === 0) throw new RuntimeException('模逆的输入是 0');
    return bcpowmod($a, bcsub($m, '2', 0), $m);
}

/* ---------- 椭圆曲线点运算（Jacobian 坐标，a = p-3） ---------- */

function sm2_pt_inf(): array { return ['inf' => true]; }
function sm2_pt_is_inf(array $p): bool { return isset($p['inf']); }

/** Jacobian 倍点。输入 [X,Y,Z] 十进制字符串；返回 Jacobian 或无穷远点 */
function sm2_jdbl(array $p): array {
    if (sm2_pt_is_inf($p)) return $p;
    $P = sm2_params();
    $m = sm2_h2d($P['p']);
    $a = sm2_h2d($P['a']);
    [$x, $y, $z] = [$p[0], $p[1], $p[2]];
    if (bccomp($y, '0') === 0) return sm2_pt_inf();
    $yy = sm2_mulmod($y, $y, $m);
    $s = sm2_mulmod(sm2_mulmod('4', $x, $m), $yy, $m);
    $z2 = sm2_mulmod($z, $z, $m);
    $z4 = sm2_mulmod($z2, $z2, $m);
    $m3 = sm2_addmod(sm2_mulmod('3', sm2_mulmod($x, $x, $m), $m), sm2_mulmod($a, $z4, $m), $m);
    $x3 = sm2_submod(sm2_submod(sm2_mulmod($m3, $m3, $m), sm2_mulmod('2', $s, $m), $m), '0', $m);
    $yyyy = sm2_mulmod($yy, $yy, $m);
    $y3 = sm2_submod(sm2_mulmod($m3, sm2_submod($s, $x3, $m), $m), sm2_mulmod('8', $yyyy, $m), $m);
    $z3 = sm2_mulmod(sm2_mulmod('2', $y, $m), $z, $m);
    return [$x3, $y3, $z3];
}

/** Jacobian 加法（两个 Jacobian 点） */
function sm2_jadd(array $p, array $q): array {
    if (sm2_pt_is_inf($p)) return $q;
    if (sm2_pt_is_inf($q)) return $p;
    $P = sm2_params();
    $m = sm2_h2d($P['p']);
    [$x1, $y1, $z1] = [$p[0], $p[1], $p[2]];
    [$x2, $y2, $z2] = [$q[0], $q[1], $q[2]];
    $z1z1 = sm2_mulmod($z1, $z1, $m);
    $z2z2 = sm2_mulmod($z2, $z2, $m);
    $u1 = sm2_mulmod($x1, $z2z2, $m);
    $u2 = sm2_mulmod($x2, $z1z1, $m);
    $s1 = sm2_mulmod($y1, sm2_mulmod($z2z2, $z2, $m), $m);
    $s2 = sm2_mulmod($y2, sm2_mulmod($z1z1, $z1, $m), $m);
    if (bccomp($u1, $u2) === 0) {
        if (bccomp($s1, $s2) !== 0) return sm2_pt_inf();
        return sm2_jdbl($p);
    }
    $h = sm2_submod($u2, $u1, $m);
    $r = sm2_submod($s2, $s1, $m);
    $hh = sm2_mulmod($h, $h, $m);
    $hhh = sm2_mulmod($hh, $h, $m);
    $u1hh = sm2_mulmod($u1, $hh, $m);
    $x3 = sm2_submod(sm2_submod(sm2_mulmod($r, $r, $m), $hhh, $m), sm2_mulmod('2', $u1hh, $m), $m);
    $y3 = sm2_submod(sm2_mulmod($r, sm2_submod($u1hh, $x3, $m), $m), sm2_mulmod($s1, $hhh, $m), $m);
    $z3 = sm2_mulmod(sm2_mulmod($h, $z1, $m), $z2, $m);
    return [$x3, $y3, $z3];
}

/** Jacobian → 仿射 [x,y]（十进制），无穷远点返回 null */
function sm2_j2a(array $p): ?array {
    if (sm2_pt_is_inf($p)) return null;
    $P = sm2_params();
    $m = sm2_h2d($P['p']);
    $zi = sm2_invmod($p[2], $m);
    $zi2 = sm2_mulmod($zi, $zi, $m);
    $x = sm2_mulmod($p[0], $zi2, $m);
    $y = sm2_mulmod($p[1], sm2_mulmod($zi2, $zi, $m), $m);
    return [$x, $y];
}

/** 仿射点 → Jacobian */
function sm2_a2j(array $a): array { return [$a[0], $a[1], '1']; }

/** 标量乘：k（十进制）× 仿射点 → 仿射点（null 表示无穷远） */
function sm2_mul(string $k, array $pt): ?array {
    $P = sm2_params();
    $n = sm2_h2d($P['n']);
    $k = sm2_norm($k, $n);
    if (bccomp($k, '0') === 0) return null;
    $bits = '';
    $t = $k;
    while (bccomp($t, '0') > 0) { $bits = ((int)bcmod($t, '2')) . $bits; $t = bcdiv($t, '2', 0); }
    $r = sm2_pt_inf();
    $base = sm2_a2j($pt);
    foreach (str_split($bits) as $b) {
        $r = sm2_jdbl($r);
        if ($b === '1') $r = sm2_jadd($r, $base);
    }
    return sm2_j2a($r);
}

/** 曲线参数里的基点（仿射，十进制） */
function sm2_g(): array {
    $P = sm2_params();
    return [sm2_h2d($P['gx']), sm2_h2d($P['gy'])];
}

/** 私钥推导公钥：d（hex）→ [x,y]（hex） */
function sm2_pub_from_priv(string $dHex): array {
    $pt = sm2_mul(sm2_h2d($dHex), sm2_g());
    if ($pt === null) throw new RuntimeException('公钥推导得到无穷远点（私钥非法）');
    return [sm2_d2h($pt[0]), sm2_d2h($pt[1])];
}

/* ---------- ZA 与摘要 ---------- */

/** 计算 ZA（GB/T 32918.2 5.5）：ENTL||ID||a||b||Gx||Gy||Px||Py 的 SM3 */
function sm2_za(string $pubXHex, string $pubYHex, string $id = '1234567812345678'): string {
    require_once __DIR__ . '/sm3.php';
    $P = sm2_params();
    $entl = strlen($id) * 8;
    $za = pack('n', $entl) . $id
        . hex2bin(sm2_d2h(sm2_h2d($P['a']))) . hex2bin(sm2_d2h(sm2_h2d($P['b'])))
        . hex2bin(sm2_d2h(sm2_h2d($P['gx']))) . hex2bin(sm2_d2h(sm2_h2d($P['gy'])))
        . hex2bin(sm2_d2h(sm2_h2d($pubXHex))) . hex2bin(sm2_d2h(sm2_h2d($pubYHex)));
    return sm3_hex($za);
}

/** 待签摘要 e = SM3(ZA || M)，返回十进制 */
function sm2_e(string $msg, string $pubXHex, string $pubYHex, string $id = '1234567812345678'): string {
    require_once __DIR__ . '/sm3.php';
    $zaRaw = hex2bin(sm2_za($pubXHex, $pubYHex, $id));
    return sm2_h2d(sm3_hex($zaRaw . $msg));
}

/* ---------- DER 编解码 ---------- */

function sm2_der_int(string $hex): string {
    $hex = ltrim($hex, '0');
    if ($hex === '') $hex = '00';
    if (strlen($hex) % 2) $hex = '0' . $hex;
    $b = hex2bin($hex);
    /* DER 整数是有符号的：最高位为 1 时必须补一个 0x00，否则会被读成负数 */
    if (ord($b[0]) > 0x7F) $b = "\x00" . $b;
    return "\x02" . chr(strlen($b)) . $b;
}

/** (r,s) hex → DER 字节 */
function sm2_der_encode(string $rHex, string $sHex): string {
    $body = sm2_der_int($rHex) . sm2_der_int($sHex);
    if (strlen($body) < 128) return "\x30" . chr(strlen($body)) . $body;
    /* 长形式长度（签名不会到 127 字节以上，留着以防实现变更） */
    $lenBytes = '';
    $n = strlen($body);
    while ($n > 0) { $lenBytes = chr($n & 0xFF) . $lenBytes; $n >>= 8; }
    return "\x30" . chr(0x80 | strlen($lenBytes)) . $lenBytes . $body;
}

/** DER 字节 → ['r'=>hex,'s'=>hex]，格式不对返回 null */
function sm2_der_decode(string $der): ?array {
    $pos = 0;
    $n = strlen($der);
    if ($n < 2 || ord($der[$pos++]) !== 0x30) return null;
    $len = ord($der[$pos++]);
    if ($len & 0x80) {
        $cnt = $len & 0x7F;
        if ($cnt < 1 || $cnt > 2 || $pos + $cnt > $n) return null;
        $len = 0;
        for ($i = 0; $i < $cnt; $i++) $len = ($len << 8) | ord($der[$pos++]);
    }
    if ($pos + $len !== $n) return null;
    $out = [];
    foreach (['r', 's'] as $key) {
        if ($pos + 2 > $n || ord($der[$pos++]) !== 0x02) return null;
        $il = ord($der[$pos++]);
        if ($pos + $il > $n) return null;
        $ib = substr($der, $pos, $il);
        $pos += $il;
        $out[$key] = bin2hex($ib);
    }
    return $out;
}

/* ---------- 签名 / 验签 ---------- */

/**
 * SM2 签名。
 * $privHex 32 字节私钥 hex；$msg 待签字节串。
 * 返回 DER 编码的签名字节串；失败抛异常（不返回空串——空签名最容易被当成"签了"）。
 */
function sm2_sign(string $msg, string $privHex, string $id = '1234567812345678'): string {
    $P = sm2_params();
    $n = sm2_h2d($P['n']);
    $d = sm2_norm(sm2_h2d($privHex), $n);
    if (bccomp($d, '1') < 0 || bccomp($d, bcsub($n, '2', 0)) > 0) throw new RuntimeException('私钥不在 [1, n-2] 内');
    [$px, $py] = sm2_pub_from_priv($privHex);
    $e = sm2_e($msg, $px, $py, $id);
    $dPlus1Inv = sm2_invmod(bcadd($d, '1', 0), $n);
    for ($try = 0; $try < 64; $try++) {
        $k = sm2_norm(sm2_h2d(bin2hex(random_bytes(32))), $n);
        if (bccomp($k, '1') < 0) continue;
        $pt = sm2_mul($k, sm2_g());
        if ($pt === null) continue;
        $r = sm2_addmod($e, $pt[0], $n);
        if (bccomp($r, '0') === 0) continue;
        if (bccomp(sm2_addmod($r, $k, $n), $n) === 0) continue;
        $s = sm2_mulmod($dPlus1Inv, sm2_submod($k, sm2_mulmod($r, $d, $n), $n), $n);
        if (bccomp($s, '0') === 0) continue;
        return sm2_der_encode(sm2_d2h($r), sm2_d2h($s));
    }
    throw new RuntimeException('SM2 签名 64 次都没得到合法的 r/s（随机数源有问题？）');
}

/**
 * SM2 验签。$sigDer 是 DER 字节串，$pubHex 是 128 位 x||y hex（可带 04 前缀）。
 * 返回 true/false；格式问题返回 false 而不是抛异常——验签失败不该让页面 500。
 */
function sm2_verify(string $msg, string $sigDer, string $pubHex, string $id = '1234567812345678'): bool {
    $P = sm2_params();
    $n = sm2_h2d($P['n']);
    $pubHex = preg_replace('/^04/i', '', preg_replace('/^0x/i', '', trim($pubHex)));
    if (strlen($pubHex) !== 128 || !preg_match('/^[0-9a-fA-F]{128}$/', $pubHex)) return false;
    $der = sm2_der_decode($sigDer);
    if ($der === null) return false;
    $r = sm2_h2d($der['r']);
    $s = sm2_h2d($der['s']);
    if (bccomp($r, '1') < 0 || bccomp($r, bcsub($n, '1', 0)) > 0) return false;
    if (bccomp($s, '1') < 0 || bccomp($s, bcsub($n, '1', 0)) > 0) return false;
    $t = sm2_addmod($r, $s, $n);
    if (bccomp($t, '0') === 0) return false;
    $e = sm2_e($msg, substr($pubHex, 0, 64), substr($pubHex, 64, 64), $id);
    /* sG + tP：先算两个标量乘再相加（Jacobian 加法），最后转仿射取 x1 */
    $p1 = sm2_mul($s, sm2_g());
    $p2 = sm2_mul($t, [sm2_h2d(substr($pubHex, 0, 64)), sm2_h2d(substr($pubHex, 64, 64))]);
    if ($p1 === null || $p2 === null) return false;
    $sum = sm2_j2a(sm2_jadd(sm2_a2j($p1), sm2_a2j($p2)));
    if ($sum === null) return false;
    return bccomp(sm2_addmod($e, $sum[0], $n), $r) === 0;
}

/** 自检：用固定私钥签/验一轮，再篡改一位看是否被拒 */
function sm2_selftest(): bool {
    $d = '3945208F7B2144B13F36E38AC6D39F95889393692860B51A42FB81EF4DF7C5B8';
    $msg = 'sm2 selftest';
    try {
        $sig = sm2_sign($msg, $d);
        [$x, $y] = sm2_pub_from_priv($d);
        if (!sm2_verify($msg, $sig, $x . $y)) return false;
        if (sm2_verify($msg . 'x', $sig, $x . $y)) return false;
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
