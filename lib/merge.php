<?php
/* 有医帮 - 患者重复建档：扫描与合并（唯一实现）
 *
 * 为什么要做这个文件：建档没有强约束（手写建档、历史导入、微信自助绑定三条路都能落新档案），
 * 同一个人落成两份档案之后，就诊记录被拆到两边——患者自己在微诊所看到的是半截病史，
 * 医生翻到的是两个"陌生人"，重复用药、重复收费、随访漏掉都在这里生根。
 *
 * 口径是用线上真实数据定出来的，不是拍脑袋：
 *   · 线上 393 份档案 / 337 个手机号，按"姓名+手机"重复 0 条，按"姓名+身份证"重复 0 条
 *     → 硬重复在真实数据里几乎不出现，所以合并的价值一半在"防"（把候选摆出来让人看见），
 *       一半在"治"（真出现了能一次合干净）。
 *   · 同手机号下全是不同姓名（337 个号里几十个是一家人共用一个号）
 *     → 手机号不能单独作合并判据，否则会把一家人合成一个人。这是本文件最重要的一条边界。
 *   · 同名异号 4 对 → 可能是换号，也可能是撞名，只提示不自动合。
 *
 * 合并只改"业务归属"，不改"历史证据"：
 *   audit_logs.patient_id 进了行哈希（lib/audit.php 的 audit_row_hash），改一下整条链就判错，
 *   所以审计日志原样不动——它记的是"当时针对哪份档案"，是不可改写的证据。合并本身另写一条审计。
 *
 * 唯一键冲突是这里最容易出错的地方：会员卡（一人一卡）、标签、家庭成员、营销目标四张表都有
 * 患者维度的唯一键，直接 UPDATE patient_id 会撞唯一约束报 1062。做法是先删掉源档案里"目标已有"的
 * 那些行，再把剩下的改挂；会员卡例外——卡上有余额，两边都有卡时不合并卡，源卡随源档案封存，
 * 结果里点名报出来让人处置（余额相加会凭空造钱，宁可不猜）。
 */
declare(strict_types=1);

/* 引用 patient_id 的业务表（改挂范围）。audit_logs 不在其中，理由见文件头。
 * 这张清单要和 db.sql 对得上——verify.sh 里有比对项。 */

require_once __DIR__ . '/phone.php'; /* 手机号密文：分组按整号盲索引、补录写回要重新加密 */
require_once __DIR__ . '/name.php';  /* 姓名/证件密文：id_h 判等、id_index_sync/name_index_sync 合并后重建索引。
                                      * 合并会把业务行改挂到另一份档案上，姓名/证件索引必须跟着重建，
                                      * 否则合并完按证件号查还是只命中旧档案。 */
function patient_ref_tables(): array {
    return [
        'visits', 'charge_orders', 'decoction_orders', 'dispense_orders',
        'followup_logs', 'followup_tasks', 'import_rows', 'insurance_settlements',
        'lab_results', 'member_logs', 'member_package_orders', 'rx_check_logs',
        'therapy_appointments', 'therapy_logs', 'therapy_orders', 'tongue_dx',
        'trace_codes', 'wx_tokens',
        'member_cards', 'mkt_targets', 'patient_family', 'patient_tag_links',
        /* 第七十一章补：卡项核销记录也挂 patient_id。原先漏了这张——合并后源档案被软删除，
         * 核销记录仍挂在已删档案上，成了孤儿行。清单靠人记就会漏，所以下面
         * patient_ref_missing() 用库结构反查，漏了当场报出来。 */
        'member_pkg_uses',
    ];
}

/* 改挂清单的完整性：拿 information_schema 里所有含 patient_id 的表，减去白名单，
 * 再减改挂清单——剩下的就是漏掉没改挂的表。返回 {missing: {表: 理由}, ok: bool}
 *
 * 为什么要反查：清单是手写的，每加一张带 patient_id 的表就漏一次，而漏了不报错
 * （合并照常"成功"，只是那张表的数据留在已删档案名下）。让库结构当考官，
 * 漏项会当场变成一条 FAIL，而不是几个月后有人发现"核销记录不见了"。 */
function patient_ref_missing(PDO $pdo): array {
    require_once __DIR__ . '/refs.php';
    $have = patient_ref_tables();
    $wl = ref_orphan_whitelist();
    $missing = [];
    foreach (ref_tables_with($pdo, 'patient_id') as $t) {
        if (in_array($t, $have, true)) continue;
        if (isset($wl[$t])) continue;
        $missing[$t] = '含 patient_id 却不在改挂清单里（合并后会变成孤儿行）';
    }
    return ['missing' => $missing, 'ok' => !$missing, 'have' => count($have)];
}

