<?php
require_once '/www/wwwroot/youyibang.com/config.php';
require_once '/www/wwwroot/youyibang.com/lib/merge.php';
$pdo = db();
echo "--- 合并前 rx_check_logs 全表 ---\n";
foreach ($pdo->query('SELECT id,visit_id,patient_id,created_at FROM rx_check_logs ORDER BY id')->fetchAll() as $r) {
    echo "  id={$r['id']} visit={$r['visit_id']} patient={$r['patient_id']} {$r['created_at']}\n";
}
$pdo->exec("INSERT INTO patients (name,phone,archive_no,clinic_id) VALUES ('诊断测试','19900000001','OPD_T3',0)");
$X = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO visits (patient_id,doctor_id,doctor_name_snap,status,reg_fee,registered_at,visit_type) VALUES ($X,1,'admin','waiting',0,NOW(),'初诊')");
$v = (int)$pdo->lastInsertId();
/* 造一条处方校验留痕，验证这类"日志型"引用也能跟着改挂 */
$pdo->exec("INSERT INTO rx_check_logs (visit_id,patient_id,items_cnt,stop_cnt,warn_cnt,detail,uid,uname) VALUES ($v,$X,1,0,0,'[]',1,'admin')");
echo "测试档案=$X 就诊=$v\n";
echo "--- 合并前 源档案引用 ---\n";
foreach (['visits','rx_check_logs','followup_tasks','patient_tag_links'] as $t) {
    echo "  $t: " . $pdo->query("SELECT COUNT(*) FROM $t WHERE patient_id=$X")->fetchColumn() . "\n";
}
$r = patient_merge($pdo, 37, $X);
echo "moved=" . json_encode($r['moved']) . "\n";
echo "--- 合并后 rx_check_logs 全表 ---\n";
foreach ($pdo->query('SELECT id,visit_id,patient_id,created_at FROM rx_check_logs ORDER BY id')->fetchAll() as $r2) {
    echo "  id={$r2['id']} visit={$r2['visit_id']} patient={$r2['patient_id']} {$r2['created_at']}\n";
}
echo "--- 清场 ---\n";
$pdo->exec("DELETE FROM visits WHERE id=$v");
$pdo->exec("DELETE FROM rx_check_logs WHERE visit_id=$v");
$pdo->exec("DELETE FROM patients WHERE id=$X");
echo "37号就诊数: " . $pdo->query('SELECT COUNT(*) FROM visits WHERE patient_id=37')->fetchColumn() . "\n";
