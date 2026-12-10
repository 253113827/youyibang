<?php
/* 有医帮 - 检验结构化
 * 定位：ABC 的「检验结构化」是化验单按项目录结果、自动判高低与危急值、异常汇总进病历。
 * 本项目原先只有"化验单照片 + 一句 AI 文本"，医生看不到哪项异常、也回看不了趋势。
 * 口径取舍：
 *  - 参考区间是字典数据，判定只按字典；区间随年龄/性别差异较大的项目在 ref_text 里写明适用范围，
 *    不假装一套区间适用所有人；
 *  - 判定分四档：危急低/低/正常/高/危急高。危急值必须显眼（页面标红 + 摘要置顶），
 *    因为它的意义是"要不要马上处理"；
 *  - 结果落的是当时参考区间的快照（ref_text）：字典以后调整了，历史记录仍能解释当初为什么判异常；
 *  - 定性项目（阴性/阳性）不做数值判定，flag 按阳性=high 处理并在 value_text 保留原文。
 * 本库不依赖 api.php：错误抛 InvalidArgumentException。 */

function lab_items(PDO $pdo, string $cat = '', string $kw = ''): array {
    $w = 'active=1'; $args = [];
    if ($cat !== '') { $w .= ' AND category=?'; $args[] = $cat; }
    if ($kw !== '') { $w .= ' AND (name LIKE ? OR code LIKE ?)'; $args[] = '%' . $kw . '%'; $args[] = '%' . $kw . '%'; }
    $st = $pdo->prepare("SELECT * FROM lab_items WHERE $w ORDER BY category, code");
    $st->execute($args);
    return $st->fetchAll();
}

function lab_cats(PDO $pdo): array {
    return array_map(fn($r) => (string)$r['category'],
        $pdo->query('SELECT DISTINCT category FROM lab_items WHERE active=1 ORDER BY category')->fetchAll());
}

/* 判读：返回 flag 与判定说明。定性值（阴性/阳性）走单独分支，不做区间比较。 */
function lab_flag(array $item, $value, string $valueText = ''): array {
    $vt = trim($valueText);
    if ($value === null || $value === '' || !is_numeric($value)) {
        if ($vt === '') return ['flag' => 'normal', 'why' => '未填数值'];
        $pos = (bool)preg_match('/阳性|positive|\+{1,}/i', $vt);
        return ['flag' => $pos ? 'high' : 'normal', 'why' => $pos ? '定性结果阳性' : '定性结果阴性'];
    }
    $v = (float)$value;
    $cl = $item['crit_low'] ?? null; $ch = $item['crit_high'] ?? null;
    $lo = $item['ref_low'] ?? null; $hi = $item['ref_high'] ?? null;
    if ($cl !== null && $cl !== '' && $v < (float)$cl) return ['flag' => 'crit_low', 'why' => '低于危急值 ' . $cl];
    if ($ch !== null && $ch !== '' && $v > (float)$ch) return ['flag' => 'crit_high', 'why' => '高于危急值 ' . $ch];
    if ($lo !== null && $lo !== '' && $v < (float)$lo) return ['flag' => 'low', 'why' => '低于参考下限 ' . $lo];
    if ($hi !== null && $hi !== '' && $v > (float)$hi) return ['flag' => 'high', 'why' => '高于参考上限 ' . $hi];
    return ['flag' => 'normal', 'why' => '在参考区间内'];
}

function lab_flag_cn(string $f): string {
    return ['normal' => '正常', 'high' => '偏高', 'low' => '偏低', 'crit_high' => '危急（高）', 'crit_low' => '危急（低）'][$f] ?? $f;
}

/* 保存一次检验：items 为 [{code, value, value_text}]，逐项按字典判读后落库。
 * 未知项目不拒整批：允许录字典里没有的项目（按名称存、无区间判读），
 * 但要在返回里标出来，让医生知道这项没做区间判断。 */