/* 有患者维度唯一键的表：改挂前要先清掉"目标已有"的重复行。
 * 键写法与 db.sql 的 UNIQUE KEY 一致，改表结构时必须同步这里。 */
function patient_uk_map(): array {
    return [
        'member_cards'      => ['patient_id'],              /* uk_patient 一人一卡 */
        'mkt_targets'       => ['campaign_id'],             /* uk_camp_pid */
        'patient_family'    => ['member_id'],               /* uk_fam */
        'patient_tag_links' => ['tag_id'],                  /* uk_pt */
    ];
}

/* 档案里的可空资料字段：目标为空才用源档案补（不覆盖已有的，覆盖会丢医生填过的东西）。
 * gender/age/marital 有默认值（未知/空），按"默认值等于没填"处理。 */
function patient_fill_fields(): array {
    return ['birthdate', 'phone', 'id_card', 'address', 'archive_no', 'note', 'occupation',
            'contact_name', 'contact_phone', 'height', 'weight', 'blood_pressure',
            'past_history', 'family_history', 'source', 'tags', 'member_card'];
}

/* ===== 扫描：把重复候选按置信度摆出来 =====
 * 返回 { groups: [...], stats: {...} }
 *   group.confidence  high = 姓名+手机 或 身份证 完全相同（可以放心合）
 *                     mid  = 同名异号（换号 or 撞名，要人判断）
 * 不做自动合并，只做候选——线上数据证明"看起来一样"不等于"是同一个人"。 */
function patient_dup_scan(PDO $pdo, int $limit = 200): array {
    $limit = max(1, min(500, $limit));
    $groups = [];
    $seen = [];

    /* 硬重复 A：姓名+手机 完全相同。
     * 按 name_h / phone_h 分组而不是按密文分组——AES-GCM 每次加密 IV 不同，同一个名字的密文
     * 每行都不一样，`GROUP BY name` 会把同一个人拆成 N 组（见 lib/name.php）。
     * 显示用的名字取 MAX(name)：组内各行明文相同，取哪一条都解出同一个名字。 */
    $sqlA = "SELECT MAX(name) name, MAX(phone) phone, COUNT(*) c, GROUP_CONCAT(id ORDER BY id) ids
             FROM patients WHERE is_deleted=0 AND name_h<>'' AND phone_h<>''
             GROUP BY name_h, phone_h HAVING c>1 ORDER BY c DESC, name_h LIMIT {$limit}";
    foreach ($pdo->query($sqlA)->fetchAll() as $r) {
        $ids = array_map('intval', explode(',', (string)$r['ids']));
        $key = 'np:' . $r['name'] . '|' . $r['phone'];
        $seen[$key] = true;
        $groups[] = ['key_type' => 'name_phone', 'key' => $r['name'] . ' / ' . $r['phone'],
                     'confidence' => 'high', 'ids' => $ids,
                     'note' => '姓名与手机号完全相同'];
    }

    /* 硬重复 B：身份证相同（姓名可能不同——录入借用同一个号也会这样，所以要标出来）。
     * 同样按 id_h 分组；`id_card<>''` 也不能再用（密文永远非空，判断恒真），改用 id_h<>''。 */
    $sqlB = "SELECT MAX(id_card) id_card, COUNT(*) c, GROUP_CONCAT(id ORDER BY id) ids
             FROM patients WHERE is_deleted=0 AND id_h<>''
             GROUP BY id_h HAVING c>1 ORDER BY c DESC LIMIT {$limit}";
    foreach ($pdo->query($sqlB)->fetchAll() as $r) {
        $ids = array_map('intval', explode(',', (string)$r['ids']));
        $groups[] = ['key_type' => 'id_card', 'key' => (string)$r['id_card'],
                     'confidence' => 'high', 'ids' => $ids,
                     'note' => '身份证号相同（姓名若不同，可能是录入时借用了同一个号）'];
    }

    /* 弱候选 C：同名但手机号不止一个。手机号全同的已在 A 里，这里排除掉，免得同一组报两遍。 */
    $sqlC = "SELECT MAX(name) name, COUNT(*) c, COUNT(DISTINCT phone_h) pc, GROUP_CONCAT(id ORDER BY id) ids
             FROM patients WHERE is_deleted=0 AND name_h<>''
             GROUP BY name_h HAVING pc>1 ORDER BY pc DESC, c DESC LIMIT {$limit}";
    foreach ($pdo->query($sqlC)->fetchAll() as $r) {
        $ids = array_map('intval', explode(',', (string)$r['ids']));
        /* 号码本身在 patients.phone 里是密文，拼不成 GROUP_CONCAT；pc>1 已足够说明"不止一个号"，
           具体号码由下面的逐档案取数（取数层已解密）给出来 */
        $groups[] = ['key_type' => 'name_only', 'key' => (string)$r['name'],
                     'confidence' => 'mid', 'ids' => $ids,
                     'note' => '同名但手机号不同（换号，或撞名；也可能是同一个人早年没留号）'];
    }

    /* 一次把涉及到的档案取全，避免逐组 N+1 查询 */
    $allIds = [];
    foreach ($groups as $g) foreach ($g['ids'] as $id) $allIds[$id] = true;
    $rows = [];
    if ($allIds) {
        $in = implode(',', array_keys($allIds));
        $sql = "SELECT p.id, p.name, p.gender, p.age, p.phone, p.id_card, p.archive_no, p.created_at,
                       p.first_visit_at, p.last_visit_at, p.is_deleted,
                       (SELECT COUNT(*) FROM visits v WHERE v.patient_id=p.id) AS visit_cnt,
                       (SELECT COUNT(*) FROM charge_orders co WHERE co.patient_id=p.id) AS charge_cnt
                FROM patients p WHERE p.id IN ({$in})";
        foreach ($pdo->query($sql)->fetchAll() as $r) $rows[(int)$r['id']] = $r;
    }
    foreach ($groups as &$g) {
        $g['patients'] = [];
        foreach ($g['ids'] as $id) {
            if (isset($rows[$id])) $g['patients'][] = $rows[$id];
        }
    }
    unset($g);

    /* 统计：把"为什么手机号不能单独当判据"量化出来，页面上直接看得见 */
    $stats = [
        'total'       => (int)$pdo->query('SELECT COUNT(*) FROM patients WHERE is_deleted=0')->fetchColumn(),
        /* 号码与"共用号"的统计口径见 lib/phone.php（按整号盲索引算，按密文算会算错） */
        'phones'      => phone_stats($pdo)['phones'],
        'shared_phone'=> phone_stats($pdo)['shared_phone'],
        'groups'      => count($groups),
        'hard'        => count(array_filter($groups, fn($x) => $x['confidence'] === 'high')),
        'soft'        => count(array_filter($groups, fn($x) => $x['confidence'] === 'mid')),
    ];
    return ['groups' => $groups, 'stats' => $stats, 'ref_tables' => patient_ref_tables()];
}

