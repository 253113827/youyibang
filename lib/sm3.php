<?php
/**
 * SM3 密码杂凑（GB/T 32905-2016）纯 PHP 实现
 *
 * 为什么自己写：PHP 的 hash() 不认 sm3（hash_algos() 里没有），
 * 只有 openssl_digest('sm3', …) 能用，而它依赖 openssl 扩展与 OpenSSL 3.0+。
 * OFD 的签名摘要必须在**任何**部署环境都能算出来（阅读器校验、审计复核都要用），
 * 不能因为某台机器没装 OpenSSL 3 就算不出摘要。故按标准自己实现，并用标准向量对账。
 *
 * 口径：输入按字节处理，输出 32 字节（hex 64 位小写）。不做 HMAC，不做流式——
 * OFD 签名只需整段摘要，整段进内存足够（病历正文几 MB 量级）。
 */

/* 32 位循环左移：PHP 的 << 会把 int 撑成 64 位，必须回掩 32 位 */
function sm3_rotl(int $x, int $n): int {
    $n &= 31;
    if ($n === 0) return $x & 0xFFFFFFFF;
    return (($x << $n) | (($x & 0xFFFFFFFF) >> (32 - $n))) & 0xFFFFFFFF;
}

/* 布尔函数 */
function sm3_ff(int $j, int $x, int $y, int $z): int {
    if ($j < 16) return ($x ^ $y ^ $z) & 0xFFFFFFFF;
    return (($x & $y) | ($x & $z) | ($y & $z)) & 0xFFFFFFFF;
}
function sm3_gg(int $j, int $x, int $y, int $z): int {
    if ($j < 16) return ($x ^ $y ^ $z) & 0xFFFFFFFF;
    return (($x & $y) | ((~$x & 0xFFFFFFFF) & $z)) & 0xFFFFFFFF;
}
function sm3_p0(int $x): int {
    return ($x ^ sm3_rotl($x, 9) ^ sm3_rotl($x, 17)) & 0xFFFFFFFF;
}
function sm3_p1(int $x): int {
    return ($x ^ sm3_rotl($x, 15) ^ sm3_rotl($x, 23)) & 0xFFFFFFFF;
}

/** 压缩函数：64 轮，输入 512 位分组，输出 256 位状态（8 个 32 位字） */
function sm3_compress(array $v, string $block): array {
    if (strlen($block) !== 64) throw new InvalidArgumentException('SM3 分组必须是 64 字节');
    $w = [];
    for ($i = 0; $i < 16; $i++) {
        $w[$i] = (ord($block[$i * 4]) << 24) | (ord($block[$i * 4 + 1]) << 16)
               | (ord($block[$i * 4 + 2]) << 8) | ord($block[$i * 4 + 3]);
        $w[$i] &= 0xFFFFFFFF;
    }
    for ($j = 16; $j < 68; $j++) {
        $w[$j] = (sm3_p1(($w[$j - 16] ^ $w[$j - 9] ^ sm3_rotl($w[$j - 3], 15)) & 0xFFFFFFFF)
                ^ sm3_rotl($w[$j - 13], 7) ^ $w[$j - 6]) & 0xFFFFFFFF;
    }
    $wp = [];
    for ($j = 0; $j < 64; $j++) $wp[$j] = ($w[$j] ^ $w[$j + 4]) & 0xFFFFFFFF;

    $a = $v[0]; $b = $v[1]; $c = $v[2]; $d = $v[3];
    $e = $v[4]; $f = $v[5]; $g = $v[6]; $h = $v[7];
    for ($j = 0; $j < 64; $j++) {
        $t = ($j < 16) ? 0x79cc4519 : 0x7a879d8a;
        $ss1 = sm3_rotl((sm3_rotl($a, 12) + $e + sm3_rotl($t, $j)) & 0xFFFFFFFF, 7);
        $ss2 = ($ss1 ^ sm3_rotl($a, 12)) & 0xFFFFFFFF;
        $tt1 = (sm3_ff($j, $a, $b, $c) + $d + $ss2 + $wp[$j]) & 0xFFFFFFFF;
        $tt2 = (sm3_gg($j, $e, $f, $g) + $h + $ss1 + $w[$j]) & 0xFFFFFFFF;
        $d = $c;
        $c = sm3_rotl($b, 9);
        $b = $a;
        $a = $tt1;
        $h = $g;
        $g = sm3_rotl($f, 19);
        $f = $e;
        $e = sm3_p0($tt2);
    }
    return [
        ($v[0] ^ $a) & 0xFFFFFFFF, ($v[1] ^ $b) & 0xFFFFFFFF,
        ($v[2] ^ $c) & 0xFFFFFFFF, ($v[3] ^ $d) & 0xFFFFFFFF,
        ($v[4] ^ $e) & 0xFFFFFFFF, ($v[5] ^ $f) & 0xFFFFFFFF,
        ($v[6] ^ $g) & 0xFFFFFFFF, ($v[7] ^ $h) & 0xFFFFFFFF,
    ];
}

/** SM3 摘要：返回 64 位小写 hex */
function sm3_hex(string $msg): string {
    $v = [0x7380166f, 0x4914b2b9, 0x172442d7, 0xda8a0600,
          0xa96f30bc, 0x163138aa, 0xe38dee4d, 0xb0fb0e4e];
    $len = strlen($msg);
    /* 填充：0x80 + 若干 0 + 64 位比特长度（大端）。比特长度用十进制字符串算，
       超过 2^31 字节的输入用 PHP int 会溢出，故按字节数 * 8 用 bcmath 拆高低位。 */
    $pad = "\x80";
    $rem = ($len + 1) % 64;
    $zeros = ($rem <= 56) ? (56 - $rem) : (120 - $rem);
    $pad .= str_repeat("\x00", $zeros);
    $bits = bcmul((string)$len, '8', 0);
    $hi = bcdiv($bits, '4294967296', 0);
    $lo = bcmod($bits, '4294967296');
    $pad .= pack('N2', (int)$hi, (int)$lo);

    $data = $msg . $pad;
    for ($off = 0; $off < strlen($data); $off += 64) {
        $v = sm3_compress($v, substr($data, $off, 64));
    }
    $out = '';
    foreach ($v as $word) $out .= sprintf('%08x', $word);
    return $out;
}

/** SM3 摘要原始字节（32 字节） */
function sm3_raw(string $msg): string { return hex2bin(sm3_hex($msg)); }

/** 自检：标准向量（返回 true 表示实现正确） */
function sm3_selftest(): bool {
    $vec = [
        'abc' => '66c7f0f462eeedd9d1f2d46bdc10e4e24167c4875cf2f7a2297da02b8f4ba8e0',
        str_repeat('abcd', 16) => 'debe9ff92275b8a138604889c18e5a4d6fdb70e5387e5765293dcba39c0c5732',
        '' => '1ab21d8355cfa17f8e61194831e81a8f22bec8c728fefb747ed035eb5082aa2b',
    ];
    foreach ($vec as $m => $want) {
        if (sm3_hex((string)$m) !== $want) return false;
    }
    return true;
}
