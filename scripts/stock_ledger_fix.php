<?php
/* 库存两本账勾稽补齐（第 70 章）：把「批次实物合计」与「总账 stock / 流水合计」的差额
 * 补成一条 adjust 流水，使三本账（批次实物、总账、流水）相等。
 *
 * 为什么要补：批次入库有一批（2026-12-01 16:48 那批）是直接 INSERT 进 stock_batches 的，
 * 没走 stock_op，于是总账与流水都少记了。线上 11 个饮片对不上，柴胡/香附/益母草总账 0、
 * 批次实物各 300——发药判据原先按总账判，明明有药却拒发；而 stock_check 把饮片排除在
 * 批次勾稽之外，所以没人发现。
 *
 * 补齐方向：以批次实物为准（实物在柜子里，批次是它的账）。差额写成 adjust 流水，
 * before/after 首尾相接，stock_check 的「总账=流水合计」「批次勾稽」两项才都能过。
 *
 * 幂等：跑第二次差额为 0，不写任何流水。可先用 --dry 看差多少再决定。
 *
 * 用法：php scripts/stock_ledger_fix.php [--dry]   输出 OK / BAD:...
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/stock.php';

$dry = in_array('--dry', $argv ?? [], true);
$p = db();

$rows = $p->query("SELECT d.id, d.name, d.type, d.stock,
        ROUND(COALESCE(m.s,0),2) move_sum,
        ROUND(COALESCE(b.s,0),2) batch_sum
    FROM drug_dict d
    LEFT JOIN (SELECT drug_id, SUM(qty) s FROM stock_moves GROUP BY drug_id) m ON m.drug_id=d.id
    LEFT JOIN (SELECT drug_id, SUM(remain) s FROM stock_batches GROUP BY drug_id) b ON b.drug_id=d.id
    ORDER BY d.id")->fetchAll();

$fixed = 0; $skip = 0; $sum = 0.0;
$lines = [];
$p->beginTransaction();
try {
    foreach ($rows as $r) {
        $stock = round((float)$r['stock'], 2);
        $batch = round((float)$r['batch_sum'], 2);
        $delta = round($batch - $stock, 2);
        if (abs($delta) < 0.005) { $skip++; continue; }
        $after = round($stock + $delta, 2);
        $lines[] = sprintf('%s（id=%d）总账 %.2f → %.2f，差额 %+.2f，流水合计 %.2f',
            (string)$r['name'], (int)$r['id'], $stock, $after, $delta, (float)$r['move_sum']);
        $sum += $delta;
        if (!$dry) {
            $p->prepare('INSERT INTO stock_moves (drug_id, batch_id, type, qty, before_stock, after_stock, ref_type, ref_id, note, operator)
                VALUES (?,NULL,?,?,?,?,?,NULL,?,?)')
              ->execute([(int)$r['id'], 'adjust', $delta, $stock, $after, 'ledger_fix',
                         '批次勾稽补齐（期初批次未走流水，差额 ' . $delta . '）', 'system']);
            $p->prepare('UPDATE drug_dict SET stock=? WHERE id=?')->execute([$after, (int)$r['id']]);
        }
        $fixed++;
    }
    if (!$dry) $p->commit(); else $p->rollBack();
} catch (Throwable $e) {
    if ($p->inTransaction()) $p->rollBack();
    echo 'BAD: ' . $e->getMessage();
    exit;
}

if (!$lines) { echo 'OK'; exit; }
echo ($dry ? 'DRY: ' : 'FIX: ') . $fixed . " 个药品需补齐，差额合计 " . round($sum, 2) . "，跳过 " . $skip . " 个（已一致）\n";
foreach ($lines as $l) echo '  ' . $l . "\n";
if ($dry) echo "（未写库；去掉 --dry 再跑一次即生效）\n";
