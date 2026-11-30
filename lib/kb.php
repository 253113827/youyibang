<?php
/* 药品知识库（共享库）
 * 定位：ABC 有 20 万+ 药品说明书库，本项目原先只有 drug_dict 的「名称/规格/价格/库存」，
 * 开方时看不到适应症、禁忌、相互作用——医生全靠记忆，药师审方也缺依据。
 * 本轮做的是可扩充的说明书库：结构化字段 + 全文检索 + CSV 批量导入，
 * 内置一批高频品种做种子，真实规模靠导入扩充（不假装自己有 20 万条）。
 * 口径：一个品种一条（name+spec 唯一），同一品种不同规格各一条——说明书按规格写，规格不同禁忌可能不同。
 * 业务错误抛 InvalidArgumentException，由调用方转 400 或页面提示。 */

function kb_cat_map(): array {
    return ['western' => '西药', 'patent' => '中成药', 'herb' => '中药饮片', 'other' => '其他'];
}

function kb_fields(): array {
    return ['indications' => '适应症/功能主治', 'dosage' => '用法用量', 'contraindications' => '禁忌',
        'adverse' => '不良反应', 'interactions' => '药物相互作用', 'precautions' => '注意事项',
        'storage' => '贮藏'];
}

/* 内置种子：只放高频品种，每条按说明书核心字段写，不编造。
 * 目的不是"看起来很多"，而是让开方那一刻真能看到禁忌与相互作用。 */
