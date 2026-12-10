<?php
/* 有医帮 · 拼音简拼转换（路线图项：拼音简拼搜索）
 * 字典 data/pinyin_abbr.json 由 GBK 全集汉字生成，按首字母分组存字符（约 62KB），
 * 加载后构建「汉字 → 首字母」映射。只在写入患者/回填时调用，搜索路径不加载。
 * 未收录汉字跳过（不写占位符），避免简拼串被污染。
 */

function py_map(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $f = __DIR__ . '/../data/pinyin_abbr.json';
    if (!is_file($f)) return $map;
    $g = json_decode((string)file_get_contents($f), true);
    if (!is_array($g)) return $map;
    foreach ($g as $letter => $chars) {
        $n = mb_strlen((string)$chars, 'UTF-8');
        for ($i = 0; $i < $n; $i++) $map[mb_substr((string)$chars, $i, 1, 'UTF-8')] = (string)$letter;
    }
    return $map;
}

/* 姓名 → 简拼串：汉字取首字母，字母数字保留并转小写，其余字符跳过；上限 32 字符（字段宽度） */
function py_abbr(string $s): string {
    $s = trim($s);
    if ($s === '') return '';
    $map = py_map();
    if (!$map) return '';
    $out = '';
    $n = mb_strlen($s, 'UTF-8');
    for ($i = 0; $i < $n; $i++) {
        $ch = mb_substr($s, $i, 1, 'UTF-8');
        if (isset($map[$ch])) { $out .= $map[$ch]; continue; }
        if (preg_match('/^[A-Za-z0-9]$/', $ch)) $out .= strtolower($ch);
    }
    return substr($out, 0, 32);
}
