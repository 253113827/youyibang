<?php
/* 有医帮 · 手机号存量迁移（CLI）
 *
 * 把 patients.phone / contact_phone 里的明文号码加密入库，并补齐 phone_h（整号盲索引）
 * 与 phone_idx（子串盲索引）。只迁明文行：已是密文的原样保留（不重算密文，免得每次跑都变）。
 * 幂等：反复跑结果一致；索引每次重建（先删后插，号码改过也不会留下旧号的索引行）。
 *
 * 用法：
 *   php phone_backfill.php --dry-run   只报数，不写库
 *   php phone_backfill.php             正式迁移
 *
 * 注意：取数用 `phone AS phone_raw` 别名——取数层只解密白名单列名（phone 等），
 * 起个别名拿到的是库里真实存储值，才能分辨"已经是密文"和"还是明文"。
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/phone.php';

$dry = in_array('--dry-run', $argv, true);
$pdo = db();

$rows = $pdo->query('SELECT id, phone AS phone_raw, contact_phone AS cphone_raw FROM patients ORDER BY id')->fetchAll();
$enc = 0; $mig = 0; $empty = 0; $bad = 0; $idx = 0;

$stUp = $pdo->prepare('UPDATE patients SET phone=?, phone_h=?, contact_phone=? WHERE id=?');

foreach ($rows as $r) {
    $id = (int)$r['id'];
    $raw = (string)($r['phone_raw'] ?? '');
    $craw = (string)($r['cphone_raw'] ?? '');
    if ($raw === '' && $craw === '') { $empty++; continue; }

    /* 号码明文（密文先解开算索引；解不开的跳过并报数，不当成空号） */
    $plain = '';
    if ($raw !== '') {
        if (crypt_is_enc($raw)) {
            $enc++;
            $d = crypt_dec($raw);
            if ($d === null) { $bad++; continue; }
            $plain = $d;
        } else {
            $plain = $raw;
            $mig++;
        }
    }
    /* 联系人电话：只加密明文，密文原样 */
    $cnew = $craw;
    if ($craw !== '' && !crypt_is_enc($craw)) $cnew = crypt_enc($craw);

    $newPhone = crypt_is_enc($raw) ? $raw : crypt_enc($plain);
    if (!$dry) {
        $stUp->execute([$newPhone, phone_h($plain), $cnew, $id]);
        $idx += phone_index_sync($pdo, $id, $plain);
    }
}

$s = phone_stats($pdo);
printf("%s：共 %d 份档案；已密文 %d、本次迁明文 %d、空号 %d、解不开 %d；索引行 %s\n",
    $dry ? '预演' : '完成', count($rows), $enc, $mig, $empty, $bad, $dry ? '(未写)' : $idx);
printf("现状：加密 %d / 仍明文 %d / 无索引 %d / 索引行 %d\n",
    $s['encrypted'], $s['plain'], $s['no_index'], $s['index_rows']);
