<?php
/* 有医帮 - AI 舌诊结构化
 * 定位：ABC 的「AI 舌诊」是拍照→AI 给舌象特征与证型倾向→医生确认后进病历。
 * 本项目原先只有接诊页两个自由文本框（舌质/舌苔），拍的照片只存一句 AI 文本，
 * 既没结构（无法统计/回看）、也无法一键落进病历字段。
 * 口径取舍：
 *  - AI 输出必须是严格 JSON，字段值归一到字典（不在字典里的值原样保留并标 unknown_fields，
 *    而不是悄悄丢掉——医生写的"淡紫胖大"也是有效描述）；
 *  - 证型只给"倾向"不给结论：舌诊是四诊之一，单凭舌象定证型不成立，所以带 confidence 与
 *    syndrome_reason，文案一律写"倾向"；
 *  - AI 原始输出留痕（ai_raw）：医生对结果有疑问时能看到模型到底说了什么；
 *  - 写入病历只写 tongue_body/tongue_coat（接诊页的舌质/舌苔字段），其余进本表，不改病历结构。
 * 本库不依赖 api.php：错误抛 InvalidArgumentException。 */

require_once __DIR__ . '/clinical.php'; /* 望诊列密文：回写前先解密、写入前加密 */

function tongue_dict(): array {
    return [
        'tongue_body' => ['淡红', '淡白', '红', '红绛', '绛', '紫暗', '青紫', '淡紫'],
        'tongue_coat' => ['薄白', '白', '白腻', '白厚', '黄', '黄腻', '黄燥', '灰黑', '少苔', '无苔', '剥落', '花剥'],
        'coat_color' => ['白', '黄', '灰', '黑', '灰黑'],
        'tongue_shape' => ['正常', '胖大', '齿痕', '瘦薄', '裂纹', '点刺', '瘀斑'],
        'moisture' => ['润', '燥', '滑', '干'],
        'vessels' => ['正常', '迂曲', '紫暗怒张', '细络'],
    ];
}

/* 舌象→证型倾向的规则表：只做"提示"，不做诊断。每条给出依据，便于医生核对。
 * 这些对应关系取自《中医诊断学》教材常见舌象与证候的描述，不做引申。 */
function tongue_hints(): array {
    return [
        /* 舌淡 + 苔白腻/白厚即可提示脾虚湿盛：胖大齿痕是支持项，不是必要条件，
           否则只报了舌质舌苔（没报舌形）的病历永远套不上规则 */
        ['when' => ['tongue_body' => ['淡白'], 'tongue_coat' => ['白腻', '白厚']],
         'syndrome' => '脾虚湿盛（倾向）', 'reason' => '舌淡苔白腻或白厚，常见于脾虚湿困'],
        ['when' => ['tongue_body' => ['红', '红绛', '绛'], 'tongue_coat' => ['黄', '黄腻', '黄燥']],
         'syndrome' => '湿热内蕴（倾向）', 'reason' => '舌红苔黄腻，常见于湿热或里热'],
        ['when' => ['tongue_body' => ['红', '红绛', '绛'], 'moisture' => ['燥', '干']],
         'syndrome' => '阴虚内热（倾向）', 'reason' => '舌红少津而燥，常见于阴虚'],
        ['when' => ['tongue_body' => ['淡白'], 'tongue_coat' => ['少苔', '无苔', '剥落', '花剥']],
         'syndrome' => '气血两虚（倾向）', 'reason' => '舌淡少苔或剥落，常见于气血不足'],
        ['when' => ['tongue_body' => ['紫暗', '青紫', '淡紫'], 'tongue_shape' => ['瘀斑']],
         'syndrome' => '血瘀（倾向）', 'reason' => '舌紫暗或有瘀斑，常见于瘀血内阻'],
        ['when' => ['vessels' => ['紫暗怒张', '迂曲']],
         'syndrome' => '瘀血阻络（倾向）', 'reason' => '舌下络脉紫暗怒张，提示瘀血'],
    ];
}

function tongue_prompt(): string {
    $d = tongue_dict();
    $fmt = fn($a) => implode('/', $a);
    return <<<P
# 角色
你是一名中医舌诊助手。看一张舌象照片，按中医望诊规范描述舌象特征，并给出证型倾向（只给倾向，不下诊断）。

# 可取值（尽量从中选，无法对应时原样描述，不要硬套）
舌质：{$fmt($d['tongue_body'])}
舌苔：{$fmt($d['tongue_coat'])}
苔色：{$fmt($d['coat_color'])}
舌形：{$fmt($d['tongue_shape'])}
润燥：{$fmt($d['moisture'])}
舌下络脉：{$fmt($d['vessels'])}

# 规则
1. 只描述照片里能看到的，光线偏色导致不确定时在 note 里写明，不要臆造。
2. 证型倾向最多给 1 个，必须能从舌象特征推出；依据写 syndrome_reason。
3. 单凭舌象不能定证，confidence 只能是：较可能 / 可能 / 需结合四诊。
4. 只输出 JSON 本体，不要 markdown 代码块包裹。

# 输出格式（严格 JSON）
{"tongue_body":"","tongue_coat":"","coat_color":"","tongue_shape":"","moisture":"","vessels":"","features":["特征要点1","特征要点2"],"syndrome":"","syndrome_reason":"","confidence":"需结合四诊","note":"","disclaimer":"本结果由 AI 依据舌象照片生成，仅供临床参考，不构成诊断，请以执业中医师面诊判断为准。"}
P;
}

