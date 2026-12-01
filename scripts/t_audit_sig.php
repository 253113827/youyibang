<?php
/* 一次性实测：模拟「拿到库的人」改一行——他知道算法、把行哈希重算对了，但没有签名密钥。
 * 期望：链本身查不出（tampered=0、broken=0），签名核验查得出（sig_bad=1、ok=false）。
 * 跑完把行恢复原样，再确认 ok=true。 */
require_once '/www/wwwroot/youyibang.com/config.php';
require_once '/www/wwwroot/youyibang.com/lib/audit.php';
$pdo = db();
$r = $pdo->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 1')->fetch();
$id = (int)$r['id'];
$oldSummary = (string)$r['summary'];
$oldHash = (string)$r['row_hash'];

$f = $r;
$f['summary'] = $oldSummary . '（被改）';
$newHash = audit_row_hash($f, (string)$r['prev_hash']);
$pdo->prepare('UPDATE audit_logs SET summary=?, row_hash=? WHERE id=?')->execute([$f['summary'], $newHash, $id]);

$c = audit_chain_check($pdo);
echo "改行并重算哈希后：tampered={$c['tampered_cnt']} broken={$c['broken_cnt']} sig_bad={$c['sig_bad_cnt']} ok=" . ($c['ok'] ? 'true' : 'false') . "\n";
echo "  链本身：链尾锚 " . ($c['anchor_stale'] ? '未对齐' : '对齐') . "，说明重算哈希把链骗过去了\n";

$pdo->prepare('UPDATE audit_logs SET summary=?, row_hash=? WHERE id=?')->execute([$oldSummary, $oldHash, $id]);
$c2 = audit_chain_check($pdo);
echo "恢复原行后：tampered={$c2['tampered_cnt']} sig_bad={$c2['sig_bad_cnt']} ok=" . ($c2['ok'] ? 'true' : 'false') . "\n";

/* 再测一次：只改行、连哈希都不重算（最常见的手滑改库）——链就该报篡改 */
$pdo->prepare('UPDATE audit_logs SET summary=? WHERE id=?')->execute([$oldSummary . '（手改）', $id]);
$c3 = audit_chain_check($pdo);
echo "只改内容不重算哈希：tampered={$c3['tampered_cnt']} sig_bad={$c3['sig_bad_cnt']} ok=" . ($c3['ok'] ? 'true' : 'false') . "\n";
$pdo->prepare('UPDATE audit_logs SET summary=? WHERE id=?')->execute([$oldSummary, $id]);
$c4 = audit_chain_check($pdo);
echo "恢复后：ok=" . ($c4['ok'] ? 'true' : 'false') . " 断链={$c4['broken_cnt']} 篡改={$c4['tampered_cnt']} 签名不符={$c4['sig_bad_cnt']}\n";
