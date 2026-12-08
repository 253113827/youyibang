<?php
/* 有医帮 · 数据导入引擎
 * 能力：表头自动识别 → 逐行指纹查重 → 新数据入库 → 重复跳过 → 异常行留档 → 额外字段冗余保存 → 导入后分析
 * 设计原则：任何一行原始数据都不丢（import_rows.raw_json 全量留档），无法识别的列进 extra_json。
 */

require_once __DIR__ . '/xlsx.php';
require_once __DIR__ . '/archive.php'; /* 建档号生成单点（与实时建档/His导入同一规则） */
require_once __DIR__ . '/labels.php'; /* 姓名快照依赖 labels_doctor_now；本库也可能被脚本单独引入 */
require_once __DIR__ . '/clinical.php'; /* 诊断密文入库：查重指纹必须按明文算，写入才加密 */
require_once __DIR__ . '/phone.php'; /* 手机号密文入库：查重按整号盲索引比，写入时加密并建索引 */
require_once __DIR__ . '/name.php';  /* 姓名/证件密文入库：查重按整值盲索引比（name_h），写入时加密并建索引。
                                      * 这一行不是可选的——本文件第 264/270 行 name_h、第 283 行 name_fields、
                                      * 第 287 行 name_index_sync 都在这里调；少了它上传直接白屏报
                                      * "Call to undefined function name_h()"，一行数据都进不了库。 */

/* ---------------- 字段别名表 ---------------- */
function import_alias_map(): array
{
    return [
        'name'        => ['会员', '姓名', '患者', '患者姓名', '客户', '客户姓名', 'name', '病人', '病人姓名'],
        'date'        => ['日期', '就诊日期', '看诊日期', '时间', 'date'],
        'visit_type'  => ['医生初复诊', '初复诊', '就诊类型', '类型', 'visit_type'],
        'gender'      => ['性别', 'gender'],
        'age'         => ['年龄', 'age'],
        'phone'       => ['手机号', '手机', '电话', '联系电话', '手机号码', 'phone'],
        'diagnosis'   => ['主诊断', '诊断', '中医诊断', 'diagnosis'],
        'reg_fee'     => ['挂号费', '诊金', '挂号'],
        'herb_fee'    => ['草药费', '中药费', '饮片费'],
        'treat_fee'   => ['治疗费', '理疗费'],
        'drug_fee'    => ['西成药费', '药费', '西药费', '成药费'],
        'total_fee'   => ['费用合计', '合计', '总费用', '总金额', '金额'],
        'clinic_name' => ['国医馆名称', '门诊名称', '医馆', '门店'],
        'clinic_id'   => ['国医馆id', '门诊id', '门店id'],
        'doctor_name' => ['医生', '医生姓名', '看诊医生', 'doctor'],
    ];
}

/* ---------------- 表头识别 ---------------- */
function import_detect_mapping(array $headers): array
{
    $alias = import_alias_map();
    $map = [];      // field => colIdx
    $used = [];     // colIdx => field
    $extra = [];    // colIdx => header
    foreach ($headers as $idx => $h) {
        $hTrim = trim((string)$h);
        if ($hTrim === '') continue;
        $low = mb_strtolower($hTrim);
        $hit = null;
        foreach ($alias as $field => $words) {
            if (isset($map[$field])) continue;
            foreach ($words as $w) {
                if ($low === mb_strtolower($w)) { $hit = $field; break 2; }
            }
        }
        if ($hit === null) {
            /* 包含式匹配（如「手机号码（新）」） */
            foreach ($alias as $field => $words) {
                if (isset($map[$field])) continue;
                foreach ($words as $w) {
                    if (mb_strpos($low, mb_strtolower($w)) !== false) { $hit = $field; break 2; }
                }
            }
        }
        if ($hit !== null) { $map[$hit] = $idx; $used[$idx] = $hit; }
        else { $extra[$idx] = $hTrim; }
    }
    $missing = [];
    foreach (['name', 'date'] as $req) if (!isset($map[$req])) $missing[] = $req;
    return ['map' => $map, 'extra' => $extra, 'missing' => $missing, 'headers' => $headers];
}

/* ---------------- 指纹 ---------------- */
/* 主指纹：姓名+手机号+日期+金额+诊断
 * 兜底指纹：不含手机号——用于「库内缺手机号」或「旧号→新号」等来源差异场景，
 *           避免同一笔就诊因手机号字段漂移被重复导入。 */