function kb_seed_rows(): array {
    return [
        ['阿莫西林胶囊', '0.25g×24粒', 'western', '华北制药',
            '敏感菌所致的上呼吸道感染、泌尿生殖道感染、皮肤软组织感染。',
            '成人一次0.5g，每6~8小时1次，一日剂量不超过4g；小儿按体重一日20~40mg/kg，分3次。',
            '青霉素过敏者禁用；传染性单核细胞增多症患者禁用。',
            '皮疹、恶心、呕吐、腹泻；偶见伪膜性肠炎、肝功能异常。',
            '丙磺舒可升高本品血药浓度；与口服避孕药同用可能降低避孕效果；与别嘌醇合用皮疹发生率增高。',
            '用药前必须询问青霉素过敏史；肾功能不全者调整剂量；疗程超过10天建议查肝肾功能。',
            '密封，凉暗干燥处保存。'],
        ['布洛芬缓释胶囊', '0.3g×20粒', 'western', '中美史克',
            '缓解轻至中度疼痛（头痛、关节痛、牙痛、痛经）及退热。',
            '成人一次0.3g，一日2次（早晚各1次）；24小时内不超过0.9g。',
            '活动性消化道溃疡、对阿司匹林等NSAIDs过敏者、严重心衰者禁用。',
            '恶心、胃痛、消化不良；少见消化道出血、肾功能损害。',
            '与阿司匹林同用减弱抗血小板作用；与利尿剂、ACEI合用增加肾损害风险；与抗凝药合用出血风险增加。',
            '餐后服用减轻胃肠刺激；用药期间不宜饮酒；妊娠晚期避免使用。',
            '密封，阴凉处保存。'],
        ['对乙酰氨基酚片', '0.5g×16片', 'western', '西南药业',
            '普通感冒或流感引起的发热，缓解轻中度疼痛。',
            '成人一次0.5g，若持续发热或疼痛可间隔4~6小时重复，24小时不超过2g。',
            '严重肝肾功能不全者禁用；对本品过敏者禁用。',
            '偶见皮疹、恶心；过量可致严重肝损害。',
            '与酒精、肝药酶诱导剂合用增加肝毒性；与华法林长期同用可增强抗凝作用。',
            '一日总量不超过2g；服药期间禁止饮酒；不宜与其他含对乙酰氨基酚的复方感冒药同用。',
            '密封，干燥处保存。'],
        ['头孢克肟分散片', '50mg×12片', 'western', '广州白云山',
            '敏感菌引起的支气管炎、肺炎、尿路感染、中耳炎。',
            '成人一次100mg，一日2次；重症可增至一次200mg。',
            '对头孢菌素类过敏者禁用。',
            '腹泻、恶心、皮疹；偶见肠道菌群失调。',
            '与强利尿剂合用可能增加肾毒性；与抗酸药同服降低吸收。',
            '青霉素过敏者慎用（交叉过敏）；用药期间出现持续腹泻需警惕伪膜性肠炎。',
            '密封，凉暗处保存。'],
        ['阿奇霉素片', '0.25g×6片', 'western', '辉瑞',
            '敏感菌所致的呼吸道感染、皮肤软组织感染、衣原体感染。',
            '成人一日0.5g，一日1次，连用3日；或首日0.5g后续一日0.25g共5日。',
            '对大环内酯类过敏者禁用；严重肝功能不全者禁用。',
            '腹痛、腹泻、恶心；偶见肝功能异常、QT间期延长。',
            '与含铝镁抗酸药同服降低吸收（需间隔2小时）；与华法林合用增强抗凝；与其他延长QT间期药物合用慎用。',
            '餐前1小时或餐后2小时服用；心血管病史者用药前评估QT间期。',
            '密封，干燥处保存。'],
        ['奥美拉唑肠溶胶囊', '20mg×14粒', 'western', '阿斯利康',
            '胃溃疡、十二指肠溃疡、反流性食管炎、卓-艾综合征。',
            '成人一次20mg，一日1次，早餐前整粒吞服；十二指肠溃疡疗程4~8周。',
            '对本品过敏者禁用；严重肝功能不全者慎用。',
            '头痛、腹泻、腹痛、恶心；长期使用可能致维生素B12缺乏、骨折风险增加。',
            '与氯吡格雷同用可能降低后者抗血小板作用；与地西泮、苯妥英钠合用升高其血药浓度。',
            '必须整粒吞服，不可咀嚼或压碎（破坏肠溶衣）；长期用药需评估必要性。',
            '密封，不超过30℃保存。'],
        ['氨氯地平片', '5mg×28片', 'western', '辉瑞',
            '高血压、慢性稳定性心绞痛、变异型心绞痛。',
            '成人起始一次5mg，一日1次；最大一次10mg，一日1次。',
            '对二氢吡啶类过敏者禁用；严重低血压者禁用。',
            '踝部水肿、头痛、面部潮红、心悸。',
            '与CYP3A4抑制剂（如克拉霉素）合用升高血药浓度；与辛伐他汀合用增加肌病风险。',
            '肝功能不全者起始剂量减半；用药期间监测血压与水肿情况。',
            '密封，阴凉干燥处保存。'],
        ['二甲双胍缓释片', '0.5g×30片', 'western', '中美华东',
            '2型糖尿病，尤其超重患者的一线治疗。',
            '成人起始一次0.5g，一日1次晚餐时服；最大一日2g。',
            '肾功能不全（eGFR<30）、糖尿病酮症酸中毒、严重感染、缺氧状态禁用。',
            '腹泻、恶心、腹胀、金属味；罕见乳酸酸中毒。',
            '与碘造影剂检查需暂停（检查前后48小时）；与酒精同用增加乳酸酸中毒风险。',
            '随餐服用减轻胃肠反应；长期用药定期监测肾功能与维生素B12。',
            '密封，干燥处保存。'],
        ['氯雷他定片', '10mg×6片', 'western', '上海先灵',
            '过敏性鼻炎、慢性荨麻疹及其他过敏性皮肤病。',
            '成人及12岁以上儿童一次10mg，一日1次。',
            '对本品过敏者禁用；严重肝功能不全者慎用。',
            '嗜睡、口干、头痛；少见心悸、肝功能异常。',
            '与酮康唑、大环内酯类合用升高血药浓度。',
            '服药期间避免驾驶与高空作业（少数人嗜睡）；肝功能不全者减量。',
            '密封，阴凉处保存。'],
        ['连花清瘟胶囊', '0.35g×24粒', 'patent', '以岭药业',
            '清瘟解毒、宣肺泄热。用于流行性感冒属热毒袭肺证，症见发热、肌肉酸痛、鼻塞流涕、咳嗽。',
            '成人一次4粒，一日3次。',
            '孕妇慎用；风寒感冒者不适用。',
            '偶见恶心、腹泻、皮疹。',
            '不宜与滋补性中药同服；与其他寒凉药物同用需注意脾胃反应。',
            '忌烟酒及辛辣、生冷、油腻食物；高血压、心脏病患者慎用。',
            '密封，阴凉干燥处保存。'],
        ['板蓝根颗粒', '10g×20袋', 'patent', '白云山',
            '清热解毒、凉血利咽。用于肺胃热盛所致的咽喉肿痛、口咽干燥。',
            '成人一次5~10g（1袋），一日3~4次，开水冲服。',
            '体虚而无实火热毒者忌服；脾胃虚寒者慎用。',
            '偶见恶心、腹泻。',
            '不宜与滋补性中药同服。',
            '服药3天症状无缓解应就诊；忌烟酒及辛辣、鱼腥食物。',
            '密封，防潮保存。'],
        ['复方甘草片', '100片', 'patent', '太极集团',
            '镇咳祛痰。用于上呼吸道感染引起的咳嗽、咳痰。',
            '成人一次3~4片，一日3次，含服或嚼碎后吞服。',
            '孕妇及哺乳期妇女慎用；对本品过敏者禁用。',
            '长期大量服用可致水肿、血压升高、低血钾（甘草次酸的盐皮质激素样作用）。',
            '与强心苷类合用增加低钾致心律失常风险；与利尿剂合用加重低钾。',
            '含阿片粉，连续服用不宜超过7天（有成瘾性）；高血压患者慎用。',
            '密封，干燥处保存。'],
        ['蒙脱石散', '3g×10袋', 'western', '博福-益普生',
            '成人及儿童急慢性腹泻；食道、胃、十二指肠疾病引起的疼痛。',
            '成人一次3g，一日3次，倒入50ml温水中混匀服用。',
            '对本品过敏者禁用。',
            '偶见便秘。',
            '吸附作用可能影响其他药物吸收，需与其他药物间隔1~2小时服用。',
            '急性腹泻首次剂量可加倍；治疗腹泻期间注意补液。',
            '密封，防潮保存。'],
        ['川芎', '饮片', 'herb', '',
            '活血行气、祛风止痛。用于胸痹心痛、月经不调、头痛、风湿痹痛。',
            '煎服3~10g；研末冲服一次1~1.5g。',
            '阴虚火旺、月经过多者慎用；孕妇慎用。',
            '过量可致头晕、恶心；偶见皮疹。',
            '与抗凝药同用需注意出血倾向（活血作用叠加）。',
            '含挥发油，不宜久煎；血虚头痛者不宜单用。',
            '密封，置阴凉干燥处，防蛀。'],
        ['白芷', '饮片', 'herb', '',
            '解表散风、通窍止痛、燥湿止带、消肿排脓。用于头痛、鼻塞、牙痛、带下。',
            '煎服3~10g；外用适量。',
            '阴虚血热者忌用。',
            '大剂量可致呕吐、头晕；偶见过敏性皮炎（外用）。',
            '与川芎同用增强祛风止痛（如川芎茶调散）。',
            '含光敏成分，外用后避免强烈日晒；血虚头痛者慎用。',
            '密封，置阴凉干燥处，防蛀。'],
        ['附子', '饮片（制）', 'herb', '',
            '回阳救逆、温补脾肾、散寒止痛。用于亡阳虚脱、阳虚畏寒、寒湿痹痛。',
            '煎服3~15g，须先煎30~60分钟至口尝无麻舌感。',
            '孕妇慎用；阴虚阳亢者忌用；不宜与半夏、瓜蒌、贝母、白蔹、白及同用（十八反）。',
            '过量或煎煮不足可致口舌麻木、心律失常（乌头碱中毒）。',
            '与甘草同煎可减毒（甘草制附子）；与半夏同用属十八反，须谨慎。',
            '必须先煎久煎；剂量宜从小量递增；服药后若出现麻木、心悸应立即停药。',
            '密封，置阴凉干燥处，防蛀。'],
        ['薄荷', '饮片', 'herb', '',
            '疏散风热、清利头目、利咽透疹、疏肝行气。用于风热感冒、头痛目赤、咽喉肿痛。',
            '煎服3~6g，宜后下（含挥发油，久煎失效）。',
            '阴虚血燥、表虚多汗者慎用。',
            '偶见胃部不适；外用可致皮肤刺激。',
            '与荆芥、防风同用增强疏散风热。',
            '必须后下；哺乳期妇女大量内服可能减少乳汁分泌。',
            '密封，置阴凉干燥处，防潮。'],
    ];
}

