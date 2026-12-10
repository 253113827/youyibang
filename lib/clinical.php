<?php
/* 门诊病历自由文本字段的库内加密（存储保密性的第二段）。
 *
 * 为什么要有这一段：`records`/`emr_records` 的 `content_md` 已经是密文了，但接诊页存的
 * `opd_records` 里，主诉/现病史/体格检查/过敏史/诊断/医嘱还是明文——而这六个字段恰恰是
 * "一眼看穿这个人得了什么病"的字段（HIV、精神科诊断、皮肤病、传染病…）。拿到库文件、
 * 拿到备份、或者只是用库账号连上去看一眼的人，都能直接读出来。加密正文而不加密诊断，
 * 等于把病历锁了却把诊断贴在门上。
 *
 * 口径（三条，写进 docs/architecture.md 第四十四章）：
 *   1) 加密范围就是这六列：chief_complaint / present_illness / allergy_history /
 *      physical_exam / diagnosis / notes。加密走 lib/crypt.php 的同一套 AES-256-GCM，
 *      密钥同一把（`/www/backup/yyb_keys/data.key`），不另开一套密钥管理。
 *   2) JSON 列（inspection 望诊 / auxiliary_exam 检查 / treatments 治疗 / tcm_checklist 四诊勾选 /
 *      dental_chart 牙位图）也加密，口径见第四十七章。难点不是加密本身，而是两件事：
 *      a) 这几列原先有 4 个是 MySQL `json` 类型——`json` 列会校验内容合法性，而密文
 *         `enc:v1:…` 是裸串、不是合法 JSON，直接写会报 "Invalid JSON text"。
 *         所以加密的前提是先把列类型换成 `text`（迁移脚本里做）。加密不是"改值"，是"换类型"。
 *      b) 它们要被 `json_decode` 消费。读侧因此必须解回**明文 JSON 串**（不是解成数组），
 *         下游 `json_decode` 一行不用改——把形态改了，三十几处消费点就得跟着改，
 *         漏一处就是"病历看着正常但望诊/牙位全空"，而且不报错。
 *      边界照实写：姓名/身份证仍明文、处方明细仍明文，不宣称"病历全字段加密"。
 *   3) 加密之后 SQL 就没法对这几列做运算了（REGEXP / SUBSTRING_INDEX / GROUP BY 全废），
 *      所以凡是"要用诊断做判断"的地方，一律改成：明文在 PHP 里算 → 结果落一个派生列。
 *      `dx_chronic` 就是这样一个派生列：由明文诊断算出"是否命中慢病关键词"的 0/1，
 *      只泄露"是不是慢病"，不泄露病名，够 lib/followup.php 的慢病失访人群筛人用。
 *      派生列必须与密文同一次写入，否则改诊断而派生列不更新 → 人群口径悄悄错。
 */

require_once __DIR__ . '/crypt.php';

/* 加密的列名。改这个清单要同步改 sql/migrate_clinical_crypt.sql 与存量迁移脚本。 */
function clinical_cols(): array {
    return ['chief_complaint', 'present_illness', 'allergy_history', 'physical_exam', 'diagnosis', 'notes'];
}

/* 加密的结构化列名（第四十七章）。改这个清单要同步改 sql/migrate_clinical_json.sql
 * （含 json→text 的类型变更）、db.sql 的 v6 块、scripts/clinical_backfill.php 与 verify.sh 第 34 组。 */
function clinical_json_cols(): array {
    return ['inspection', 'auxiliary_exam', 'treatments', 'tcm_checklist', 'dental_chart'];
}

/* 写侧（结构化列）：合法 JSON 先规范化再加密；空值给 NULL（与原先"没填就是没填"一致，
 * 不给空串——空串会被当成"填了个空对象"，打印件上就看不出"这项没录"）；非法 JSON 给 NULL 兜底。
 * 已加密的原样返回，保证回填脚本反复跑幂等。 */
function clinical_enc_json(?string $raw): ?string {
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    if (crypt_is_enc($raw)) return $raw;
    $dec = json_decode($raw, true);
    if ($dec === null && strtolower($raw) !== 'null') return null; /* 非法 JSON 不写坏列 */
    $norm = json_encode($dec, JSON_UNESCAPED_UNICODE);
    if ($norm === false) return null;
    return crypt_enc($norm);
}

/* 读侧（结构化列）：解密 → **明文 JSON 串**。为什么返回串而不是数组：下游三十几处
 * 都是 `json_decode($rec['inspection'], true)` 消费，返回串它们一行都不用改；返回数组
 * 则每处都要改，漏一处就静默变空。解不开时给一个**能解码**的占位对象（不是裸占位串）：
 * 裸串让 json_decode 失败 → 下游 `?: []` → 病历看着被清空，且不报错。 */
function clinical_dec_json(?string $stored): ?string {
    if ($stored === null) return null;
    $stored = (string)$stored;
    if ($stored === '') return $stored;
    if (!crypt_is_enc($stored)) return $stored; /* 存量明文照旧可读 */
    $p = crypt_dec($stored);
    if ($p === null) return json_encode(['_error' => '［密文无法解密］'], JSON_UNESCAPED_UNICODE);
    return $p;
}

/* 慢病关键词：与 lib/followup.php「慢病失访」人群的判定同一份口径。
 * 放在这里是因为派生列要在写入时算，而写入点（接诊保存 / HIS 导入）不该反向依赖 followup.php。 */