function import_fingerprint(string $name, string $phone, string $date, $fee, string $diag, bool $withPhone = true): string
{
    $n = trim($name);
    $p = $withPhone ? preg_replace('/\D/', '', $phone) : '';
    $d = substr($date, 0, 10);
    $f = number_format((float)$fee, 2, '.', '');
    $g = trim(preg_replace('/\s+/u', '', $diag));
    return hash('sha256', $n . '|' . $p . '|' . $d . '|' . $f . '|' . $g);
}

/** 现有库内各指纹出现次数（主指纹 + 兜底指纹两套） */
function import_existing_counts(PDO $pdo): array
{
    $sql = "SELECT p.name, COALESCE(p.phone,'') phone, DATE(v.registered_at) d, v.total_fee,
                   COALESCE(r.diagnosis,'') dg
            FROM visits v
            JOIN patients p ON p.id = v.patient_id
            LEFT JOIN opd_records r ON r.visit_id = v.id";
    $full = []; $loose = [];
    /* fetchAll() 而不是直接遍历 statement：遍历走内部 fetch、绕过取数层解密。
     * 下面按 crypt_is_enc() 判断再解，明文/密文两种来源都吃得下，不依赖遍历行为。 */
    foreach ($pdo->query($sql)->fetchAll() as $row) {
        /* 诊断已密文入库，指纹必须按明文算——拿密文算出来的指纹跟新文件的明文指纹对不上，
         * 查重会静默失效（同一行被当成新行重复入库）。解不开的行退回空串，宁可查不出，
         * 不可把密文当诊断去比对。 */
        $dgRaw = (string)$row['dg'];
        $dg = crypt_is_enc($dgRaw) ? (crypt_dec($dgRaw) ?? '') : $dgRaw;
        $fp = import_fingerprint($row['name'], $row['phone'], $row['d'], $row['total_fee'], $dg, true);
        $full[$fp] = ($full[$fp] ?? 0) + 1;
        $fl = import_fingerprint($row['name'], $row['phone'], $row['d'], $row['total_fee'], $dg, false);
        $loose[$fl] = ($loose[$fl] ?? 0) + 1;
    }
    return ['full' => $full, 'loose' => $loose];
}

