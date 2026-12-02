<?php
/* 有医帮 · 营销名单存量迁移（CLI）
 *
 * 把 mkt_targets.name / phone / content 里的明文加密入库。只迁明文行：已是密文的原样保留
 * （不重算密文，免得每跑一次密文都变）。
 *
 * 为什么这三列要一起迁：正文是按模板渲染后的整段话，模板里的 {姓名} 渲染出来就是真名，
 * 只迁姓名列不迁正文，正文里照样写着"张某某您好"——**加密了列，没加密那句话**。
 *
 * 这张表不建盲索引：名单的判重键是 (campaign_id, patient_id)，没有一处 SQL 拿这三列做
 * 等值或 LIKE 检索，所以只加密本体。
 *
 * 幂等：反复跑结果一致。
 *
 * 用法：
 *   php mkt_backfill.php --dry-run   只报数，不写库
 *   php mkt_backfill.php             正式迁移
 *   php mkt_backfill.php --check     只做自检（明文残留、解不开）
 *
 * 注意：取数用 `name AS name_raw` 别名——取数层只解密白名单列名，起别名拿到的是库里真实
 * 存储值，才能分辨"已经是密文"和"还是明文"。
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/name.php';
require_once __DIR__ . '/../lib/phone.php';

$dry   = in_array('--dry-run', $argv, true);
$check = in_array('--check', $argv, true);
$pdo   = db();

if ($check) {
    $c = mkt_crypt_check($pdo);
    printf("自检：%s\n", $c['ok'] ? '通过' : '不通过');
    foreach ($c['stats'] as $k => $v) printf("  %-14s %s\n", $k, $v);
    if ($c['bad']) printf("  解不开的密文 %d 行（索引没法重建，需要人看一眼）\n", $c['bad']);
    exit($c['ok'] ? 0 : 1);
}

$rows = $pdo->query('SELECT id, name AS name_raw, phone AS phone_raw, content AS content_raw
                     FROM mkt_targets ORDER BY id')->fetchAll();
$enc = 0; $mig = 0; $empty = 0; $bad = 0;

$stUp = $pdo->prepare('UPDATE mkt_targets SET name=?, phone=?, content=? WHERE id=?');

foreach ($rows as $r) {
    $id = (int)$r['id'];
    $raw = (string)($r['name_raw'] ?? '');
    $praw = (string)($r['phone_raw'] ?? '');
    $craw = (string)($r['content_raw'] ?? '');
    if ($raw === '' && $praw === '' && $craw === '') { $empty++; continue; }

    $plain = ''; $pplain = ''; $cplain = ''; $skip = false;
    foreach ([[$raw, 'name'], [$praw, 'phone'], [$craw, 'content']] as [$v, $tag]) {
        if ($v === '') continue;
        if (crypt_is_enc($v)) {
            $enc++;
            $d = crypt_dec($v);
            if ($d === null) { $bad++; $skip = true; break; }
            if ($tag === 'name') $plain = $d; elseif ($tag === 'phone') $pplain = $d; else $cplain = $d;
        } else {
            $mig++;
            if ($tag === 'name') $plain = $v; elseif ($tag === 'phone') $pplain = $v; else $cplain = $v;
        }
    }
    if ($skip) continue;

    $newName = crypt_is_enc($raw) ? $raw : name_enc($plain);
    $newPhone = crypt_is_enc($praw) ? $praw : phone_enc($pplain);
    /* 正文不归一化：它是整段话，去掉空白会改变排版 */
    $newContent = crypt_is_enc($craw) ? $craw : ($cplain === '' ? '' : crypt_enc($cplain));

    if (!$dry) $stUp->execute([$newName, $newPhone, $newContent, $id]);
}

$s = mkt_crypt_stats($pdo);
printf("%s：共 %d 条名单；已密文 %d、本次迁明文 %d、三项皆空 %d、解不开 %d\n",
    $dry ? '预演' : '完成', count($rows), $enc, $mig, $empty, $bad);
printf("现状：姓名 加密 %d / 仍明文 %d；号码 加密 %d / 仍明文 %d；正文 加密 %d / 仍明文 %d\n",
    $s['name_enc'], $s['name_plain'], $s['phone_enc'], $s['phone_plain'], $s['content_enc'], $s['content_plain']);

/* ---------------- 统计与自检 ---------------- */

function mkt_crypt_stats(PDO $pdo): array {
    $n = function (string $where) use ($pdo): int {
        return (int)$pdo->query('SELECT COUNT(*) FROM mkt_targets WHERE ' . $where)->fetchColumn();
    };
    return [
        'total'         => (int)$pdo->query('SELECT COUNT(*) FROM mkt_targets')->fetchColumn(),
        'name_enc'      => $n("name LIKE 'enc:v1:%'"),
        'name_plain'    => $n("name <> '' AND name NOT LIKE 'enc:v1:%'"),
        'phone_enc'     => $n("phone LIKE 'enc:v1:%'"),
        'phone_plain'   => $n("phone <> '' AND phone NOT LIKE 'enc:v1:%'"),
        'content_enc'   => $n("content LIKE 'enc:v1:%'"),
        'content_plain' => $n("content <> '' AND content NOT LIKE 'enc:v1:%'"),
    ];
}

function mkt_crypt_check(PDO $pdo): array {
    $s = mkt_crypt_stats($pdo);
    $bad = 0;
    foreach ($pdo->query("SELECT name AS name_raw, phone AS phone_raw, content AS content_raw FROM mkt_targets")->fetchAll() as $r) {
        foreach ([$r['name_raw'], $r['phone_raw'], $r['content_raw']] as $v) {
            if ((string)$v === '' || !crypt_is_enc((string)$v)) continue;
            if (crypt_dec((string)$v) === null) { $bad++; break; }
        }
    }
    $ok = $s['name_plain'] === 0 && $s['phone_plain'] === 0 && $s['content_plain'] === 0 && $bad === 0;
    return ['ok' => $ok, 'bad' => $bad, 'stats' => $s];
}
