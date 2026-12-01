<?php
/* 有医帮 - 金额一致性修复（CLI）
 * 用法：
 *   php scripts/repair_fee.php            只看不改（默认 dry-run，先看清要动哪几行）
 *   php scripts/repair_fee.php --apply    真正写库
 *
 * 修什么：
 *   ① prescriptions.total 与「单价×数量×剂数」重算不一致 —— 历史处方表有一行 7 剂方存的是 1 剂的钱
 *      （104.46 vs 731.22），不修的话处方笺、发药单、收费单三处都会显示错的金额；
 *   ② visits.total_fee 与费用构成不一致且已有实际费用 —— 该就诊的钱在处方上，却没进就诊合计，
 *      报表按 total_fee 求和就会少算这笔钱。
 * 口径：一律调 lib/fee.php（金额公式单一实现），不在这里另写一份式子。
 * 不修什么：只有挂号费、还没接诊的就诊（total_fee=0 属正常，挂号费未结算），
 * 把它算进去会让「挂号费比总收入还高」这种怪数字回来。
 * 退出码：0 正常，1 出错。 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/fee.php';

if (PHP_SAPI !== 'cli') { echo "本脚本只能 CLI 运行\n"; exit(1); }
$apply = in_array('--apply', array_slice($argv, 1), true);

$pdo = db();
$rxFix = 0; $vFix = 0;

/* ① 处方表金额 */
$st = $pdo->query('SELECT id, visit_id, type, items, doses, total FROM prescriptions ORDER BY id');
foreach ($st->fetchAll() as $r) {
    $items = json_decode((string)$r['items'], true) ?: [];
    $calc = fee_rx_total($items, (string)$r['type'], (int)($r['doses'] ?? 0));
    $stored = round((float)$r['total'], 2);
    if (abs($calc - $stored) <= 0.01) continue;
    printf("处方 #%d（就诊 #%d，%s）：存 %s → 应为 %s\n", $r['id'], $r['visit_id'], $r['type'],
        number_format($stored, 2), number_format($calc, 2));
    $rxFix++;
    if ($apply) $pdo->prepare('UPDATE prescriptions SET total=? WHERE id=?')->execute([$calc, (int)$r['id']]);
}

/* ② 就诊合计（只处理已有实际费用的行） */
$st = $pdo->query("SELECT id, reg_fee, herb_fee, drug_fee, treat_fee, total_fee FROM visits
    WHERE (herb_fee+drug_fee+treat_fee)>0 AND ABS(total_fee-(reg_fee+herb_fee+drug_fee+treat_fee))>0.01");
foreach ($st->fetchAll() as $v) {
    $should = fee_visit_total((float)$v['reg_fee'], (float)$v['herb_fee'] + (float)$v['drug_fee'] + (float)$v['treat_fee']);
    printf("就诊 #%d：合计存 %s → 应为 %s\n", $v['id'], number_format((float)$v['total_fee'], 2), number_format($should, 2));
    $vFix++;
    if ($apply) $pdo->prepare('UPDATE visits SET total_fee=? WHERE id=?')->execute([$should, (int)$v['id']]);
}

/* ③ 处方修好后，若就诊费用构成还是 0 而处方有金额，按处方金额补写费用构成
 *    （历史遗留：接诊保存时费用回写还没做，钱只在处方上） */
$st = $pdo->query('SELECT v.id, v.reg_fee, v.herb_fee, v.drug_fee, v.treat_fee, v.total_fee FROM visits v
    WHERE (v.herb_fee+v.drug_fee+v.treat_fee)=0 AND v.total_fee=0
      AND EXISTS (SELECT 1 FROM prescriptions p WHERE p.visit_id=v.id)');
$vFix2 = 0;
foreach ($st->fetchAll() as $v) {
    $pr = $pdo->prepare('SELECT type, items, doses FROM prescriptions WHERE visit_id=?');
    $pr->execute([(int)$v['id']]);
    $compose = ['herb' => 0.0, 'drug' => 0.0, 'treat' => 0.0, 'total' => 0.0];
    foreach ($pr->fetchAll() as $r) {
        $items = json_decode((string)$r['items'], true) ?: [];
        $amt = fee_rx_total($items, (string)$r['type'], (int)($r['doses'] ?? 0));
        if ($amt <= 0) continue;
        $kind = fee_kind_visit()[(string)$r['type']] ?? 'drug';
        $compose[$kind] += $amt; $compose['total'] += $amt;
    }
    if ($compose['total'] <= 0) continue;
    $total = fee_visit_total((float)$v['reg_fee'], $compose['total']);
    printf("就诊 #%d：费用构成全 0 但处方有 %s → 补写 herb %s/drug %s/treat %s，合计 %s\n", $v['id'],
        number_format($compose['total'], 2), number_format($compose['herb'], 2),
        number_format($compose['drug'], 2), number_format($compose['treat'], 2), number_format($total, 2));
    $vFix2++;
    if ($apply) {
        $pdo->prepare('UPDATE visits SET herb_fee=?, drug_fee=?, treat_fee=?, total_fee=? WHERE id=?')
            ->execute([round($compose['herb'], 2), round($compose['drug'], 2), round($compose['treat'], 2), $total, (int)$v['id']]);
    }
}

echo "\n", $apply ? '已写库' : '未改动（dry-run）',
    "：处方 {$rxFix} 条、就诊合计 {$vFix} 条、费用构成补写 {$vFix2} 条\n";
exit(0);
