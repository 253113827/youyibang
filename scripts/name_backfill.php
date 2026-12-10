<?php
/* 有医帮 · 姓名与身份证存量迁移（CLI）
 *
 * 把 patients.name / id_card / contact_name 里的明文加密入库，并补齐 name_h / id_h（整值盲索引）
 * 与 name_idx / id_idx（子串盲索引）。只迁明文行：已是密文的原样保留（不重算密文，
 * 免得每次跑密文都变——密文变了索引也要跟着变，白白多写一遍库）。
 *
 * 幂等：反复跑结果一致；索引每次重建（先删后插，改名后不会留下旧名的索引行）。
 *
 * 用法：
 *   php name_backfill.php --dry-run   只报数，不写库
 *   php name_backfill.php             正式迁移
 *   php name_backfill.php --check     只做自检（加密覆盖面、索引缺失、索引指向已删患者）
 *
 * 注意：取数用 `name AS name_raw` 别名——取数层只解密白名单列名（name/id_card 等），
 * 起个别名拿到的是库里真实存储值，才能分辨"已经是密文"和"还是明文"。
 * 解不开的密文跳过并报数，不当成空名字——否则会把"解不开"写成空值，数据就真丢了。
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/name.php';

$dry   = in_array('--dry-run', $argv, true);
$check = in_array('--check', $argv, true);
$pdo   = db();

if ($check) {
    $c = name_check($pdo);
    printf("自检：%s\n", $c['ok'] ? '通过' : '不通过');
    foreach ($c['stats'] as $k => $v) printf("  %-14s %s\n", $k, $v);
    printf("  索引指向已删/无索引患者：姓名 %d 人、证件号 %d 人\n", $c['stale_pids'], $c['stale_id_pids']);
    exit($c['ok'] ? 0 : 1);
}

$rows = $pdo->query('SELECT id, name AS name_raw, id_card AS idc_raw, contact_name AS cn_raw
                     FROM patients ORDER BY id')->fetchAll();
$enc = 0; $mig = 0; $empty = 0; $bad = 0; $idxN = 0; $idxI = 0;

$stUp = $pdo->prepare('UPDATE patients SET name=?, name_h=?, id_card=?, id_h=?, contact_name=? WHERE id=?');

foreach ($rows as $r) {
    $id   = (int)$r['id'];
    $raw  = (string)($r['name_raw'] ?? '');
    $iraw = (string)($r['idc_raw'] ?? '');
    $craw = (string)($r['cn_raw'] ?? '');
    if ($raw === '' && $iraw === '' && $craw === '') { $empty++; continue; }

    /* 明文（密文先解开算索引；解不开的跳过并报数） */
    $plain = ''; $iplain = '';
    $skip = false;
    foreach ([[$raw, 'name'], [$iraw, 'id']] as [$v, $tag]) {
        if ($v === '') continue;
        if (crypt_is_enc($v)) {
            $enc++;
            $d = crypt_dec($v);
            if ($d === null) { $bad++; $skip = true; break; }
            if ($tag === 'name') $plain = $d; else $iplain = $d;
        } else {
            $mig++;
            if ($tag === 'name') $plain = $v; else $iplain = $v;
        }
    }
    if ($skip) continue;

    $newName = crypt_is_enc($raw) ? $raw : ($plain === '' ? '' : crypt_enc(name_norm($plain)));
    $newId   = crypt_is_enc($iraw) ? $iraw : ($iplain === '' ? '' : crypt_enc(id_norm($iplain)));
    $newCn   = $craw === '' ? '' : (crypt_is_enc($craw) ? $craw : crypt_enc(name_norm($craw)));

    if (!$dry) {
        $stUp->execute([$newName, name_h($plain), $newId, id_h($iplain), $newCn, $id]);
        $idxN += name_index_sync($pdo, $id, $plain);
        $idxI += id_index_sync($pdo, $id, $iplain);
    }
}

$s = name_stats($pdo);
printf("%s：共 %d 份档案；已密文 %d、本次迁明文 %d、三项皆空 %d、解不开 %d；索引行 %s / %s\n",
    $dry ? '预演' : '完成', count($rows), $enc, $mig, $empty, $bad,
    $dry ? '(未写)' : $idxN, $dry ? '(未写)' : $idxI);
printf("现状：姓名 加密 %d / 仍明文 %d / 无索引 %d / 索引行 %d；证件号 加密 %d / 仍明文 %d / 无索引 %d / 索引行 %d；有证件号 %d\n",
    $s['encrypted'], $s['plain'], $s['no_index'], $s['index_rows'],
    $s['id_encrypted'], $s['id_plain'], $s['id_no_index'], $s['id_index_rows'], $s['id_present']);
printf("查重：同名多人 %d 组、同号多人 %d 组\n", $s['name_shared'], $s['id_shared']);