function lab_save(PDO $pdo, array $d, int $uid, string $uname): array {
    $vid = (int)($d['visit_id'] ?? 0);
    $pid = (int)($d['patient_id'] ?? 0);
    if ($vid <= 0 && $pid <= 0) throw new InvalidArgumentException('检验结果必须挂到就诊或患者上');
    if ($vid > 0 && $pid <= 0) {
        $st = $pdo->prepare('SELECT patient_id FROM visits WHERE id=?');
        $st->execute([$vid]);
        $pid = (int)($st->fetchColumn() ?: 0);
    }
    $labName = mb_substr(trim((string)($d['lab_name'] ?? '')), 0, 60);
    $tested = trim((string)($d['tested_at'] ?? ''));
    if ($tested === '') $tested = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tested)) throw new InvalidArgumentException('检验日期格式应为 YYYY-MM-DD');
    $rows = is_array($d['items'] ?? null) ? $d['items'] : [];
    if (!$rows) throw new InvalidArgumentException('至少录一项检验结果');

    $dict = [];
    foreach (lab_items($pdo) as $it) $dict[$it['code']] = $it;
    $ins = $pdo->prepare('INSERT INTO lab_results (visit_id, patient_id, lab_name, item_code, item_name, value, value_text,
        unit, ref_text, flag, tested_at, uid, uname) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $saved = []; $unknown = []; $crit = [];
    foreach ($rows as $r) {
        $code = strtoupper(trim((string)($r['code'] ?? '')));
        $vt = mb_substr(trim((string)($r['value_text'] ?? '')), 0, 40);
        $val = trim((string)($r['value'] ?? ''));
        if ($val === '' && $vt === '') continue;
        $item = $dict[$code] ?? null;
        if ($item) {
            $name = (string)$item['name']; $unit = (string)$item['unit'];
            $ref = (string)$item['ref_text']; $refText = $ref !== '' ? $ref . ($unit !== '' ? ' ' . $unit : '') : '';
            $jd = lab_flag($item, $val === '' ? null : $val, $vt);
        } else {
            /* 字典没有：按前端给的名字存，不做判读，区间留空 */
            $name = mb_substr(trim((string)($r['name'] ?? $code)), 0, 60);
            $unit = mb_substr(trim((string)($r['unit'] ?? '')), 0, 20);
            $refText = mb_substr(trim((string)($r['ref_text'] ?? '')), 0, 80);
            $jd = lab_flag(['ref_low' => null, 'ref_high' => null], $val === '' ? null : $val, $vt);
            $unknown[] = $name;
        }
        $ins->execute([$vid, $pid, $labName, $code, $name, $val === '' ? null : (float)$val, $vt, $unit, $refText,
            $jd['flag'], $tested, $uid, mb_substr($uname, 0, 50)]);
        $row = ['id' => (int)$pdo->lastInsertId(), 'item_code' => $code, 'item_name' => $name, 'value' => $val,
            'value_text' => $vt, 'unit' => $unit, 'ref_text' => $refText, 'flag' => $jd['flag'],
            'flag_cn' => lab_flag_cn($jd['flag']), 'why' => $jd['why']];
        $saved[] = $row;
        if (str_starts_with($jd['flag'], 'crit')) $crit[] = $row;
    }
    if (!$saved) throw new InvalidArgumentException('没有有效的结果行（值或定性结果都为空）');
    return ['rows' => $saved, 'unknown' => $unknown, 'crit' => $crit, 'tested_at' => $tested, 'lab_name' => $labName];
}

function lab_list(PDO $pdo, int $vid = 0, int $pid = 0, int $limit = 300): array {
    $limit = max(1, min(500, $limit));
    $w = '1'; $args = [];
    if ($vid > 0) { $w .= ' AND visit_id=?'; $args[] = $vid; }
    elseif ($pid > 0) { $w .= ' AND patient_id=?'; $args[] = $pid; }
    $st = $pdo->prepare("SELECT * FROM lab_results WHERE $w ORDER BY tested_at DESC, id DESC LIMIT $limit");
    $st->execute($args);
    return $st->fetchAll();
}