/* ===== 合并：把源档案的一切改挂到目标档案，源档案软删除 =====
 * 参数 keepId 保留的档案（患者今后用的那条），srcId 被并掉的档案。
 * 全程一个事务；任何一步出错整体回滚，不留半合状态。
 * 返回 { moved: {表: 条数}, filled: [字段], conflicts: {表: 删掉的重复行数}, sealed_card, before, after } */
function patient_merge(PDO $pdo, int $keepId, int $srcId): array {
    if ($keepId <= 0 || $srcId <= 0) throw new InvalidArgumentException('缺少档案 ID');
    if ($keepId === $srcId) throw new InvalidArgumentException('保留档案与被并档案是同一个，不用合并');

    $st = $pdo->prepare('SELECT * FROM patients WHERE id=?');
    $st->execute([$keepId]); $keep = $st->fetch();
    if (!$keep) throw new InvalidArgumentException('保留档案 #' . $keepId . ' 不存在');
    $st->execute([$srcId]);  $src  = $st->fetch();
    if (!$src)  throw new InvalidArgumentException('被并档案 #' . $srcId . ' 不存在');
    if ((int)$src['is_deleted'] === 1) {
        throw new InvalidArgumentException('被并档案 #' . $srcId . ' 已软删除，先恢复再合并'
            . '（合并完成后源档案会被软删除，所以已删除的不能再并一次）');
    }
    if ((int)$keep['is_deleted'] === 1) {
        throw new InvalidArgumentException('保留档案 #' . $keepId . ' 已软删除，先恢复再合并');
    }

    $out = ['keep_id' => $keepId, 'src_id' => $srcId, 'moved' => [], 'conflicts' => [],
            'filled' => [], 'allergy_appended' => false, 'sealed_card' => null];

    $pdo->beginTransaction();
    try {
        /* ---- 1. 有唯一键的表：先清掉源档案里"目标已有"的行 ---- */
        foreach (patient_uk_map() as $tbl => $cols) {
            $where = [];
            $args = [$keepId];
            foreach ($cols as $c) { $where[] = "s.`{$c}` = k.`{$c}`"; }
            /* 会员卡特殊：一人一卡，目标已有卡时源卡不并（余额相加会凭空造钱），随源档案封存 */
            if ($tbl === 'member_cards') {
                $has = $pdo->prepare('SELECT id FROM member_cards WHERE patient_id=? LIMIT 1');
                $has->execute([$keepId]);
                $kc = $has->fetch();
                if ($kc) {
                    $stc = $pdo->prepare('SELECT id, card_no, balance, points FROM member_cards WHERE patient_id=? LIMIT 1');
                    $stc->execute([$srcId]);
                    if ($sc = $stc->fetch()) {
                        $out['sealed_card'] = ['id' => (int)$sc['id'], 'card_no' => (string)$sc['card_no'],
                                               'balance' => (string)$sc['balance'], 'points' => (int)$sc['points']];
                        continue; /* 源卡留在源档案名下，不参与改挂 */
                    }
                    continue;
                }
            }
            $sql = "DELETE s FROM `{$tbl}` s JOIN `{$tbl}` k ON k.patient_id=? AND " . implode(' AND ', $where)
                 . " WHERE s.patient_id=?";
            $args[] = $srcId;
            $del = $pdo->prepare($sql);
            $del->execute($args);
            if ($del->rowCount() > 0) $out['conflicts'][$tbl] = $del->rowCount();
        }

        /* ---- 2. 改挂业务表 ---- */
        foreach (patient_ref_tables() as $tbl) {
            $up = $pdo->prepare("UPDATE `{$tbl}` SET patient_id=? WHERE patient_id=?");
            $up->execute([$keepId, $srcId]);
            $n = $up->rowCount();
            if ($n > 0) $out['moved'][$tbl] = $n;
        }

        /* ---- 3. 档案资料：目标为空才用源档案补；过敏史两边都有内容时两份都留 ---- */
        $set = [];
        $args = [];
        foreach (patient_fill_fields() as $f) {
            $kv = (string)($keep[$f] ?? '');
            $sv = (string)($src[$f] ?? '');
            if ($sv === '') continue;
            if ($kv === '') {
                if ($f === 'phone' || $f === 'contact_phone') {
                    /* 取数层把号码解密后交出来（见 lib/fetch_decrypt.php），写回必须再加密，
                       否则库里会留一条明文——解密层与写入层的对称代价，这里显式补齐。 */
                    if (str_starts_with($sv, '［密文无法解密］')) continue;
                    $set[] = "`{$f}`=?";
                    $args[] = phone_enc($sv);
                    if ($f === 'phone') { $set[] = '`phone_h`=?'; $args[] = phone_h($sv); }
                } elseif ($f === 'id_card' || $f === 'contact_name') {
                    /* 姓名/证件号同理（见 lib/name.php）：解密层交出明文，写回必须再加密并同步盲索引。
                       解不开的占位文字不能被当成真名字写回去——那会把"解不开"固化成数据。 */
                    if (str_starts_with($sv, '［')) continue;
                    $set[] = "`{$f}`=?";
                    $args[] = ($f === 'id_card') ? id_enc($sv) : name_enc($sv);
                    if ($f === 'id_card') { $set[] = '`id_h`=?'; $args[] = id_h($sv); }
                } elseif (in_array($f, crypt_text_cols('patients'), true)) {
                    /* 自由文本列（住址/备注/职业/血压/既往史/家族史）同样：源档案的值是解密后的明文，
                       直接 UPDATE 回去就把加密白做了。占位文字不能当成内容写回去。 */
                    if (str_starts_with($sv, '［')) continue;
                    $set[] = "`{$f}`=?"; $args[] = crypt_enc($sv);
                } else {
                    $set[] = "`{$f}`=?"; $args[] = $sv;
                }
                $out['filled'][] = $f;
            }
        }
        /* 过敏史是安全字段：两边都有且不同时追加，宁多留不漏掉。
         * 追加后要加密写回——两边的值都是取数层解密出来的明文（见 lib/fetch_decrypt.php）。 */
        $ka = trim((string)($keep['allergy'] ?? ''));
        $sa = trim((string)($src['allergy'] ?? ''));
        if ($ka !== '' && $sa !== '' && $ka !== $sa && mb_strpos($ka, $sa) === false) {
            $set[] = '`allergy`=?';
            $args[] = crypt_enc(mb_substr($ka . '；并档补录（#' . $srcId . '）：' . $sa, 0, 500));
            $out['allergy_appended'] = true;
        }
        /* 枚举/数值字段：默认值等于没填，按空处理 */
        if ((string)($keep['gender'] ?? '未知') === '未知' && (string)($src['gender'] ?? '未知') !== '未知') {
            $set[] = '`gender`=?'; $args[] = (string)$src['gender']; $out['filled'][] = 'gender';
        }
        if ((string)($keep['marital'] ?? '未知') === '未知' && (string)($src['marital'] ?? '未知') !== '未知') {
            $set[] = '`marital`=?'; $args[] = (string)$src['marital']; $out['filled'][] = 'marital';
        }
        if (trim((string)($keep['age'] ?? '')) === '' && trim((string)($src['age'] ?? '')) !== '') {
            $set[] = '`age`=?'; $args[] = trim((string)$src['age']); $out['filled'][] = 'age';
        }
        if ((int)($keep['birthdate_est'] ?? 0) === 0 && (int)($src['birthdate_est'] ?? 0) === 1) {
            $set[] = '`birthdate_est`=?'; $args[] = 1; $out['filled'][] = 'birthdate_est';
        }
        /* 首末就诊时间取并集：合并后这条档案的历史才完整。值没变就不报"补录"，免得留痕不实。 */
        $fv = array_filter([(string)($keep['first_visit_at'] ?? ''), (string)($src['first_visit_at'] ?? '')]);
        $lv = array_filter([(string)($keep['last_visit_at'] ?? ''), (string)($src['last_visit_at'] ?? '')]);
        if ($fv && min($fv) !== (string)($keep['first_visit_at'] ?? '')) {
            $set[] = '`first_visit_at`=?'; $args[] = min($fv); $out['filled'][] = 'first_visit_at';
        }
        if ($lv && max($lv) !== (string)($keep['last_visit_at'] ?? '')) {
            $set[] = '`last_visit_at`=?'; $args[] = max($lv); $out['filled'][] = 'last_visit_at';
        }

        if ($set) {
            $args[] = $keepId;
            $pdo->prepare('UPDATE patients SET ' . implode(', ', $set) . ' WHERE id=?')->execute($args);
        }
        /* 号码可能刚从源档案补录过来，盲索引必须跟着换（索引还是旧号 → 检索按新号搜不到） */
        $phoneNow = (string)($keep['phone'] ?? '');
        if (in_array('phone', $out['filled'], true)) $phoneNow = (string)($src['phone'] ?? '');
        phone_index_sync($pdo, $keepId, $phoneNow);
        phone_index_sync($pdo, $srcId, (string)($src['phone'] ?? ''));
        /* 证件号与姓名的盲索引同理：补录/改挂之后索引必须与密文对齐（见 lib/name.php） */
        $idNow = (string)($keep['id_card'] ?? '');
        if (in_array('id_card', $out['filled'], true)) $idNow = (string)($src['id_card'] ?? '');
        id_index_sync($pdo, $keepId, $idNow);
        id_index_sync($pdo, $srcId, (string)($src['id_card'] ?? ''));
        name_index_sync($pdo, $keepId, (string)($keep['name'] ?? ''));
        name_index_sync($pdo, $srcId, (string)($src['name'] ?? ''));

        /* ---- 4. 源档案软删除，note 写明并入哪儿 ---- */
        $sn = trim((string)($src['note'] ?? ''));
        $mark = '已并入 #' . $keepId;
        /* note 是加密列：$sn 来自取数层（已解密），拼上标记后必须再加密写回 */
        $pdo->prepare('UPDATE patients SET is_deleted=1, note=? WHERE id=?')
            ->execute([crypt_enc(mb_substr($sn === '' ? $mark : $sn . '；' . $mark, 0, 500)), $srcId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    /* 审计的前后值：留"并了什么、留下什么"的凭据 */
    $out['before'] = ['keep' => ['id' => $keepId, 'name' => (string)$keep['name'], 'phone' => (string)($keep['phone'] ?? '')],
                      'src'  => ['id' => $srcId,  'name' => (string)$src['name'],  'phone' => (string)($src['phone'] ?? '')]];
    $out['after']  = ['keep' => ['id' => $keepId], 'moved' => $out['moved'],
                      'conflicts' => $out['conflicts'], 'filled' => $out['filled']];
    return $out;
}
