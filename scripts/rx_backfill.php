<?php
/* 存量处方明细迁移：明文 → 密文（2026-12-03）
 *
 * 背景：lib/rx_crypt.php 上线后，新开的处方 items 密文入库，但库里已经存在的处方还是明文——
 * 加密只对新数据生效，等于"从今天起才保密"。这个脚本把存量行一次性迁过去。
 *
 * 口径：
 *  - 只迁明文（不是 enc:v1: 开头的行），幂等：跑两次第二次什么都不做；
 *  - **取原始存储值必须起别名 `items AS items_raw`**：取数层（lib/fetch_decrypt.php）会把
 *    items 顺手解密，直接拿 $row['items'] 判 crypt_is_enc() 永远是 false，于是每次跑都
 *    把"明文"重算一遍密文（不报错，但白写，而且把"已加密"的行也当明文处理）。
 *    这和手机号回填脚本踩的是同一个坑。
 *  - 迁之前必须先完成 json→text 的类型变更，否则密文写不进去（脚本会自己检查并在正式跑时改）；
 *  - 迁完自己核对一遍覆盖面（已加密/仍明文/解不开），并核对金额列未被改动。
 *
 * 用法（服务器上跑）：
 *   /usr/bin/php scripts/rx_backfill.php --dry-run   # 只报数，不写库
 *   /usr/bin/php scripts/rx_backfill.php             # 正式迁移
 */

if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/rx_crypt.php';

$dry = in_array('--dry-run', $argv, true);
$pdo = db();

/* 列类型必须是 text：json 列校验内容，密文不是合法 JSON，写不进去。 */
$t = '';
try {
    $st = $pdo->query("SHOW COLUMNS FROM prescriptions LIKE 'items'");
    $row = $st->fetch();
    $t = strtolower((string)($row['Type'] ?? ''));
} catch (Throwable $e) { $t = ''; }
if ($t === 'json') {
    if ($dry) {
        echo "注意：prescriptions.items 仍是 json 类型（正式跑会改成 text，否则密文写不进去）\n";
    } else {
        $pdo->exec("ALTER TABLE prescriptions MODIFY COLUMN items text NULL COMMENT '处方明细（JSON 数组，AES-256-GCM 密文）'");
        echo "已把 prescriptions.items 从 json 改成 text\n";
    }
}

/* 别名取原始存储值：绕过取数层白名单，否则拿到的是已解密明文，分不清密文与明文 */
$rows = $pdo->query('SELECT id, items AS items_raw, doses, total FROM prescriptions ORDER BY id')->fetchAll();
$upd = $pdo->prepare('UPDATE prescriptions SET items=? WHERE id=?');

$nPlain = 0; $nEnc = 0; $nBad = 0;
foreach ($rows as $r) {
    $v = (string)($r['items_raw'] ?? '');
    if ($v === '') continue;
    if (crypt_is_enc($v)) { $nEnc++; continue; }
    if (!is_array(json_decode($v, true))) { $nBad++; continue; } /* 非法 JSON 不动，留给人工看 */
    $nPlain++;
    if ($dry) continue;
    $upd->execute([rx_items_enc($v), (int)$r['id']]);
}

/* 覆盖面核对：拿库里的实际状态说话（同样用别名，否则统计的是解密后的值） */
$stat = ['enc' => 0, 'plain' => 0, 'bad' => 0];
foreach ($pdo->query('SELECT items AS items_raw FROM prescriptions')->fetchAll() as $r) {
    $v = (string)($r['items_raw'] ?? '');
    if ($v === '') continue;
    if (crypt_is_enc($v)) { $stat['enc']++; if (crypt_dec($v) === null) $stat['bad']++; }
    else $stat['plain']++;
}
echo ($dry ? '[dry-run] ' : '') . "候选行 " . count($rows) . "，待迁明文 {$nPlain} 行、已密文 {$nEnc} 行、非法JSON {$nBad} 行\n";
echo "覆盖面：已加密 {$stat['enc']}，仍明文 {$stat['plain']}，解不开 {$stat['bad']}\n";
if ($stat['plain'] > 0) echo "警告：仍有明文处方（再跑一次即可，脚本幂等）\n";
/* 金额列不该被动：加密只动 items，total 必须与迁移前一致 */
$sum = (float)$pdo->query('SELECT COALESCE(SUM(total),0) FROM prescriptions')->fetchColumn();
echo "处方金额合计（应保持不变）：" . number_format($sum, 2) . "\n";
if ($dry) echo "[dry-run] 未写库\n";