/* 摘要：异常项在前、危急值置顶，供病历引用。正常项不逐条列（摘要要能一眼看完）。 */
function lab_summary(PDO $pdo, int $vid = 0, int $pid = 0): array {
    $rows = lab_list($pdo, $vid, $pid, 500);
    if (!$rows) return ['text' => '', 'abn_cnt' => 0, 'crit_cnt' => 0];
    $crit = []; $abn = [];
    foreach ($rows as $r) {
        $line = $r['item_name'] . ' ' . ($r['value_text'] !== '' ? $r['value_text'] : rtrim(rtrim((string)$r['value'], '0'), '.'))
            . ($r['unit'] !== '' ? ' ' . $r['unit'] : '') . ' ' . lab_flag_cn((string)$r['flag'])
            . ($r['ref_text'] !== '' ? '（参考 ' . $r['ref_text'] . '）' : '');
        if (str_starts_with((string)$r['flag'], 'crit')) $crit[] = '【危急】' . $line;
        elseif ((string)$r['flag'] !== 'normal') $abn[] = $line;
    }
    $parts = array_merge($crit, $abn);
    $text = $parts ? implode('；', $parts) : '本次检验各项均在参考区间内';
    return ['text' => mb_substr($text, 0, 900), 'abn_cnt' => count($abn), 'crit_cnt' => count($crit)];
}

/* 写入病历：追加到 opd_records.notes 的【检验】段（不改病历结构）。
 * 追加而不是覆盖：医生可能已经写了别的备注，不能被检验模块冲掉。 */
function lab_adopt(PDO $pdo, int $vid): array {
    require_once __DIR__ . '/crypt.php'; /* 医嘱列密文：读前解密、写前加密 */
    if ($vid <= 0) throw new InvalidArgumentException('缺就诊 id');
    $s = lab_summary($pdo, $vid);
    if ($s['text'] === '') throw new InvalidArgumentException('该就诊还没有检验结果');
    $st = $pdo->prepare('SELECT notes FROM opd_records WHERE visit_id=?');
    $st->execute([$vid]);
    $row = $st->fetch();
    /* 医嘱列已密文入库：追加前必须先解密，否则【检验】段会被拼到密文后面，
     * 再整串加密一遍 → 原文与密文混在一列里，越写越乱。 */
    $notes = $row ? crypt_dec_or((string)$row['notes']) : '';
    $line = '【检验】' . $s['text'];
    /* 已有同段就先删掉旧的，避免反复写入堆成一堆重复段落 */
    $notes = preg_replace('/【检验】[^\n]*(\n|$)/u', '', $notes);
    $notes = trim($notes);
    $notes = $notes === '' ? $line : $notes . "\n" . $line;
    if ($row) {
        $pdo->prepare('UPDATE opd_records SET notes=? WHERE visit_id=?')->execute([crypt_enc($notes), $vid]);
    } else {
        $pdo->prepare('INSERT INTO opd_records (visit_id, notes) VALUES (?,?)')->execute([$vid, crypt_enc($notes)]);
    }
    return ['notes' => $notes, 'summary' => $s];
}

function lab_stats(PDO $pdo): array {
    $r = $pdo->query("SELECT COUNT(*) cnt, SUM(flag<>'normal') abn, SUM(flag LIKE 'crit%') crit,
        COUNT(DISTINCT patient_id) pts FROM lab_results")->fetch() ?: [];
    foreach (['cnt', 'abn', 'crit', 'pts'] as $k) $r[$k] = (int)($r[$k] ?? 0);
    $r['item_cnt'] = (int)$pdo->query('SELECT COUNT(*) FROM lab_items WHERE active=1')->fetchColumn();
    return $r;
}
