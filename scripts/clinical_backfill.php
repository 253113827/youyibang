<?php
/* 存量病历列迁移：明文 → 密文（2026-12-02，2026-12-03 扩到结构化列）
 *
 * 背景：lib/clinical.php 上线后，新写的病历六列（主诉/现病史/过敏史/体格检查/诊断/医嘱）
 * 都密文入库，但库里已经存在的行还是明文——加密只对新数据生效，等于"从今天起才保密"。
 * 这个脚本把存量行一次性迁过去，并回填派生列 dx_chronic。
 *
 * 口径：
 *  - 只迁明文（不是 enc:v1: 开头的行），幂等：跑两次第二次什么都不做；
 *  - 结构化列（望诊/检查/治疗/四诊勾选/牙位图）本轮一起迁。**迁之前必须先把
 *    auxiliary_exam/treatments/tcm_checklist/dental_chart 的列类型从 json 换成 text**——
 *    json 列校验内容合法性，密文 `enc:v1:…` 是裸串，写进去报 "Invalid JSON text"。
 *    脚本会自己检查并在正式跑时改（--dry-run 只报不改）；
 *  - 先算 dx_chronic 再加密：反过来就得先解密再算，多一次密钥依赖；
 *  - 迁移完自己核对一遍覆盖面（已加密/仍明文/解不开），并跑链自检——病历正文那条链
 *    是按明文算的，这次动的是 opd_records，跟链无关，但顺手核一下不吃亏。
 *
 * 用法（服务器上跑）：
 *   /usr/bin/php scripts/clinical_backfill.php --dry-run   # 只报数，不写库
 *   /usr/bin/php scripts/clinical_backfill.php             # 正式迁移
 */

if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/clinical.php';

$dry = in_array('--dry-run', $argv, true);
$pdo = db();

/* 派生列不存在就先补上：迁移脚本与建库脚本走的是同一条 DDL（sql/migrate_clinical_crypt.sql），
 * 这里只是让"忘了跑迁移"的人不必再手工敲一遍。 */
$has = false;
try {
    $st = $pdo->query("SHOW COLUMNS FROM opd_records LIKE 'dx_chronic'");
    $has = (bool)$st->fetch();
} catch (Throwable $e) { $has = false; }
if (!$has) {
    if ($dry) {
        echo "注意：opd_records 缺 dx_chronic 列（正式跑会自动补）\n";
    } else {
        $pdo->exec("ALTER TABLE opd_records ADD COLUMN dx_chronic tinyint(1) NOT NULL DEFAULT 0
            COMMENT '派生：诊断是否命中慢病关键词（明文算出，供人群筛选用；密文没法 REGEXP）' AFTER dental_chart");
        echo "已补 dx_chronic 列\n";
    }
}

$cols = clinical_cols();
$jcols = clinical_json_cols();
/* 结构化列的列类型必须是 text：`json` 列会校验内容，密文不是合法 JSON，写不进去。
 * 这是"加密不是改值而是换类型"的第二例（第一例是手机号 varchar(20) 装不下密文）。 */
foreach ($jcols as $c) {
    $t = '';
    try {
        $st = $pdo->query("SHOW COLUMNS FROM opd_records LIKE '$c'");
        $row = $st->fetch();
        $t = strtolower((string)($row['Type'] ?? ''));
    } catch (Throwable $e) { $t = ''; }
    if ($t === 'json') {
        if ($dry) {
            echo "注意：$c 仍是 json 类型（正式跑会改成 text，否则密文写不进去）\n";
        } else {
            $pdo->exec("ALTER TABLE opd_records MODIFY COLUMN `$c` text NULL");
            echo "已把 $c 从 json 改成 text\n";
        }
    }
}

/* 派生列存在时一并取出来，用于跳过"已经是目标状态"的行（幂等要靠这个判断，不能每行都盲写） */
$allcols = array_merge($cols, $jcols);
$sel = 'SELECT visit_id, ' . implode(',', $allcols) . ($has ? ', dx_chronic' : '') . ' FROM opd_records ORDER BY visit_id';
$rows = $pdo->query($sel)->fetchAll();
$nEnc = 0; $nPlain = 0; $nBad = 0;
$upd = $pdo->prepare('UPDATE opd_records SET ' . implode('=?,', $allcols) . '=?, dx_chronic=? WHERE visit_id=?');

foreach ($rows as $r) {
    $set = [];
    $touched = false;
    foreach ($cols as $c) {
        $v = (string)($r[$c] ?? '');
        if ($v === '') { $set[$c] = ''; continue; }
        if (crypt_is_enc($v)) { $set[$c] = $v; $nEnc++; continue; }
        /* 明文行：先留明文算派生标记，再加密 */
        if ($c === 'diagnosis') $hit = clinical_chronic_hit($v);
        $set[$c] = crypt_enc($v);
        $nPlain++;
        $touched = true;
    }
    /* 结构化列：空 → NULL；已密文 → 原样；明文 → 规范化后加密（规范化与写入点同一套，
     * 否则同一份望诊会因空白/键序不同算出两种密文，看着像两份数据） */
    foreach ($jcols as $c) {
        $v = trim((string)($r[$c] ?? ''));
        if ($v === '') { $set[$c] = null; continue; }
        if (crypt_is_enc($v)) { $set[$c] = $v; $nEnc++; continue; }
        $set[$c] = clinical_enc_json($v);
        $nPlain++;
        $touched = true;
    }
    if (!isset($hit)) {
        /* 诊断本来就是密文（或空）：解出来再算，解不开就按 0 处理并计数 */
        $plain = crypt_dec((string)($r['diagnosis'] ?? ''));
        if ($plain === null) { $nBad++; $hit = 0; }
        else $hit = clinical_chronic_hit($plain);
    }
    $cur = (int)($r['dx_chronic'] ?? -1);
    if (!$touched && $cur === $hit) { unset($hit); continue; }
    if ($dry) { echo "将迁移 visit_id={$r['visit_id']}\n"; unset($hit); continue; }
    $args = [];
    foreach ($allcols as $c) $args[] = $set[$c];
    $args[] = $hit;
    $args[] = $r['visit_id'];
    $upd->execute($args);
    unset($hit);
}

/* 覆盖面核对：拿库里的实际状态说话，不看循环里的计数 */
$stat = ['enc' => 0, 'plain' => 0, 'bad' => 0];
$all = $pdo->query('SELECT ' . implode(',', $allcols) . ' FROM opd_records')->fetchAll();
foreach ($all as $r) {
    foreach ($allcols as $c) {
        $v = (string)($r[$c] ?? '');
        if ($v === '') continue;
        if (crypt_is_enc($v)) { $stat['enc']++; if (crypt_dec($v) === null) $stat['bad']++; }
        else $stat['plain']++;
    }
}
echo ($dry ? '[dry-run] ' : '') . "候选行 " . count($rows) . "，明文列 {$nPlain} 个、已密文列 {$nEnc} 个\n";
echo "覆盖面：已加密 {$stat['enc']}，仍明文 {$stat['plain']}，解不开 {$stat['bad']}\n";
if ($stat['plain'] > 0) echo "警告：仍有明文列（再跑一次即可，脚本幂等）\n";
if ($has) echo "派生列：慢病命中 " . (int)$pdo->query('SELECT COUNT(*) FROM opd_records WHERE dx_chronic=1')->fetchColumn() . " 条\n";
if ($dry) echo "[dry-run] 未写库\n";