function kb_search(PDO $pdo, string $kw = '', string $cat = '', int $limit = 50): array {
    $limit = max(1, min(200, $limit));
    $w = '1=1';
    $args = [];
    if ($cat !== '' && isset(kb_cat_map()[$cat])) { $w .= ' AND category=?'; $args[] = $cat; }
    if ($kw !== '') {
        /* 关键词同时搜名称与适应症/禁忌：医生往往记得"能治什么"，记不清确切品名 */
        $w .= ' AND (name LIKE ? OR spec LIKE ? OR indications LIKE ? OR contraindications LIKE ?)';
        $like = '%' . $kw . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $st = $pdo->prepare("SELECT id, name, spec, category, manufacturer, indications, contraindications,
        LEFT(interactions, 60) AS interactions_brief, updated_at FROM drug_kb WHERE $w AND active=1
        ORDER BY name LIMIT $limit");
    $st->execute($args);
    return $st->fetchAll();
}

function kb_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM drug_kb WHERE id=? LIMIT 1');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) throw new InvalidArgumentException('知识库条目不存在');
    return $r;
}

/* 按名称取说明书：开方时只有药名，没有条目 id。
 * 指定规格时精确命中该规格（规格不同禁忌可能不同）；未指定规格取最新维护的那条，
 * 并把候选规格一并返回，避免"看到的是别的规格的禁忌"。 */
function kb_by_name(PDO $pdo, string $name, string $spec = ''): array {
    $name = trim($name);
    if ($name === '') throw new InvalidArgumentException('缺药品名');
    $spec = trim($spec);
    if ($spec !== '') {
        $st = $pdo->prepare('SELECT * FROM drug_kb WHERE name=? AND spec=? AND active=1 LIMIT 1');
        $st->execute([$name, $spec]);
        $r = $st->fetch();
        if (!$r) { /* 规格没维护：退回同名最新一条，但由调用方标明"规格未命中" */
            $st = $pdo->prepare('SELECT * FROM drug_kb WHERE name=? AND active=1 ORDER BY updated_at DESC LIMIT 1');
            $st->execute([$name]);
            $r = $st->fetch();
        }
    } else {
        $st = $pdo->prepare('SELECT * FROM drug_kb WHERE name=? AND active=1 ORDER BY updated_at DESC LIMIT 1');
        $st->execute([$name]);
        $r = $st->fetch();
    }
    $st = $pdo->prepare('SELECT id, spec FROM drug_kb WHERE name=? AND active=1 ORDER BY spec');
    $st->execute([$name]);
    $cats = kb_cat_map();
    return ['hit' => $r ?: null, 'specs' => $st->fetchAll(),
        'cat_cn' => ($r && isset($cats[$r['category']])) ? $cats[$r['category']] : '',
        'spec_exact' => ($r && $spec !== '') ? ((string)$r['spec'] === $spec) : null];
}

function kb_save(PDO $pdo, array $d, int $uid, string $uname): array {
    $name = trim((string)($d['name'] ?? ''));
    if ($name === '') throw new InvalidArgumentException('药品名不能为空');
    if (mb_strlen($name) > 80) throw new InvalidArgumentException('药品名过长（≤80 字）');
    $spec = trim((string)($d['spec'] ?? ''));
    if ($spec === '') $spec = '—';
    $cat = (string)($d['category'] ?? '');
    if (!isset(kb_cat_map()[$cat])) throw new InvalidArgumentException('类别不识别：' . $cat);
    $ind = trim((string)($d['indications'] ?? ''));
    if ($ind === '') throw new InvalidArgumentException('适应症/功能主治不能为空（这是说明书的核心）');
    $row = ['name' => mb_substr($name, 0, 80), 'spec' => mb_substr($spec, 0, 80), 'category' => $cat,
        'manufacturer' => mb_substr(trim((string)($d['manufacturer'] ?? '')), 0, 80),
        'source' => mb_substr(trim((string)($d['source'] ?? '')), 0, 120)];
    foreach (kb_fields() as $k => $_) $row[$k] = (string)($d[$k] ?? '');
    $row['active'] = (int)($d['active'] ?? 1) ? 1 : 0;

    $st = $pdo->prepare('SELECT id FROM drug_kb WHERE name=? AND spec=? LIMIT 1');
    $st->execute([$row['name'], $row['spec']]);
    $exist = (int)$st->fetchColumn();
    if ($exist > 0) {
        $set = implode(',', array_map(fn($k) => "`$k`=?", array_keys($row)));
        $args = array_values($row);
        array_push($args, $uid, mb_substr($uname, 0, 50), $exist);
        $pdo->prepare("UPDATE drug_kb SET $set, uid=?, uname=?, updated_at=NOW() WHERE id=?")->execute($args);
        $id = $exist;
    } else {
        $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($row)));
        $ph = implode(',', array_fill(0, count($row), '?'));
        $args = array_values($row);
        array_push($args, $uid, mb_substr($uname, 0, 50));
        $pdo->prepare("INSERT INTO drug_kb ($cols, uid, uname) VALUES ($ph,?,?)")->execute($args);
        $id = (int)$pdo->lastInsertId();
    }
    return kb_get($pdo, $id);
}

