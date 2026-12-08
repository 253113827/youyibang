<?php
/* 有医帮 · 历史就诊流水导入（CLI）
 * 数据源：/tmp/yyb_import/visits.csv（由「医生看诊信息统计表_20261124.xlsx」导出，3229 条）
 * 行为：按 姓名+手机号 建/匹配患者档案 → 写 visits + opd_records（诊断）→ 回填患者首末就诊
 * 幂等：每次先删除 source='his' 的就诊与对应病历，再重建。
 * 用法：php import_his.php
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php'; /* 必须是 ../config.php：scripts/ 下没有 config.php，
                                         * 写成 '/config.php' 会在 require 阶段直接致命错误，
                                         * 脚本一行都跑不到（这个脚本此前就一直是这样死的）。 */
require_once __DIR__ . '/../lib/archive.php'; /* 建档号生成单点 */
require_once __DIR__ . '/../lib/labels.php'; /* 姓名快照依赖 labels_doctor_now */
require_once __DIR__ . '/../lib/clinical.php'; /* 诊断密文入库（与接诊保存同一套口径） */
require_once __DIR__ . '/../lib/phone.php'; /* 手机号密文入库 + 盲索引（查重按整号盲索引比） */
require_once __DIR__ . '/../lib/name.php';  /* 姓名密文入库 + 盲索引：与在线导入同一套口径 */
$pdo = db();

$CSV = '/tmp/yyb_import/visits.csv';
if (!is_file($CSV)) { exit("CSV 不存在: $CSV\n"); }

$fh = fopen($CSV, 'r');
$hdr = fgetcsv($fh);
$cols = array_flip($hdr);
foreach (['date','visit_type','name','gender','age','phone','diagnosis','reg_fee','herb_fee','total_fee'] as $k) {
    if (!isset($cols[$k])) { exit("CSV 缺少列: $k\n"); }
}

/* 清理旧导入（幂等） */
$oldIds = $pdo->query("SELECT id FROM visits WHERE source='his'")->fetchAll(PDO::FETCH_COLUMN);
if ($oldIds) {
    $in = implode(',', array_map('intval', $oldIds));
    $pdo->exec("DELETE FROM opd_records WHERE visit_id IN ($in)");
    $pdo->exec("DELETE FROM prescriptions WHERE visit_id IN ($in)");
    $pdo->exec("DELETE FROM visit_images WHERE visit_id IN ($in)");
    $pdo->exec("DELETE FROM visits WHERE id IN ($in)");
    echo "清理旧导入就诊 " . count($oldIds) . " 条\n";
}

$doctorId = (int)($pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn() ?: 1);
$clinicName = ''; $clinicId = null;

