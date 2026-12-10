<?php
/* 库存批次的可用量与扣减（单一实现，页面、接口、验收脚本共用）
 *
 * 为什么单独放库：可用量判据原先写在 api.php 里、按 drug_dict.stock（总账）判，而扣减按
 * stock_batches.remain（批次实物）扣——两本账一旦不一致，判据与扣减就对着不同的数字说话。
 * 线上就撞上了：柴胡总账 0、批次实物 300，发药预览判「库存不足」直接拒发，可药就在药柜里。
 * 把可用量判据与扣减放在一起，才能保证「能发的就是能扣的」。
 *
 * 过期批次不计可用量：先到期先出（FEFO）的前提是「还没过期」。原实现按 expire_date 升序排，
 * 已过期的批次排最前，于是过期药优先发给患者；库里有剩余量时更明显。过期批次仍留在批次表里
 * （实物没扔、报损要留痕），只是不再参与可用量与扣减。
 */

/* 某药品的批次可用量三档：valid=可发（未过期且有剩余）、expired=已过期有剩余、total=全部剩余。
 * 判据与扣减同一口径——调用方拿 valid 判「够不够」，stock_take_batches 也只扣 valid 那批。 */
function stock_batch_avail(PDO $pdo, int $drug_id): array {
    $st = $pdo->prepare("SELECT
        ROUND(COALESCE(SUM(CASE WHEN remain>0 AND (expire_date IS NULL OR expire_date>=CURDATE()) THEN remain ELSE 0 END),0),2) AS valid,
        ROUND(COALESCE(SUM(CASE WHEN remain>0 AND expire_date IS NOT NULL AND expire_date<CURDATE() THEN remain ELSE 0 END),0),2) AS expired,
        ROUND(COALESCE(SUM(remain),0),2) AS total
        FROM stock_batches WHERE drug_id=?");
    $st->execute([$drug_id]);
    $r = $st->fetch() ?: [];
    return ['valid' => (float)($r['valid'] ?? 0), 'expired' => (float)($r['expired'] ?? 0), 'total' => (float)($r['total'] ?? 0)];
}

/* 按效期先到期先出扣批次；期初批次（效期空）优先出，符合"先入先出"实际。
 * 只扣未过期批次。有效批次不够时报错，并把「另有 N 已过期」说出来——不然药房看到"库存不足"
 * 会以为药没了，其实药在、只是过期了，该报损而不是再进货。 */
function stock_take_batches(PDO $pdo, int $drug_id, float $qty): array {
    $st = $pdo->prepare("SELECT id, batch_no, remain FROM stock_batches
        WHERE drug_id=? AND remain>0 AND (expire_date IS NULL OR expire_date>=CURDATE())
        ORDER BY (expire_date IS NULL) DESC, expire_date ASC, id ASC FOR UPDATE");
    $st->execute([$drug_id]);
    $need = round($qty, 2);
    $taken = [];
    foreach ($st->fetchAll() as $b) {
        if ($need <= 0) break;
        $take = min(round((float)$b['remain'], 2), $need);
        if ($take <= 0) continue;
        $pdo->prepare('UPDATE stock_batches SET remain = remain - ? WHERE id=?')->execute([$take, $b['id']]);
        $taken[] = ['batch_id' => (int)$b['id'], 'batch_no' => $b['batch_no'], 'qty' => $take];
        $need = round($need - $take, 2);
    }
    if ($need > 0) {
        $a = stock_batch_avail($pdo, $drug_id);
        throw new RuntimeException('有效批次不足，尚缺 ' . $need
            . ($a['expired'] > 0 ? '（另有 ' . $a['expired'] . ' 已过期，不可发）' : ''));
    }
    return $taken;
}