/* 种子导入：按 name+spec upsert，已有条目只在「库内容为空」时补字段，避免覆盖人工维护过的说明书。
 * 幂等——重复执行不会产生重复行。 */
function kb_seed(PDO $pdo, int $uid, string $uname): array {
    $ins = 0; $skip = 0;
    foreach (kb_seed_rows() as $r) {
        [$name, $spec, $cat, $mfr, $ind, $dos, $contra, $adv, $inter, $prec, $storage] = $r;
        $st = $pdo->prepare('SELECT id FROM drug_kb WHERE name=? AND spec=? LIMIT 1');
        $st->execute([$name, $spec]);
        if ((int)$st->fetchColumn() > 0) { $skip++; continue; }
        kb_save($pdo, ['name' => $name, 'spec' => $spec, 'category' => $cat, 'manufacturer' => $mfr,
            'indications' => $ind, 'dosage' => $dos, 'contraindications' => $contra, 'adverse' => $adv,
            'interactions' => $inter, 'precautions' => $prec, 'storage' => $storage,
            'source' => '内置种子（说明书核心字段）'], $uid, $uname);
        $ins++;
    }
    return ['inserted' => $ins, 'skipped' => $skip];
}

/* CSV 批量导入：列头固定，缺列直接拒（宁可整批拒也不猜列序——猜错会把禁忌写进适应症）。
 * 返回逐行结果，便于运营定位哪一行有问题。 */