/* 解析 AI 输出：取最外层 JSON，字段归一到字典；不在字典的值保留并记进 unknown_fields。
 * AI 偶尔会把值写成"舌质淡白"这种带前缀的句子，这里做一次前缀剥离，避免整句塞进字典字段。 */
function tongue_parse(string $raw): array {
    $s = strpos($raw, '{'); $e = strrpos($raw, '}');
    if ($s === false || $e === false || $e <= $s) throw new InvalidArgumentException('AI 返回不是 JSON，无法结构化');
    $j = json_decode(substr($raw, $s, $e - $s + 1), true);
    if (!is_array($j)) throw new InvalidArgumentException('AI 返回 JSON 解析失败');
    $dict = tongue_dict();
    $prefix = ['舌质' => 'tongue_body', '舌苔' => 'tongue_coat', '苔色' => 'coat_color', '舌形' => 'tongue_shape',
        '润燥' => 'moisture', '舌下络脉' => 'vessels'];
    $out = ['tongue_body' => '', 'tongue_coat' => '', 'coat_color' => '', 'tongue_shape' => '',
        'moisture' => '', 'vessels' => '', 'features' => [], 'syndrome' => '', 'syndrome_reason' => '',
        'confidence' => '', 'note' => '', 'disclaimer' => '', 'unknown_fields' => []];
    foreach ($dict as $k => $vals) {
        $v = trim((string)($j[$k] ?? ''));
        if ($v === '') continue;
        /* 剥离"舌质淡白"这类前缀 */
        foreach ($prefix as $p => $pk) {
            if ($pk === $k && str_starts_with($v, $p)) $v = trim(substr($v, strlen($p)), " ：:，,");
        }
        if (in_array($v, $vals, true)) { $out[$k] = $v; continue; }
        /* 不在字典：保留原描述（医生能看懂"淡紫胖大"），同时标出来让医生知道没归一 */
        $out[$k] = mb_substr($v, 0, 30);
        $out['unknown_fields'][] = $k;
    }
    if (is_array($j['features'] ?? null)) {
        $f = [];
        foreach ($j['features'] as $x) {
            $x = trim((string)$x);
            if ($x !== '') $f[] = mb_substr($x, 0, 40);
            if (count($f) >= 8) break;
        }
        $out['features'] = $f;
    }
    foreach (['syndrome' => 80, 'syndrome_reason' => 300, 'confidence' => 20, 'note' => 200, 'disclaimer' => 300] as $k => $len) {
        $out[$k] = mb_substr(trim((string)($j[$k] ?? '')), 0, $len);
    }
    if ($out['confidence'] === '') $out['confidence'] = '需结合四诊';
    /* 规则表兜底：AI 没给证型（或给了个空）时，用舌象特征套规则，避免页面上"证型"一栏空着 */
    if ($out['syndrome'] === '') {
        foreach (tongue_hints() as $h) {
            $hit = true;
            foreach ($h['when'] as $k => $vals) {
                if (!in_array($out[$k], $vals, true)) { $hit = false; break; }
            }
            if ($hit) { $out['syndrome'] = $h['syndrome']; $out['syndrome_reason'] = $h['reason']; $out['confidence'] = '需结合四诊'; break; }
        }
    }
    return $out;
}

function tongue_save(PDO $pdo, array $d, int $uid, string $uname): array {
    $vid = (int)($d['visit_id'] ?? 0);
    $pid = (int)($d['patient_id'] ?? 0);
    if ($vid <= 0 && $pid <= 0) throw new InvalidArgumentException('舌诊记录必须挂到就诊或患者上');
    if ($vid > 0 && $pid <= 0) {
        $st = $pdo->prepare('SELECT patient_id FROM visits WHERE id=?');
        $st->execute([$vid]);
        $pid = (int)($st->fetchColumn() ?: 0);
    }
    $feat = is_array($d['features'] ?? null) ? implode('、', $d['features']) : (string)($d['features'] ?? '');
    $pdo->prepare('INSERT INTO tongue_dx (visit_id, patient_id, image_path, ai_raw, tongue_body, tongue_coat, coat_color,
        tongue_shape, moisture, vessels, features, syndrome, syndrome_reason, confidence, doctor_note, uid, uname)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
        $vid, $pid, mb_substr((string)($d['image_path'] ?? ''), 0, 255), (string)($d['ai_raw'] ?? ''),
        mb_substr((string)($d['tongue_body'] ?? ''), 0, 30), mb_substr((string)($d['tongue_coat'] ?? ''), 0, 30),
        mb_substr((string)($d['coat_color'] ?? ''), 0, 20), mb_substr((string)($d['tongue_shape'] ?? ''), 0, 30),
        mb_substr((string)($d['moisture'] ?? ''), 0, 20), mb_substr((string)($d['vessels'] ?? ''), 0, 30),
        mb_substr($feat, 0, 500), mb_substr((string)($d['syndrome'] ?? ''), 0, 80),
        mb_substr((string)($d['syndrome_reason'] ?? ''), 0, 300), mb_substr((string)($d['confidence'] ?? ''), 0, 20),
        mb_substr((string)($d['doctor_note'] ?? ''), 0, 300), $uid, mb_substr($uname, 0, 50)]);
    $id = (int)$pdo->lastInsertId();
    $st = $pdo->prepare('SELECT * FROM tongue_dx WHERE id=?');
    $st->execute([$id]);
    return $st->fetch();
}

