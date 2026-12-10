<?php
/* 处方审核 · 补充规则与留痕（共享库）
 * 已有的规则引擎（十八反十九畏、用量上限、妊娠禁忌、特殊人群）在 api.php 的 rx_rule_hits()，
 * 规则数据在 rx_rules 表，口径已经成立，本库不重复造一套——只补它确实缺的三件事：
 *   ① 特殊煎法缺失：附子不先煎、薄荷不后下、阿胶不烊化，直接影响毒性或疗效；
 *   ② 过敏史命中：patients.allergy 一直是死数据，开方时没人看；
 *   ③ 重复用药：同一味药开两遍，按一次计价患者质疑、按两次计价医保质疑。
 * 另加留痕：原实现只在保存时弹一句提示，事后查不出「当时系统提示过吗、医生看到没有」。
 * 分级与主引擎完全同口径：block = 拦保存（过敏/缺量），warn = 提示不拦（煎法/重复/单位）。
 * 早期版本这里写成 stop，结果保存校验只认 block，过敏命中根本没拦住——口径必须跟主引擎同一个词。
 * 说明：stop 也不硬拒保存——十八反有公认例外（海藻玉壶汤里甘草配海藻），系统不该替医生拍板。 */

/* 特殊煎法表：不按要求煎会直接影响疗效或毒性。prep/decoct 任一字段含关键词即视为已注明。 */
function rx_decoct_rules(): array {
    return [
        '先煎' => ['附子', '川乌', '草乌', '天雄', '半夏', '龟板', '龟甲', '鳖甲', '石决明', '牡蛎',
                   '龙骨', '磁石', '代赭石', '珍珠母', '生石膏'],
        '后下' => ['薄荷', '砂仁', '豆蔻', '白豆蔻', '草豆蔻', '沉香', '青蒿', '钩藤', '番泻叶', '大黄'],
        '包煎' => ['旋覆花', '车前子', '蒲黄', '滑石', '海金沙', '辛夷', '葶苈子', '灶心土'],
        '烊化' => ['阿胶', '鹿角胶', '龟甲胶', '饴糖'],
        '另煎' => ['人参', '西洋参', '鹿茸', '羚羊角'],
    ];
}

/* 补充审核：煎法 / 重复 / 过敏 / 缺量。返回结构与 rx_rule_hits 一致，
 * 由 rx_rule_hits 汇总，前端与保存校验不需要区分来源。 */
function rx_check_extra(array $items, array $ctx = []): array {
    $res = [];
    $parsed = [];
    foreach ($items as $it) {
        $nm = trim((string)($it['name'] ?? ''));
        if ($nm === '') continue;
        $parsed[] = [
            'name' => $nm,
            'qty' => (float)($it['qty'] ?? 0),
            'unit' => (string)($it['qty_unit'] ?? 'g'),
            'type' => (string)($it['type'] ?? ''),
            'prep' => (string)($it['prep'] ?? '') . ' ' . (string)($it['decoct'] ?? ''),
        ];
    }
    if (!$parsed) return [];

    /* ① 缺量：没有量的处方调配与计价都会错 */
    foreach ($parsed as $p) {
        if ($p['qty'] <= 0) {
            $res[] = ['code' => 'ex_qty0', 'kind' => 'extra', 'level' => 'block', 'title' => '剂量缺失',
                'detail' => $p['name'] . ' 剂量为 0 或缺失，无法调配与计价'];
        }
        if ($p['type'] === 'chinese' && !in_array($p['unit'], ['g', '克'], true)) {
            $res[] = ['code' => 'ex_unit', 'kind' => 'extra', 'level' => 'warn', 'title' => '单位异常',
                'detail' => $p['name'] . ' 饮片单位应为 g（当前：' . $p['unit'] . '）'];
        }
    }

    /* ② 特殊煎法缺失：按「包含」匹配，炮制前缀（制附子/法半夏）不影响命中 */
    foreach ($parsed as $p) {
        foreach (rx_decoct_rules() as $how => $names) {
            $hit = false;
            foreach ($names as $nm) { if (mb_strpos($p['name'], $nm) !== false) { $hit = true; break; } }
            if (!$hit) continue;
            if (mb_strpos($p['prep'], $how) === false) {
                $res[] = ['code' => 'ex_decoct', 'kind' => 'extra', 'level' => 'warn', 'title' => '煎法未注明',
                    'detail' => $p['name'] . ' 应「' . $how . '」而未注明，按常规同煎会影响疗效'
                        . ($how === '先煎' && mb_strpos($p['name'], '乌') !== false ? '，并有乌头碱中毒风险' : '')];
            }
            break; /* 一味药只报第一个命中的煎法，避免同一味药刷三条 */
        }
    }

    /* ③ 重复用药：同名药材出现多次 */
    $cnt = [];
    foreach ($parsed as $p) $cnt[$p['name']] = ($cnt[$p['name']] ?? 0) + 1;
    foreach ($cnt as $nm => $c) {
        if ($c > 1) {
            $res[] = ['code' => 'ex_dup', 'kind' => 'extra', 'level' => 'warn', 'title' => '重复用药',
                'detail' => $nm . ' 在方中出现 ' . $c . ' 次，按一次计价患者会质疑、按两次计价医保会质疑'];
        }
    }

    /* ④ 过敏史命中：过敏史里出现药材名。用「包含」双向判，兼容「青霉素过敏」这类写法 */
    $allergy = trim((string)($ctx['allergy'] ?? ''));
    if ($allergy !== '') {
        foreach ($parsed as $p) {
            if (mb_strpos($allergy, $p['name']) !== false) {
                $res[] = ['code' => 'ex_allergy', 'kind' => 'extra', 'level' => 'block', 'title' => '过敏史冲突',
                    'detail' => $p['name'] . ' 出现在患者过敏史中（过敏史：' . mb_substr($allergy, 0, 40) . '）'];
            }
        }
    }
    return $res;
}