function kb_csv_headers(): array {
    return ['name', 'spec', 'category', 'manufacturer', 'indications', 'dosage', 'contraindications',
        'adverse', 'interactions', 'precautions', 'storage', 'source'];
}

function kb_import_csv(PDO $pdo, string $csv, int $uid, string $uname): array {
    $csv = trim($csv);
    if ($csv === '') throw new InvalidArgumentException('CSV 内容为空');
    $lines = preg_split('/\r\n|\r|\n/', $csv);
    $head = array_map('trim', str_getcsv(array_shift($lines)));
    $need = kb_csv_headers();
    $miss = array_diff($need, $head);
    if ($miss) throw new InvalidArgumentException('CSV 缺列：' . implode(',', $miss));
    $pos = array_flip($head);
    $okCnt = 0; $bad = [];
    $pdo->beginTransaction();
    try {
        foreach ($lines as $i => $ln) {
            if (trim($ln) === '') continue;
            $cells = str_getcsv($ln);
            $d = [];
            foreach ($need as $k) $d[$k] = trim((string)($cells[$pos[$k]] ?? ''));
            try {
                kb_save($pdo, $d, $uid, $uname);
                $okCnt++;
            } catch (InvalidArgumentException $e) {
                $bad[] = ['line' => $i + 2, 'msg' => $e->getMessage()];
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['imported' => $okCnt, 'bad' => $bad, 'bad_cnt' => count($bad)];
}

function kb_stats(PDO $pdo): array {
    $st = $pdo->query('SELECT COUNT(*) cnt, IFNULL(SUM(active=1),0) active FROM drug_kb');
    $r = $st->fetch() ?: [];
    /* SUM(条件) 在 MySQL 返回 decimal，PDO 取出来是字符串：统计口径必须是整数，
     * 否则前端比较/加总会出"1"+1="11"这类错 */
    foreach (['cnt', 'active'] as $k) $r[$k] = (int)($r[$k] ?? 0);
    $st = $pdo->query('SELECT category, COUNT(*) c FROM drug_kb GROUP BY category');
    $byCat = [];
    foreach ($st->fetchAll() as $x) $byCat[(string)$x['category']] = (int)$x['c'];
    /* 覆盖缺口：药品字典里有多少品种还没有说明书——这是知识库该补的清单 */
    $st = $pdo->query('SELECT COUNT(*) FROM drug_dict d LEFT JOIN drug_kb k ON k.name=d.name WHERE k.id IS NULL');
    $r['drug_dict_cnt'] = (int)$pdo->query('SELECT COUNT(*) FROM drug_dict')->fetchColumn();
    $r['uncovered'] = (int)$st->fetchColumn();
    $r['by_category'] = $byCat;
    return $r;
}

function kb_uncovered(PDO $pdo, int $limit = 100): array {
    $limit = max(1, min(300, $limit));
    $st = $pdo->query("SELECT d.id, d.name, d.spec, IF(d.type='chinese','herb','western') AS cat FROM drug_dict d
        LEFT JOIN drug_kb k ON k.name=d.name WHERE k.id IS NULL ORDER BY d.name LIMIT $limit");
    return $st->fetchAll();
}