function tongue_list(PDO $pdo, int $vid = 0, int $pid = 0, int $limit = 50): array {
    $limit = max(1, min(200, $limit));
    $w = '1'; $args = [];
    if ($vid > 0) { $w .= ' AND visit_id=?'; $args[] = $vid; }
    elseif ($pid > 0) { $w .= ' AND patient_id=?'; $args[] = $pid; }
    $st = $pdo->prepare("SELECT * FROM tongue_dx WHERE $w ORDER BY id DESC LIMIT $limit");
    $st->execute($args);
    return $st->fetchAll();
}

/* 写入病历：只写 inspection.tongue_body / tongue_coat（接诊页读的就是这两个键）。
 * 合并而不是覆盖：医生可能已经录了面色、舌质，不能被舌诊模块抹掉。 */
function tongue_adopt(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM tongue_dx WHERE id=?');
    $st->execute([$id]);
    $t = $st->fetch();
    if (!$t) throw new InvalidArgumentException('舌诊记录不存在');
    $vid = (int)$t['visit_id'];
    if ($vid <= 0) throw new InvalidArgumentException('这条舌诊没有挂就诊，无法写入病历');
    $st = $pdo->prepare('SELECT inspection FROM opd_records WHERE visit_id=?');
    $st->execute([$vid]);
    $row = $st->fetch();
    $ins = [];
    /* 望诊列已密文入库（第四十七章）：先解回明文 JSON 串再解码，否则解出来是一串
     * `enc:v1:…`，json_decode 失败 → 整份望诊被当成空对象覆盖掉（面色、舌质全丢）。 */
    if ($row) { $ins = json_decode((string)clinical_dec_json($row['inspection'] ?? null), true) ?: []; }
    if ((string)$t['tongue_body'] !== '') $ins['tongue_body'] = (string)$t['tongue_body'];
    if ((string)$t['tongue_coat'] !== '') $ins['tongue_coat'] = (string)$t['tongue_coat'];
    $json = clinical_enc_json(json_encode($ins, JSON_UNESCAPED_UNICODE));
    if ($row) {
        $pdo->prepare('UPDATE opd_records SET inspection=? WHERE visit_id=?')->execute([$json, $vid]);
    } else {
        $pdo->prepare('INSERT INTO opd_records (visit_id, inspection) VALUES (?,?)')->execute([$vid, $json]);
    }
    $pdo->prepare('UPDATE tongue_dx SET adopted=1 WHERE id=?')->execute([$id]);
    return ['visit_id' => $vid, 'inspection' => $ins];
}

/* 视觉模型调用：与 api.php 的 ai_image 同一套端点与故障切换，只是把"提示词+图片"封装出来，
 * 舌诊页与检验（拍化验单）都能用。端点配置在 config.php 的 $LLM_ENDPOINTS（含 model/key），
 * 不在这里写死，换模型只改配置。失败返回 null，由调用方降级（不阻塞医生录入）。 */
function tongue_llm_vision(string $prompt, string $absPath, float $timeout = 180): ?string {
    global $LLM_ENDPOINTS;
    if (!is_file($absPath)) return null;
    $data = @file_get_contents($absPath);
    if ($data === false) return null;
    $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION));
    $mime = $ext === 'png' ? 'image/png' : ($ext === 'gif' ? 'image/gif' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg'));
    $err = '';
    foreach ((array)$LLM_ENDPOINTS as $ep) {
        $ch = curl_init(rtrim((string)$ep['base'], '/') . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => (int)$timeout,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $ep['key']],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $ep['model'],
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64," . base64_encode($data)]],
                    ],
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) continue;
        $j = json_decode($res, true);
        if (!empty($j['choices'][0]['message']['content'])) return (string)$j['choices'][0]['message']['content'];
    }
    error_log('tongue vision fail: ' . $err);
    return null;
}