/* 留痕：一次保存写一行。只存 stop 项明细（warn 太多会把日志刷满），
 * 目的是出事时能回答「当时提示过吗、医生看到没有」，而不是拿它拦人。 */
function rx_log_write(PDO $pdo, int $visitId, int $patientId, int $itemsCnt, array $hits, int $uid, string $uname): void {
    $stop = array_values(array_filter($hits, fn($h) => ($h['level'] ?? '') === 'block' || ($h['level'] ?? '') === 'stop'));
    $warn = count($hits) - count($stop);
    $pdo->prepare('INSERT INTO rx_check_logs (visit_id, patient_id, items_cnt, stop_cnt, warn_cnt, detail, uid, uname)
        VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$visitId, $patientId, max(0, $itemsCnt), count($stop), $warn,
            mb_substr(json_encode($stop, JSON_UNESCAPED_UNICODE), 0, 4000), $uid, mb_substr($uname, 0, 50)]);
}

function rx_logs(PDO $pdo, string $from, string $to, int $limit = 200): array {
    $limit = max(1, min(500, $limit));
    /* visits 没有单号列，用就诊 ID 当引用（与审计口径一致） */
    $st = $pdo->prepare("SELECT l.*, v.id AS visit_ref, v.visit_type, v.status AS visit_status,
        p.name AS patient_name, p.phone AS patient_phone
        FROM rx_check_logs l
        LEFT JOIN visits v ON v.id=l.visit_id LEFT JOIN patients p ON p.id=l.patient_id
        WHERE DATE(l.created_at) BETWEEN ? AND ? ORDER BY l.id DESC LIMIT $limit");
    $st->execute([$from, $to]);
    return $st->fetchAll();
}

function rx_stats(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare("SELECT COUNT(*) cnt, IFNULL(SUM(stop_cnt),0) stops, IFNULL(SUM(warn_cnt),0) warns,
        IFNULL(SUM(stop_cnt>0),0) bad FROM rx_check_logs WHERE DATE(created_at) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $r = $st->fetch() ?: [];
    $r['cnt'] = (int)($r['cnt'] ?? 0);
    $r['stops'] = (int)($r['stops'] ?? 0);
    $r['warns'] = (int)($r['warns'] ?? 0);
    $r['bad'] = (int)($r['bad'] ?? 0);
    /* 规则库规模：让页面能显示「规则库覆盖了多少条」，避免规则表空着却没人发现 */
    $st = $pdo->query('SELECT COUNT(*) FROM rx_rules WHERE active=1');
    $r['rules'] = (int)$st->fetchColumn();
    return $r;
}
