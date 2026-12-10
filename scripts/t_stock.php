<?php
/* 库存批次可用量与扣减的行为验证（第 70 章）：造一个临时药品 + 两条批次（已过期 100、
 * 有效 50），验三件事——
 *   ① 可用量只算未过期那批（valid=50、expired=100），过期药不算「有药」；
 *   ② 扣减只从有效批次扣，过期批次 remain 不动（过期药不会被发给患者）；
 *   ③ 有效批次不够时报「有效批次不足」并把「另有 N 已过期」说出来（药房才知道该报损
 *      而不是再进货）。
 *
 * 为什么要造数：线上 68 条批次全都没有效期（expire_date 为空），过期分支根本走不到。
 * 三条断言任何一条不成立就 BAD。跑完把自己造的数据全删掉（药品 + 批次），不留痕迹。
 *
 * 用法：php scripts/t_stock.php   输出 OK / BAD:... */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/stock.php';

$p = db();
$bad = [];
function chk70(bool $cond, string $msg, array &$bad) { if (!$cond) $bad[] = $msg; }

$drugId = 0;
try {
    $p->prepare("INSERT INTO drug_dict (name, spec, manufacturer, type, unit, price, stock, min_stock)
        VALUES ('验证七十药材', '10g', '验证供应商', 'chinese', 'g', 0.10, 150.00, 0)")
      ->execute();
    $drugId = (int)$p->lastInsertId();

    $day = date('Y-m-d');
    $exp = date('Y-m-d', strtotime('-10 day'));
    $ib = $p->prepare('INSERT INTO stock_batches (drug_id, batch_no, supplier, qty, remain, cost_price, expire_date, operator)
        VALUES (?,?,?,?,?,?,?,?)');
    $ib->execute([$drugId, 'EXPIRED70', '验证供应商', 100, 100, 0.1, $exp, 'test']);
    $expId = (int)$p->lastInsertId();
    $ib->execute([$drugId, 'VALID70', '验证供应商', 50, 50, 0.1, date('Y-m-d', strtotime('+365 day')), 'test']);
    $valId = (int)$p->lastInsertId();

    $a = stock_batch_avail($p, $drugId);
    chk70(abs($a['valid'] - 50) < 0.01, '可用量把过期批次算进去了（valid=' . $a['valid'] . '，应为 50）', $bad);
    chk70(abs($a['expired'] - 100) < 0.01, '过期量没算出来（expired=' . $a['expired'] . '，应为 100）', $bad);

    /* 扣减走事务：函数里带 FOR UPDATE */
    $p->beginTransaction();
    $taken = stock_take_batches($p, $drugId, 30);
    $p->commit();
    chk70(count($taken) === 1 && (int)$taken[0]['batch_id'] === $valId, '扣减没走有效批次（扣了 ' . json_encode($taken) . '）', $bad);
    $rem = $p->query('SELECT remain FROM stock_batches WHERE id=' . $expId)->fetchColumn();
    chk70(abs((float)$rem - 100) < 0.01, '过期批次被扣了（remain=' . $rem . '，应仍为 100）', $bad);
    $remV = $p->query('SELECT remain FROM stock_batches WHERE id=' . $valId)->fetchColumn();
    chk70(abs((float)$remV - 20) < 0.01, '有效批次没扣对（remain=' . $remV . '，应为 20）', $bad);

    /* 再要 40：有效只剩 20，必须报错并说明另有 100 已过期 */
    $msg = '';
    $p->beginTransaction();
    try { stock_take_batches($p, $drugId, 40); $p->commit(); }
    catch (RuntimeException $e) { $p->rollBack(); $msg = $e->getMessage(); }
    chk70(strpos($msg, '有效批次不足') !== false, '有效批次不足时没报错（msg=' . $msg . '）', $bad);
    chk70(strpos($msg, '已过期') !== false, '报错没提「另有已过期」（msg=' . $msg . '）', $bad);
} finally {
    if ($drugId) {
        $p->prepare('DELETE FROM stock_batches WHERE drug_id=?')->execute([$drugId]);
        $p->prepare('DELETE FROM drug_dict WHERE id=?')->execute([$drugId]);
    }
}

echo $bad ? 'BAD: ' . implode('；', $bad) : 'OK';