/* 患者缓存：name|phone → id */
$pCache = [];
$stP = $pdo->prepare("SELECT id, birthdate FROM patients WHERE name_h=? AND phone_h=? LIMIT 1");
$stIns = $pdo->prepare("INSERT INTO patients (name, name_h, gender, age, phone, phone_h, source, member_level, created_at) VALUES (?,?,?,?,?,?,?,?,?)");
$stArc = $pdo->prepare("UPDATE patients SET archive_no=? WHERE id=?");
$stV = $pdo->prepare("INSERT INTO visits (patient_id, doctor_id, status, reg_fee, herb_fee, treat_fee, drug_fee, total_fee, visit_type, clinic_name, clinic_id, source, registered_at, finished_at, doctor_name_snap) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
$stR = $pdo->prepare("INSERT INTO opd_records (visit_id, diagnosis, dx_chronic) VALUES (?,?,?)");

$daySeq = [];   // 同一日期内序号，用于生成时间
$nPat = 0; $nVis = 0; $skip = 0;
$firstLast = []; // pid => [first, last]

$pdo->beginTransaction();
while (($row = fgetcsv($fh)) !== false) {
    if (count($row) < count($hdr)) { $skip++; continue; }
    $get = fn($k) => trim((string)($row[$cols[$k]] ?? ''));
    $name = $get('name'); if ($name === '') { $skip++; continue; }

    /* 手机号清洗：只取最后一段 11 位数字（原表存在「旧号→新号」写法） */
    $rawPhone = $get('phone');
    preg_match_all('/\d{11}/', $rawPhone, $mm);
    $phone = $mm[0] ? end($mm[0]) : preg_replace('/\D/', '', $rawPhone);

    $gender = in_array($get('gender'), ['男','女'], true) ? $get('gender') : '未知';
    $age = (int)round((float)$get('age'));
    $dateStr = substr($get('date'), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) { $skip++; continue; }

    $key = $name . '|' . $phone;
    if (!isset($pCache[$key])) {
        $stP->execute([name_h($name), phone_h($phone)]); /* 姓名走盲索引：加密后 name=? 永不命中 */
        $pid = (int)($stP->fetchColumn() ?: 0);
        if (!$pid) {
            /* 出生日期按「就诊年份-年龄」推算，标记 birthdate_est=1 */
            $estYear = (int)substr($dateStr, 0, 4) - $age;
            $birth = ($estYear > 1900 && $estYear < 2030) ? sprintf('%04d-01-01', $estYear) : null;
            $pf = phone_fields($phone);
            $nf = name_fields($name);
            $stIns->execute([$nf['name'], $nf['name_h'], $gender, (string)$age, $pf['phone'], $pf['phone_h'], 'HIS导入', '普通', $dateStr . ' 09:00:00']);
            $pid = (int)$pdo->lastInsertId();
            phone_index_sync($pdo, $pid, $phone);
            name_index_sync($pdo, $pid, $name);
            archive_assign($pdo, $pid, ['birthdate' => $birth, 'birthdate_est' => $birth ? 1 : 0]); /* 建档号单点 */
            $nPat++;
        }
        $pCache[$key] = $pid;
    }
    $pid = $pCache[$key];

    $clinicName = $get('clinic') ?: $clinicName;
    $clinicId = (int)($get('clinic_id') ?: 0) ?: $clinicId;

    $daySeq[$dateStr] = ($daySeq[$dateStr] ?? 0) + 1;
    $minuteOffset = min(($daySeq[$dateStr] - 1) * 4, 600); // 同日内按顺序错开 4 分钟，最长到 19:00
    $ts = strtotime($dateStr . ' 08:30:00') + $minuteOffset * 60;
    $regAt = date('Y-m-d H:i:s', $ts);
    $finAt = date('Y-m-d H:i:s', $ts + 1800);

    $vt = in_array($get('visit_type'), ['初诊','复诊'], true) ? $get('visit_type') : '未知';
    $stV->execute([
        $pid, $doctorId, 'done',
        (float)$get('reg_fee'), (float)$get('herb_fee'), (float)$get('treat_fee'), (float)$get('drug_fee'), (float)$get('total_fee'),
        $vt, $clinicName ?: null, $clinicId ?: null, 'his', $regAt, $finAt,
        labels_doctor_now($pdo, (int)$doctorId)   /* 导入时能拿到的名字，非当年原始名字 */
    ]);
    $vid = (int)$pdo->lastInsertId();
    $diag = $get('diagnosis');
    if ($diag !== '') {
        /* 诊断密文入库 + 派生慢病标记（口径见 lib/clinical.php） */
        $cd = clinical_enc_fields(['diagnosis' => $diag]);
        $stR->execute([$vid, $cd['diagnosis'], $cd['dx_chronic']]);
    }
    $nVis++;

    if (!isset($firstLast[$pid])) { $firstLast[$pid] = [$regAt, $regAt]; }
    else { $firstLast[$pid][1] = $regAt; }
}
$pdo->commit();
fclose($fh);

$stUpd = $pdo->prepare("UPDATE patients SET first_visit_at=?, last_visit_at=? WHERE id=?");
foreach ($firstLast as $pid => $fl) { $stUpd->execute([$fl[0], $fl[1], $pid]); }

/* 已有患者（非导入）也回填首末就诊 */
$pdo->exec("UPDATE patients p SET
  first_visit_at = (SELECT MIN(v.registered_at) FROM visits v WHERE v.patient_id=p.id),
  last_visit_at  = (SELECT MAX(v.registered_at) FROM visits v WHERE v.patient_id=p.id)
  WHERE EXISTS (SELECT 1 FROM visits v WHERE v.patient_id=p.id)");

echo "完成：新增患者 " . $nPat . "，写入就诊 " . $nVis . "，跳过 " . $skip . "\n";
$row = $pdo->query("SELECT (SELECT COUNT(*) FROM patients) p, (SELECT COUNT(*) FROM visits WHERE source='his') v, (SELECT COUNT(*) FROM opd_records) r")->fetch();
echo "现有：患者 {$row['p']}，HIS就诊 {$row['v']}，病历 {$row['r']}\n";
