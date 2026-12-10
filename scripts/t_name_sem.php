<?php
/* 有医帮 · 姓名与证件号加密的检索语义对账（CLI，verify.sh 第 38 组调用）
 *
 * 加密最容易的坏法不是"加不上"，是"加上了但检索/查重/比对悄悄坏了"：
 *   `name LIKE '%kw%'` 一条都命中不了、`GROUP BY id_card` 把同一个人拆成 N 个、
 *   `WHERE name=?` 永不命中。这些都不报错，只表现为"搜不到人"。
 *
 * 这个脚本拿**全表解密过滤**当真值（慢但对），逐例比对盲索引检索的结果：
 * 全名/单字/中间片段/超长串（退化路径）、证件号全号/前 6 位/后 4 位/2 位（退化路径），
 * 外加整值索引与明文是否一致（索引写错会导致等值查档永远找不到人）。
 * 任何一例不一致即退出码 1 —— 让"加密之后功能还在"变成可重跑的证据，而不是一句承诺。
 *
 * 用法：php scripts/t_name_sem.php [--verbose]
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/name.php';

$verbose = in_array('--verbose', $argv, true);
$pdo = db();
$bad = 0; $cases = 0;

$truth = function (string $kw, string $col) use ($pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT id, {$col} AS raw FROM patients")->fetchAll() as $r) {
        $v = $col === 'name' ? name_norm(name_dec((string)$r['raw'])) : id_norm(id_dec((string)$r['raw']));
        if ($kw !== '' && str_contains($v, $kw)) $out[] = (int)$r['id'];
    }
    sort($out);
    return $out;
};

$cmp = function (string $kind, string $kw) use ($pdo, $truth, &$bad, &$cases, $verbose): void {
    $cases++;
    $got = $kind === 'name' ? name_search_ids($pdo, $kw) : id_search_ids($pdo, $kw);
    $got = $got === null ? [] : $got;
    sort($got);
    $exp = $truth($kw, $kind === 'name' ? 'name' : 'id_card');
    $same = json_encode($got) === json_encode($exp);
    if (!$same) {
        $bad++;
        printf("不一致 %-4s [%s] 索引=%d 真值=%d 漏=%s 多=%s\n", $kind, $kw, count($got), count($exp),
            json_encode(array_values(array_diff($exp, $got))), json_encode(array_values(array_diff($got, $exp))));
    } elseif ($verbose) {
        printf("一致   %-4s [%s] %d 条\n", $kind, $kw, count($got));
    }
};

/* 样本：取前若干份档案的真实姓名/证件号（明文由解密层给出） */
$names = [];
foreach ($pdo->query('SELECT id, name AS raw FROM patients ORDER BY id LIMIT 12')->fetchAll() as $r) {
    $n = name_dec((string)$r['raw']);
    if ($n !== '' && !in_array($n, $names, true)) $names[] = $n;
}
foreach ($names as $n) {
    $cmp('name', $n);                                            /* 全名 */
    if (mb_strlen($n) > 1) $cmp('name', mb_substr($n, 0, 1));     /* 单字（常只输一个姓） */
    if (mb_strlen($n) > 2) $cmp('name', mb_substr($n, 1, 2));     /* 中间片段 */
    $cmp('name', $n . '超长串');                                   /* 退化路径：无命中 */
}

$ids = [];
foreach ($pdo->query("SELECT id, id_card AS raw FROM patients WHERE LENGTH(id_h)>0 ORDER BY id LIMIT 5")->fetchAll() as $r) {
    $d = id_norm(id_dec((string)$r['raw']));
    if ($d !== '') $ids[] = $d;
}
foreach ($ids as $d) {
    $cmp('id', $d);                    /* 全号 */
    if (strlen($d) >= 6) $cmp('id', substr($d, 0, 6));   /* 地区码 */
    if (strlen($d) >= 4) $cmp('id', substr($d, -4));     /* 后 4 位 */
    $cmp('id', substr($d, 0, 2));      /* 2 位 → 退化路径 */
}

/* 整值盲索引与明文一致性：索引错 = 等值查档（三要素/微信登录/并档）永远找不到人 */
$stale = 0;
foreach ($pdo->query('SELECT id, name AS nraw, name_h, id_card AS iraw, id_h FROM patients')->fetchAll() as $r) {
    $n = name_dec((string)$r['nraw']);
    $d = id_dec((string)$r['iraw']);
    if (name_h($n) !== (string)$r['name_h']) { $stale++; if ($verbose) echo "  索引不符 #{$r['id']} 姓名\n"; }
    if (id_h($d) !== (string)$r['id_h']) { $stale++; if ($verbose) echo "  索引不符 #{$r['id']} 证件号\n"; }
}
if ($stale > 0) { $bad += $stale; printf("整值盲索引与明文不符 %d 处（等值查档会找不到人）\n", $stale); }

/* 空串语义：必须返回 null（不参与），不能返回 []（那会被当成"零结果"） */
if (name_search_ids($pdo, '  ') !== null) { $bad++; echo "空查询串的姓名检索应返回 null\n"; }
if (id_search_ids($pdo, '-') !== null) { $bad++; echo "空查询串的证件号检索应返回 null\n"; }

printf("对账：%d 例检索语义，%d 例不一致，索引不符 %d 处 → %s\n", $cases, $bad - $stale, $stale, $bad === 0 ? '通过' : '不通过');
exit($bad === 0 ? 0 : 1);