function clinical_chronic_kw(): array {
    return ['高血压', '糖尿病', '冠心病', '慢性胃炎', '慢性支气管炎', '哮喘', '失眠', '痛风',
        '高血脂', '脂肪肝', '慢性肾炎', '甲亢', '甲减', '抑郁', '焦虑', '颈椎病', '腰椎',
        '关节炎', '湿疹', '荨麻疹', '便秘', '中风', '偏瘫', '心悸', '眩晕', '慢性咽炎', '慢性鼻炎'];
}

/* 明文诊断 → 慢病命中标记（0/1）。空诊断给 0，不给 NULL：NULL 在 SQL 里判不出来，
 * 会让"没有诊断"的行既不进也不出人群，口径反而更难解释。 */
function clinical_chronic_hit(string $dx): int {
    $dx = trim($dx);
    if ($dx === '') return 0;
    foreach (clinical_chronic_kw() as $kw) {
        if (mb_strpos($dx, $kw) !== false) return 1;
    }
    return 0;
}

/* 写库前：把这六列加密，并按明文诊断算派生列。只处理数组里存在的键——
 * 各写入点的字段集不一样（HIS 导入只写 diagnosis，检验回写只动 notes），
 * 不能因为"某个键没传"就把别的列写成空。 */
function clinical_enc_fields(array $data): array {
    foreach (clinical_cols() as $c) {
        if (!array_key_exists($c, $data)) continue;
        $data[$c] = crypt_enc((string)$data[$c]);
    }
    /* 结构化列同一趟过：写入点不该记得"哪些列要加密"——记住一半就是漏一半。 */
    foreach (clinical_json_cols() as $c) {
        if (!array_key_exists($c, $data)) continue;
        $data[$c] = clinical_enc_json($data[$c] === null ? null : (string)$data[$c]);
    }
    if (array_key_exists('diagnosis', $data)) {
        /* 诊断可能已经是密文（重复保存同一条），先解回明文再算，避免把密文当关键词搜。 */
        $plain = crypt_dec((string)$data['diagnosis']);
        $data['dx_chronic'] = clinical_chronic_hit($plain === null ? '' : $plain);
    }
    return $data;
}

/* 读库后：把这六列解回明文。解不开的给占位（crypt_dec_or），不给空串——
 * 空串会被界面当成"医生没写"，占位能让人知道是密钥问题。 */
function clinical_dec_row(array $row): array {
    foreach (clinical_cols() as $c) {
        if (!array_key_exists($c, $row) || $row[$c] === null) continue;
        $row[$c] = crypt_dec_or((string)$row[$c]);
    }
    foreach (clinical_json_cols() as $c) {
        if (!array_key_exists($c, $row)) continue;
        $row[$c] = clinical_dec_json($row[$c] === null ? null : (string)$row[$c]);
    }
    return $row;
}

function clinical_dec_rows(array $rows): array {
    $out = [];
    foreach ($rows as $r) $out[] = clinical_dec_row((array)$r);
    return $out;
}

/* 单列解密给"要在 PHP 里做运算"的地方用（病种统计、导出）。解不开返回 null，
 * 调用方据此跳过这一行——跳过比拿占位符去 GROUP BY 更干净（否则所有解不开的行
 * 会被聚成一个「［密文无法解密］」病种，看着像真有个病叫这个）。 */
function clinical_dec_one(string $stored): ?string {
    return crypt_dec($stored);
}

/* 病种统计：诊断加密之后 SQL 的 GROUP BY 没法用了（按密文分组＝按随机串分组），
 * 所以把聚合搬到 PHP。口径与原先的 SQL 式子逐字对齐，不许两处算出两个数：
 *   原式 TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(REPLACE(diagnosis,'\r',''),'\n',1),'（',1))
 *   ＝ 去 \r → 取第一行 → 取「（」之前 → trim
 * 解不开的行跳过（见 clinical_dec_one 的理由）。空诊断不进统计（原来 SQL 里 `<>''` 干的就是这件事）。
 * $where 只允许引用 visits 的列（调用方给的就是日期条件），$limit 与原查询一致。 */
function clinical_diag_stats(PDO $pdo, string $where, array $params, int $limit, bool $withFee): array {
    $sql = "SELECT r.diagnosis dx, COALESCE(v.total_fee,0) fee
        FROM opd_records r JOIN visits v ON v.id = r.visit_id WHERE $where";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $agg = [];
    while ($row = $st->fetch()) {
        $plain = clinical_dec_one((string)$row['dx']);
        if ($plain === null) continue;              /* 解不开：跳过，不拿占位符去分组 */
        $s = str_replace("\r", '', $plain);
        $s = explode("\n", $s)[0];
        $s = explode('（', $s)[0];
        $s = trim($s);
        if ($s === '') continue;
        if (!isset($agg[$s])) $agg[$s] = ['d' => $s, 'c' => 0, 'f' => 0.0];
        $agg[$s]['c']++;
        if ($withFee) $agg[$s]['f'] += (float)$row['fee'];
    }
    $out = array_values($agg);
    usort($out, function ($a, $b) { return $b['c'] <=> $a['c']; });
    $out = array_slice($out, 0, $limit);
    if ($withFee) foreach ($out as &$r) $r['f'] = round($r['f'], 2);
    unset($r);
    return $out;
}
