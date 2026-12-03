<?php
/* 有医帮 - 费用合计口径行为验证（CLI）
 *
 * 验的都是「不报错但账面对不上」的那类事：
 *   ① 建就诊必须写合计：挂号费要进 total_fee，不许出现「合计比挂号费还小」的行；
 *   ② 改挂号费必须重算合计：只改一列会让账面停在旧值；
 *   ③ 自检必须能报出「合计小于挂号费」这一类（原口径把「只有挂号费」豁免掉，正好盖住缺陷本身）；
 *   ④ 修复通道只补不削：合计大于构成和的行不动（构成被清空时削合计等于把已收款改小）；
 *   ⑤ 反向对照：一致的行不被报、不被修。
 *
 * 造数、验完自清理。输出 OK 或 FAIL:原因。
 * 注意造数必须把费用构成列一起写进去：只写 total_fee 而让 herb_fee 落到默认 0，
 * 「构成不符」这一类就永远查不到（第一次跑就是这么假 FAIL 的）。
 * 顺序也必须讲究：自检要在任何修复动作之前跑，否则②的重算先把行改好了，
 * 自检自然报不出来，看起来像自检失灵。
 */
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/fee.php';

$pdo = db();
$made = [];
$bad = [];
function t_chk(bool $cond, string $msg): void { global $bad; if (!$cond) $bad[] = $msg; }

try {
    /* 造就诊：直接 INSERT（模拟三处建就诊原先的做法——合计随便给，构成不写全） */
    $ins = $pdo->prepare("INSERT INTO visits (patient_id, doctor_id, status, reg_fee, herb_fee, drug_fee, treat_fee,
            total_fee, visit_type, clinic_id, doctor_name_snap)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    $mk = function (float $reg, float $herb, float $total, string $st = 'done') use ($pdo, $ins) {
        $ins->execute([0, 1, $st, $reg, $herb, 0, 0, $total, '初诊', 0, '费用验证']);
        return (int)$pdo->lastInsertId();
    };
    $v1 = $mk(10, 0, 0);     $made[] = $v1;  /* 建就诊没写合计：挂号 10、合计 0 */
    $v2 = $mk(200, 0, 10);   $made[] = $v2;  /* 挂号费改过、合计停在旧值 */
    $v5 = $mk(10, 100, 50);  $made[] = $v5;  /* 修复目标：构成 110、合计 50 */
    $v3 = $mk(10, 100, 500); $made[] = $v3;  /* 合计大于构成和：构成被清空的情形，修复不许削 */
    $v4 = $mk(10, 100, 110); $made[] = $v4;  /* 本来就一致：不许被报、不许被改 */

    /* ---- ③ 自检必须报出这两类（必须在任何修复动作之前跑） ---- */
    $sc = fee_selfcheck($pdo, 50);
    $hitReg = false; $hitVisit = false; $hitOk = false; $hitV1 = false;
    foreach ($sc['reg_rows'] as $x) {
        if ((int)$x['id'] === $v2) $hitReg = true;
        if ((int)$x['id'] === $v1) $hitV1 = true;
        if ((int)$x['id'] === $v4) $hitOk = true;
    }
    foreach ($sc['visit_rows'] as $x) if ((int)$x['id'] === $v5) $hitVisit = true;
    t_chk($hitReg, '自检没报出「合计小于挂号费」的行（豁免把缺陷盖住了）');
    t_chk($hitV1, '自检没报出建就诊没写合计的行（挂号 10、合计 0）');
    t_chk($hitVisit, '自检没报出构成不符的行');
    t_chk(!$hitOk, '一致的行被误报成「合计小于挂号费」');
    t_chk((int)$sc['reg_gt_total'] >= 2, 'reg_gt_total 计数没把这两类算进去');
    t_chk($sc['ok'] === false, '自检在有缺陷时仍报 ok');

    /* ---- ① 建就诊写合计 ---- */
    $r1 = fee_visit_apply($pdo, $v1, 10);
    $t1 = (float)$pdo->query("SELECT total_fee FROM visits WHERE id=$v1")->fetchColumn();
    t_chk(!empty($r1['ok']) && abs($t1 - 10.0) < 0.001, '建就诊后合计没有包含挂号费');

    /* ---- ② 改挂号费重算合计 ---- */
    $r2 = fee_visit_apply($pdo, $v2, 200);
    $t2 = (float)$pdo->query("SELECT total_fee FROM visits WHERE id=$v2")->fetchColumn();
    t_chk(abs($t2 - 200.0) < 0.001, '改挂号费后合计没有跟着重算');
    t_chk(abs((float)$r2['before'] - 10.0) < 0.001, '重算没有回报改动前的合计');

    /* ---- ④ 修复只补不削 ---- */
    $dry = fee_total_fix($pdo, true);
    $inDry = []; foreach ($dry['rows'] as $x) $inDry[] = (int)$x['id'];
    t_chk(in_array($v5, $inDry, true), '修复预检没列出合计偏低的就诊');
    t_chk(!in_array($v3, $inDry, true), '修复预检把「合计大于构成和」的行也算进去了（会被削）');
    $t5b = (float)$pdo->query("SELECT total_fee FROM visits WHERE id=$v5")->fetchColumn();
    t_chk(abs($t5b - 50.0) < 0.001, '修复预检（dry）却写了库');

    fee_total_fix($pdo, false);
    $t5 = (float)$pdo->query("SELECT total_fee FROM visits WHERE id=$v5")->fetchColumn();
    $t3 = (float)$pdo->query("SELECT total_fee FROM visits WHERE id=$v3")->fetchColumn();
    $t4 = (float)$pdo->query("SELECT total_fee FROM visits WHERE id=$v4")->fetchColumn();
    t_chk(abs($t5 - 110.0) < 0.001, '修复没把合计补到构成和');
    t_chk(abs($t3 - 500.0) < 0.001, '修复把「合计大于构成和」的行削小了（已收款被改小）');
    t_chk(abs($t4 - 110.0) < 0.001, '修复改动了本来就一致的行');

    /* ---- ⑤ 修完自检不再报本组已修的行 ---- */
    $sc2 = fee_selfcheck($pdo, 50);
    $still = [];
    foreach (array_merge($sc2['reg_rows'], $sc2['visit_rows']) as $x) {
        if (in_array((int)$x['id'], [$v1, $v2, $v5, $v4], true)) $still[] = (int)$x['id'];
    }
    t_chk(!$still, '修复后仍报本组已修的行：' . implode(',', array_unique($still)));

    echo $bad ? ('FAIL:' . implode('；', $bad) . "\n") : "OK\n";
} catch (Throwable $e) {
    echo 'FAIL:' . $e->getMessage() . "\n";
} finally {
    $del = function (PDO $pdo, string $sql) { try { $pdo->exec($sql); } catch (Throwable $e) { } };
    foreach ($made as $id) $del($pdo, "DELETE FROM visits WHERE id=$id");
}