/* ---------------- 主流程 ---------------- */
function import_run(PDO $pdo, string $file, string $origName, array $opts = []): array
{
    $rows = XlsxReader::rows($file);
    if (!$rows) throw new RuntimeException('表格为空');

    /* 定位表头：前 20 行内找含「姓名/会员」且含「日期」的行 */
    $hdrIdx = null; $headers = [];
    foreach ($rows as $i => $r) {
        if ($i > 20) break;
        $joined = implode('|', array_map(fn($v) => trim((string)$v), $r));
        if ((mb_strpos($joined, '日期') !== false) && (mb_strpos($joined, '姓名') !== false || mb_strpos($joined, '会员') !== false)) {
            $hdrIdx = $i; $headers = $r; break;
        }
    }
    if ($hdrIdx === null) throw new RuntimeException('未找到表头行（需包含「日期」与「姓名/会员」列）');

    $m = import_detect_mapping($headers);
    if ($m['missing']) {
        $cn = ['name' => '姓名/会员', 'date' => '日期'];
        $lack = array_map(fn($x) => $cn[$x] ?? $x, $m['missing']);
        throw new RuntimeException('缺少必要列：' . implode('、', $lack));
    }

    $map = $m['map']; $extraCols = $m['extra'];
    $get = function (array $row, string $field) use ($map) {
        if (!isset($map[$field])) return '';
        $idx = $map[$field];
        return trim((string)($row[$idx] ?? ''));
    };
    /* 日期解析：字符串日期或 Excel 序列号 */
    $getDate = function (array $row) use ($map) {
        if (!isset($map['date'])) return '';
        $raw = trim((string)($row[$map['date']] ?? ''));
        if ($raw === '') return '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) return substr($raw, 0, 10);
        if (preg_match('#^(\d{4})/(\d{1,2})/(\d{1,2})#', $raw, $mm)) {
            return sprintf('%04d-%02d-%02d', $mm[1], $mm[2], $mm[3]);
        }
        if (is_numeric($raw)) {
            $d = XlsxReader::serialToDate($raw);
            if ($d) return $d;
        }
        $ts = strtotime($raw);
        return $ts ? date('Y-m-d', $ts) : '';
    };

    $doctorId = (int)($pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn() ?: 1);

    $exist = import_existing_counts($pdo);
    $seen = [];
    $seenL = [];

    $stP = $pdo->prepare("SELECT id FROM patients WHERE name_h=? AND phone_h=? LIMIT 1"); /* 姓名走盲索引：加密后 name=? 永不命中 */
    $stInsP = $pdo->prepare("INSERT INTO patients (name, name_h, gender, age, phone, phone_h, source, member_level, created_at) VALUES (?,?,?,?,?,?,?,?,?)");
    /* 建档号的 UPDATE 已收到 lib/archive.php 的 archive_assign()，这里不再自己 prepare 一份 */
    /* doctor_name_snap：导入的历史就诊也存一份当时的名字。导入时能拿到的只有"导入那一刻"的名字
     * （原始纸质件上的名字不在文件里），所以这份快照是"导入时的名字"，不是"当年接诊时的名字"——
     * 口径如实，不假装它是原始凭证。 */
    $stV = $pdo->prepare("INSERT INTO visits (patient_id, doctor_id, status, reg_fee, herb_fee, treat_fee, drug_fee, total_fee, visit_type, clinic_name, clinic_id, source, registered_at, finished_at, extra_json, doctor_name_snap) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $stR = $pdo->prepare("INSERT INTO opd_records (visit_id, diagnosis, dx_chronic) VALUES (?,?,?)");

    $stBatch = $pdo->prepare("INSERT INTO import_batches (filename, file_sha, file_size, sheet, headers_json, mapping_json, status, created_at) VALUES (?,?,?,?,?,?,?,NOW())");
    $stBatch->execute([
        $origName, hash_file('sha256', $file), filesize($file), 'sheet1',
        json_encode($headers, JSON_UNESCAPED_UNICODE), json_encode(['map' => $map, 'extra' => $extraCols], JSON_UNESCAPED_UNICODE),
        'running',
    ]);
    $batchId = (int)$pdo->lastInsertId();

    $stRow = $pdo->prepare("INSERT INTO import_rows (batch_id, row_no, fingerprint, status, reason, patient_id, visit_id, raw_json, extra_json) VALUES (?,?,?,?,?,?,?,?,?)");

    $res = [
        'batch_id' => $batchId, 'filename' => $origName,
        'rows_total' => 0, 'rows_new' => 0, 'rows_dup' => 0, 'rows_invalid' => 0,
        'fee_new' => 0.0, 'new_patients' => 0, 'matched_patients' => 0,
        'extra_fields' => array_values($extraCols), 'invalid_rows' => [], 'diag_top' => [],
        'headers' => array_values(array_filter(array_map(fn($v) => trim((string)$v), $headers), fn($v) => $v !== '')),
        'mapping' => [],
    ];
    foreach ($map as $f => $idx) $res['mapping'][$f] = trim((string)($headers[$idx] ?? ''));

    $pCache = [];
    $firstLast = [];
    $diagCount = [];

    $pdo->beginTransaction();
    try {
        for ($i = $hdrIdx + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $rowNo = $i + 1;
            /* 全空行静默跳过（表尾常见），不计入统计也不留档 */
            $nonEmpty = false;
            foreach ($row as $v) { if (trim((string)$v) !== '') { $nonEmpty = true; break; } }
            if (!$nonEmpty) continue;
            $res['rows_total']++;
            $rawJson = json_encode(array_map(fn($v) => (string)$v, $row), JSON_UNESCAPED_UNICODE);
            /* 额外字段：原样保留 */
            $extraJson = [];
            foreach ($extraCols as $ci => $hname) {
                $v = trim((string)($row[$ci] ?? ''));
                if ($v !== '') $extraJson[$hname] = $v;
            }
            $extraStr = $extraJson ? json_encode($extraJson, JSON_UNESCAPED_UNICODE) : null;

            $name = $get($row, 'name');
            $date = $getDate($row);
            if ($name === '' || $date === '') {
                $reason = $name === '' ? '缺少姓名' : '日期无法解析';
                $res['rows_invalid']++;
                if (count($res['invalid_rows']) < 50) {
                    /* 预览只取有值的列，避免空列被 " / " 分隔符堆成一串噪音 */
                    $pv = [];
                    foreach ($row as $v) {
                        $s = trim((string)$v);
                        if ($s !== '') $pv[] = $s;
                        if (count($pv) >= 6) break;
                    }
                    $res['invalid_rows'][] = ['row_no' => $rowNo, 'reason' => $reason, 'preview' => mb_substr(implode(' | ', $pv), 0, 80)];
                }
                $stRow->execute([$batchId, $rowNo, null, 'invalid', $reason, null, null, $rawJson, $extraStr]);
                continue;
            }

            $phoneRaw = $get($row, 'phone');
            preg_match_all('/\d{11}/', $phoneRaw, $mm);
            $phone = $mm[0] ? end($mm[0]) : preg_replace('/\D/', '', $phoneRaw);
            $gender = in_array($get($row, 'gender'), ['男', '女'], true) ? $get($row, 'gender') : '未知';
            $age = (int)round((float)$get($row, 'age'));
            $diag = $get($row, 'diagnosis');
            $reg = (float)$get($row, 'reg_fee');
            $herb = (float)$get($row, 'herb_fee');
            $treat = (float)$get($row, 'treat_fee');
            $drug = (float)$get($row, 'drug_fee');
            $total = $get($row, 'total_fee') !== '' ? (float)$get($row, 'total_fee') : ($reg + $herb + $treat + $drug);

            $fp = import_fingerprint($name, $phone, $date, $total, $diag, true);
            $fl = import_fingerprint($name, $phone, $date, $total, $diag, false);
            $seen[$fp] = ($seen[$fp] ?? 0) + 1;
            $seenL[$fl] = ($seenL[$fl] ?? 0) + 1;
            $already = $exist['full'][$fp] ?? 0;
            $alreadyL = $exist['loose'][$fl] ?? 0;
            $isDup = ($seen[$fp] <= $already) || ($alreadyL > 0 && $seenL[$fl] <= $alreadyL);
            if ($isDup) {
                $res['rows_dup']++;
                $why = ($seen[$fp] <= $already)
                    ? '库内已存在同姓名+手机+同日+同金额+同诊断记录'
                    : '库内已存在同姓名+同日+同金额+同诊断记录（手机号字段不一致，兜底判重）';
                $stRow->execute([$batchId, $rowNo, $fp, 'dup', $why, null, null, $rawJson, $extraStr]);
                continue;
            }

            /* 患者匹配/新建 */
            $key = $name . '|' . $phone;
            if (!isset($pCache[$key])) {
                $stP->execute([name_h($name), phone_h($phone)]);
                $pid = (int)($stP->fetchColumn() ?: 0);
                if (!$pid && $phone !== '') {
                    /* 兜底：同名且库内手机号为空，且这样的记录只有一条时才认作同一人；
                       命中后顺便把来源里的手机号补进档案（数据补全） */
                    $stL = $pdo->prepare("SELECT id FROM patients WHERE name_h=? AND COALESCE(phone_h,'')='' LIMIT 2");
                    $stL->execute([name_h($name)]);
                    $cand = $stL->fetchAll(PDO::FETCH_COLUMN);
                    if (count($cand) === 1) {
                        $pid = (int)$cand[0];
                        $pf = phone_fields($phone);
                        $pdo->prepare("UPDATE patients SET phone=?, phone_h=? WHERE id=?")->execute([$pf['phone'], $pf['phone_h'], $pid]);
                        phone_index_sync($pdo, $pid, $phone);
                    }
                }
                if (!$pid) {
                    $estYear = (int)substr($date, 0, 4) - $age;
                    $birth = ($estYear > 1900 && $estYear < 2030) ? sprintf('%04d-01-01', $estYear) : null;
                    $pf = phone_fields($phone);
                    $nf = name_fields($name); /* 姓名与盲索引同一次写入（见 lib/name.php） */
                    $stInsP->execute([$nf['name'], $nf['name_h'], $gender, (string)$age, $pf['phone'], $pf['phone_h'], 'HIS导入', '普通', $date . ' 09:00:00']);
                    $pid = (int)$pdo->lastInsertId();
                    phone_index_sync($pdo, $pid, $phone);
                    name_index_sync($pdo, $pid, $name);
                    archive_assign($pdo, $pid, ['birthdate' => $birth, 'birthdate_est' => $birth ? 1 : 0]); /* 建档号单点 */
                    $res['new_patients']++;
                } else {
                    $res['matched_patients']++;
                }
                $pCache[$key] = $pid;
            }
            $pid = $pCache[$key];

            /* 同日按序错峰生成就诊时间 */
            static $daySeq = [];
            $daySeq[$date] = ($daySeq[$date] ?? 0) + 1;
            $off = min(($daySeq[$date] - 1) * 4, 600);
            $ts = strtotime($date . ' 08:30:00') + $off * 60;
            $regAt = date('Y-m-d H:i:s', $ts);
            $finAt = date('Y-m-d H:i:s', $ts + 1800);

            $vt = in_array($get($row, 'visit_type'), ['初诊', '复诊'], true) ? $get($row, 'visit_type') : '未知';
            $stV->execute([
                $pid, $doctorId, 'done', $reg, $herb, $treat, $drug, $total, $vt,
                $get($row, 'clinic_name') ?: null, (int)$get($row, 'clinic_id') ?: null,
                'his', $regAt, $finAt, $extraStr,
                labels_doctor_now($pdo, (int)$doctorId),
            ]);
            $vid = (int)$pdo->lastInsertId();
            if ($diag !== '') {
                /* 诊断密文入库，并按明文算派生慢病标记（与接诊保存同一套口径，见 lib/clinical.php） */
                $cd = clinical_enc_fields(['diagnosis' => $diag]);
                $stR->execute([$vid, $cd['diagnosis'], $cd['dx_chronic']]);
            }

            $res['rows_new']++;
            $res['fee_new'] += $total;
            $diagCount[$diag] = ($diagCount[$diag] ?? 0) + 1;
            if (!isset($firstLast[$pid])) $firstLast[$pid] = [$regAt, $regAt];
            else { if ($regAt < $firstLast[$pid][0]) $firstLast[$pid][0] = $regAt; if ($regAt > $firstLast[$pid][1]) $firstLast[$pid][1] = $regAt; }

            $stRow->execute([$batchId, $rowNo, $fp, 'new', null, $pid, $vid, $rawJson, $extraStr]);
        }

        $stUpd = $pdo->prepare("UPDATE patients SET first_visit_at=LEAST(COALESCE(first_visit_at,?), ?), last_visit_at=GREATEST(COALESCE(last_visit_at,?), ?) WHERE id=?");
        foreach ($firstLast as $pid => $fl) $stUpd->execute([$fl[0], $fl[0], $fl[1], $fl[1], $pid]);

        $stFin = $pdo->prepare("UPDATE import_batches SET rows_total=?, rows_new=?, rows_dup=?, rows_invalid=?, rows_extra=?, fee_new=?, new_patients=?, status='done', finished_at=NOW() WHERE id=?");
        $stFin->execute([
            $res['rows_total'], $res['rows_new'], $res['rows_dup'], $res['rows_invalid'],
            count($res['extra_fields']), $res['fee_new'], $res['new_patients'], $batchId,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        $pdo->prepare("UPDATE import_batches SET status='failed', note=? WHERE id=?")->execute([$e->getMessage(), $batchId]);
        throw $e;
    }

    arsort($diagCount);
    $res['diag_top'] = array_slice(array_map(fn($k, $v) => ['d' => $k, 'c' => $v], array_keys($diagCount), $diagCount), 0, 8);
    $res['fee_new'] = round($res['fee_new'], 2);

    /* 导入后库内现状（对比分析） */
    $tot = $pdo->query("SELECT
        (SELECT COUNT(*) FROM patients WHERE is_deleted=0) patients,
        (SELECT COUNT(*) FROM visits) visits,
        (SELECT COALESCE(SUM(total_fee),0) FROM visits) revenue,
        (SELECT MIN(registered_at) FROM visits) first_at,
        (SELECT MAX(registered_at) FROM visits) last_at")->fetch();
    $res['totals'] = [
        'patients' => (int)$tot['patients'], 'visits' => (int)$tot['visits'],
        'revenue' => round((float)$tot['revenue'], 2), 'first_at' => $tot['first_at'], 'last_at' => $tot['last_at'],
    ];
    return $res;
}

/* ---------------- 历史与明细 ---------------- */
function import_history(PDO $pdo, int $limit = 50): array
{
    /* PDO 默认把占位符按字符串绑定，MySQL 不接受 LIMIT '50'，故用整数拼接 */
    $st = $pdo->prepare("SELECT id, filename, file_size, rows_total, rows_new, rows_dup, rows_invalid, rows_extra, fee_new, new_patients, status, note, created_at, finished_at FROM import_batches ORDER BY id DESC LIMIT " . (int)$limit);
    $st->execute();
    return $st->fetchAll();
}

/* 批次回看：把已落库的批次还原成「导入结果」结构，供 upload.php?batch=N 复现当时的结果页 */
function import_batch_replay(PDO $pdo, int $batchId): array
{
    $st = $pdo->prepare("SELECT * FROM import_batches WHERE id=? LIMIT 1");
    $st->execute([$batchId]);
    $b = $st->fetch();
    if (!$b) return [];

    $headers = json_decode((string)($b['headers_json'] ?? '[]'), true) ?: [];
    /* mapping_json 存的是结构化索引 {"map":{字段:列号},"extra":{列号:表头}}，
       回看时要还原成上传结果里 {字段: 表头} 的形态，否则前端映射表会显示成乱码 */
    $raw = json_decode((string)($b['mapping_json'] ?? '{}'), true) ?: [];
    $mapping = [];
    if (isset($raw['map']) && is_array($raw['map'])) {
        foreach ($raw['map'] as $f => $idx) {
            $h = $headers[(int)$idx] ?? null;
            if ($h !== null) $mapping[(string)$f] = (string)$h;
        }
    } else {
        $mapping = is_array($raw) ? $raw : [];
    }

    /* 额外字段：优先用 mapping_json 里的 extra 映射，退化为扫描留档行 */
    $extra = [];
    if (isset($raw['extra']) && is_array($raw['extra'])) {
        foreach ($raw['extra'] as $idx => $h) $extra[(string)$h] = 1;
    } else {
        $stE = $pdo->prepare("SELECT extra_json FROM import_rows WHERE batch_id=? AND extra_json IS NOT NULL LIMIT 5000");
        $stE->execute([$batchId]);
        foreach ($stE->fetchAll(PDO::FETCH_COLUMN) as $ej) {
            $o = json_decode((string)$ej, true);
            if (is_array($o)) foreach ($o as $k => $v) $extra[(string)$k] = 1;
        }
    }

    /* 异常行：保留行号、原因与原始内容预览 */
    $invalid = [];
    $stI = $pdo->prepare("SELECT row_no, reason, raw_json FROM import_rows WHERE batch_id=? AND status='invalid' ORDER BY row_no LIMIT 100");
    $stI->execute([$batchId]);
    foreach ($stI->fetchAll() as $r) {
        $raw = json_decode((string)($r['raw_json'] ?? '[]'), true);
        $pv = [];
        if (is_array($raw)) {
            foreach ($raw as $v) {
                $s = trim((string)$v);
                if ($s !== '') $pv[] = $s;
                if (count($pv) >= 6) break;
            }
        }
        $invalid[] = ['row_no' => (int)$r['row_no'], 'reason' => (string)$r['reason'], 'preview' => mb_substr(implode(' | ', $pv), 0, 80)];
    }

    return [
        'batch_id' => (int)$b['id'],
        'filename' => (string)$b['filename'],
        'rows_total' => (int)$b['rows_total'],
        'rows_new' => (int)$b['rows_new'],
        'rows_dup' => (int)$b['rows_dup'],
        'rows_invalid' => (int)$b['rows_invalid'],
        'fee_new' => (float)$b['fee_new'],
        'new_patients' => (int)$b['new_patients'],
        'matched_patients' => 0,
        'extra_fields' => array_keys($extra),
        'invalid_rows' => $invalid,
        'diag_top' => [],
        'headers' => $headers,
        'mapping' => $mapping,
        'totals' => null,      /* 回看时不给库内现状，前端按需隐藏 */
        'replay' => true,
    ];
}

function import_batch_rows(PDO $pdo, int $batchId, string $status = '', int $limit = 200): array

{
    $sql = "SELECT row_no, status, reason, fingerprint, raw_json, extra_json FROM import_rows WHERE batch_id=?";
    $params = [$batchId];
    if ($status !== '') { $sql .= ' AND status=?'; $params[] = $status; }
    $sql .= ' ORDER BY row_no LIMIT ' . (int)$limit;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}
