<?php
/* 有医帮 · 预约/叫号表存量迁移（CLI）
 *
 * 把 appointments.name / phone / id_card 里的明文加密入库，并补齐 name_h / phone_h / id_h
 * （整值盲索引）。只迁明文行：已是密文的原样保留（不重算密文，免得每跑一次密文都变）。
 *
 * 为什么只做整值索引：这张表没有模糊检索需求（没人会在预约列表里"输入 138 出所有 138 开头"），
 * 所有检索都是等值——同人同日去重、查历史预约、微信端查我的预约。所以不建 name_idx/phone_idx
 * 那样的子串表，省掉 48 行 × 几十条索引的维护量。
 *
 * 幂等：反复跑结果一致。
 *
 * 用法：
 *   php appt_backfill.php --dry-run   只报数，不写库
 *   php appt_backfill.php             正式迁移
 *   php appt_backfill.php --check     只做自检（明文残留、索引缺失、解不开、同人同日重复）
 *
 * 注意：取数用 `name AS name_raw` 别名——取数层只解密白名单列名（name/phone/id_card），
 * 起个别名拿到的是库里真实存储值，才能分辨"已经是密文"和"还是明文"。
 * 解不开的密文跳过并报数，不当成空串——否则会把"解不开"写成空值，数据就真丢了。
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/name.php';
require_once __DIR__ . '/../lib/phone.php';

$dry   = in_array('--dry-run', $argv, true);
$check = in_array('--check', $argv, true);
$pdo   = db();

if ($check) {
    $c = appt_crypt_check($pdo);
    printf("自检：%s\n", $c['ok'] ? '通过' : '不通过');
    foreach ($c['stats'] as $k => $v) printf("  %-16s %s\n", $k, $v);
    if ($c['bad']) printf("  解不开的密文 %d 行（这些行的索引没法重建，需要人看一眼）\n", $c['bad']);
    exit($c['ok'] ? 0 : 1);
}

$rows = $pdo->query('SELECT id, name AS name_raw, phone AS phone_raw, id_card AS idc_raw
                     FROM appointments ORDER BY id')->fetchAll();
$enc = 0; $mig = 0; $empty = 0; $bad = 0;

$stUp = $pdo->prepare('UPDATE appointments SET name=?, name_h=?, phone=?, phone_h=?, id_card=?, id_h=? WHERE id=?');

foreach ($rows as $r) {
    $id   = (int)$r['id'];
    $raw  = (string)($r['name_raw'] ?? '');
    $praw = (string)($r['phone_raw'] ?? '');
    $iraw = (string)($r['idc_raw'] ?? '');
    if ($raw === '' && $praw === '' && $iraw === '') { $empty++; continue; }

    /* 明文（密文先解开算索引；解不开的跳过并报数） */
    $plain = ''; $pplain = ''; $iplain = ''; $skip = false;
    foreach ([[$raw, 'name'], [$praw, 'phone'], [$iraw, 'id']] as [$v, $tag]) {
        if ($v === '') continue;
        if (crypt_is_enc($v)) {
            $enc++;
            $d = crypt_dec($v);
            if ($d === null) { $bad++; $skip = true; break; }
            if ($tag === 'name') $plain = $d; elseif ($tag === 'phone') $pplain = $d; else $iplain = $d;
        } else {
            $mig++;
            if ($tag === 'name') $plain = $v; elseif ($tag === 'phone') $pplain = $v; else $iplain = $v;
        }
    }
    if ($skip) continue;

    $newName  = crypt_is_enc($raw)  ? $raw  : name_enc($plain);
    $newPhone = crypt_is_enc($praw) ? $praw : phone_enc($pplain);
    $newId    = crypt_is_enc($iraw) ? $iraw : id_enc($iplain);

    if (!$dry) {
        $stUp->execute([$newName, name_h($plain), $newPhone, phone_h($pplain), $newId, id_h($iplain), $id]);
    }
}

$s = appt_crypt_stats($pdo);
printf("%s：共 %d 条预约；已密文 %d、本次迁明文 %d、三项皆空 %d、解不开 %d\n",
    $dry ? '预演' : '完成', count($rows), $enc, $mig, $empty, $bad);
printf("现状：姓名 加密 %d / 仍明文 %d / 无索引 %d；电话 加密 %d / 仍明文 %d / 无索引 %d；证件号 加密 %d / 仍明文 %d / 无索引 %d\n",
    $s['name_enc'], $s['name_plain'], $s['name_no_index'],
    $s['phone_enc'], $s['phone_plain'], $s['phone_no_index'],
    $s['id_enc'], $s['id_plain'], $s['id_no_index']);
printf("同人同日重复（活跃预约）：%d 组\n", $s['dup_groups']);

/* ---------------- 统计与自检 ---------------- */

function appt_crypt_stats(PDO $pdo): array {
    $n = function (string $where) use ($pdo): int {
        return (int)$pdo->query('SELECT COUNT(*) FROM appointments WHERE ' . $where)->fetchColumn();
    };
    return [
        'total'           => (int)$pdo->query('SELECT COUNT(*) FROM appointments')->fetchColumn(),
        'name_enc'        => $n("name LIKE 'enc:v1:%'"),
        'name_plain'      => $n("name <> '' AND name NOT LIKE 'enc:v1:%'"),
        'name_no_index'   => $n("name <> '' AND name_h = ''"),
        'phone_enc'       => $n("phone LIKE 'enc:v1:%'"),
        'phone_plain'     => $n("phone <> '' AND phone NOT LIKE 'enc:v1:%'"),
        'phone_no_index'  => $n("phone <> '' AND phone_h = ''"),
        'id_enc'          => $n("id_card LIKE 'enc:v1:%'"),
        'id_plain'        => $n("id_card <> '' AND id_card NOT LIKE 'enc:v1:%'"),
        'id_no_index'     => $n("id_card <> '' AND id_h = ''"),
        'dup_groups'      => (int)$pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM appointments
                                WHERE status NOT IN ('cancelled','noshow') AND name_h <> ''
                                GROUP BY name_h, phone_h, visit_date HAVING COUNT(*) > 1) t")->fetchColumn(),
    ];
}

function appt_crypt_check(PDO $pdo): array {
    $s = appt_crypt_stats($pdo);
    $bad = 0;
    foreach ($pdo->query("SELECT id, name AS name_raw, phone AS phone_raw, id_card AS idc_raw FROM appointments")->fetchAll() as $r) {
        foreach ([$r['name_raw'], $r['phone_raw'], $r['idc_raw']] as $v) {
            if ((string)$v === '' || !crypt_is_enc((string)$v)) continue;
            if (crypt_dec((string)$v) === null) { $bad++; break; }
        }
    }
    $ok = $s['name_plain'] === 0 && $s['phone_plain'] === 0 && $s['id_plain'] === 0
        && $s['name_no_index'] === 0 && $s['phone_no_index'] === 0 && $s['id_no_index'] === 0
        && $bad === 0;
    return ['ok' => $ok, 'bad' => $bad, 'stats' => $s];
}
