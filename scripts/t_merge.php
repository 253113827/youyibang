<?php
require_once '/www/wwwroot/youyibang.com/config.php';
require_once '/www/wwwroot/youyibang.com/lib/merge.php';
require_once '/www/wwwroot/youyibang.com/lib/audit.php';
$pdo = db();
$KEEP = 37;
echo "=== 造测试数据 ===\n";
$pdo->exec("INSERT INTO patients (name,gender,age,phone,id_card,address,allergy,archive_no,note,clinic_id)
  VALUES ('施性勤','男','51','13779988837','350582197503075017','','青霉素过敏','OPD_T1','测试重复档案',0)");
$X = (int)$pdo->lastInsertId();
echo "测试档案 id=$X\n";
$pdo->prepare("INSERT INTO visits (patient_id,doctor_id,doctor_name_snap,status,reg_fee,registered_at,visit_type) VALUES (?,1,'admin','waiting',0,NOW(),'复诊')")->execute([$X]);
$tv = (int)$pdo->lastInsertId();
$tid = (int)$pdo->query('SELECT id FROM patient_tags ORDER BY id LIMIT 1')->fetchColumn();
$tid2 = (int)$pdo->query('SELECT id FROM patient_tags ORDER BY id LIMIT 1 OFFSET 1')->fetchColumn();
echo "测试就诊 id=$tv, 测试标签 tag_id=$tid/$tid2\n";
/* 唯一键冲突测试：同一标签两边都挂；另一个标签只在源档案上 */
$pdo->prepare('INSERT INTO patient_tag_links (patient_id,tag_id) VALUES (?,?)')->execute([$KEEP, $tid]);
$pdo->prepare('INSERT INTO patient_tag_links (patient_id,tag_id) VALUES (?,?)')->execute([$X, $tid]);
$pdo->prepare('INSERT INTO patient_tag_links (patient_id,tag_id) VALUES (?,?)')->execute([$X, $tid2]);
$pdo->prepare("INSERT INTO followup_tasks (patient_id,kind,reason,due_date,status,batch) VALUES (?,?,?,CURDATE(),?,?)")->execute([$X, 'test', '并档测试', 'pending', 'test']);

echo "=== 错误分支 ===\n";
foreach ([[0, $X, '缺参数'], [$KEEP, $KEEP, '同一条'], [$KEEP, 999999, '源不存在'], [999999, $X, '目标不存在']] as [$a, $b, $label]) {
    try { patient_merge($pdo, $a, $b); echo "  $label: 未报错（错）\n"; }
    catch (InvalidArgumentException $e) { echo "  $label: 已拒 → " . $e->getMessage() . "\n"; }
}

echo "=== 合并 ===\n";
$r = patient_merge($pdo, $KEEP, $X);
echo json_encode(['moved' => $r['moved'], 'conflicts' => $r['conflicts'], 'filled' => $r['filled'],
    'allergy_appended' => $r['allergy_appended'], 'sealed' => $r['sealed_card']], JSON_UNESCAPED_UNICODE), "\n";

echo "=== 合并后核对 ===\n";
$st = $pdo->prepare('SELECT id,is_deleted,note,allergy,phone,id_card FROM patients WHERE id=?');
$st->execute([$X]); $s = $st->fetch();
echo "源档案: is_deleted={$s['is_deleted']} note={$s['note']}\n";
$st->execute([$KEEP]); $k = $st->fetch();
echo "保留档案: allergy={$k['allergy']} phone={$k['phone']} id_card={$k['id_card']}\n";
echo '测试就诊归属: ' . $pdo->query("SELECT patient_id FROM visits WHERE id=$tv")->fetchColumn() . "\n";
echo '源档案标签残留: ' . $pdo->query("SELECT COUNT(*) FROM patient_tag_links WHERE patient_id=$X")->fetchColumn() . " (应为0)\n";
echo '保留档案标签数: ' . $pdo->query("SELECT COUNT(*) FROM patient_tag_links WHERE patient_id=$KEEP")->fetchColumn() . " (应为2: 原有1+迁入1)\n";
echo '源档案随访残留: ' . $pdo->query("SELECT COUNT(*) FROM followup_tasks WHERE patient_id=$X")->fetchColumn() . " (应为0)\n";
echo '保留档案就诊数: ' . $pdo->query("SELECT COUNT(*) FROM visits WHERE patient_id=$KEEP")->fetchColumn() . " (应为61)\n";

echo "=== 二次合并应被拒 ===\n";
try { patient_merge($pdo, $KEEP, $X); echo "  未拒（错）\n"; }
catch (InvalidArgumentException $e) { echo "  已拒 → " . $e->getMessage() . "\n"; }

echo "=== 审计链自检 ===\n";
$c = audit_chain_check($pdo);
echo 'ok=' . ($c['ok'] ? 'true' : 'false') . ' broken=' . $c['broken_cnt'] . ' empty_hash=' . $c['empty_hash'] . "\n";

echo "=== 清理 ===\n";
$pdo->exec("DELETE FROM visits WHERE id=$tv");
$pdo->exec("DELETE FROM patient_tag_links WHERE patient_id IN ($KEEP,$X)");
$pdo->exec("DELETE FROM followup_tasks WHERE patient_id=$X");
$pdo->exec("DELETE FROM patients WHERE id=$X");
echo '残留档案: ' . $pdo->query("SELECT COUNT(*) FROM patients WHERE id=$X")->fetchColumn() . "\n";
echo '37号就诊数回到: ' . $pdo->query("SELECT COUNT(*) FROM visits WHERE patient_id=$KEEP")->fetchColumn() . "\n";
