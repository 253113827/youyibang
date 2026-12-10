<?php
/* 有医帮 - 连锁多门店（门店档案 / 当前门店 / 跨店汇总）
 * 定位：ABC 的「连锁门店」档要解决三件事——①总部能看到各店数据；②各店接诊收费互不串；
 *   ③人员归属门店，不能一个人看所有店的病人。
 * 口径取舍：
 *  - 门店编码唯一（code）：监管上报、医保机构代码都按门店走，编码重了账就串了；
 *  - 历史数据（clinic_id 为空/0）一律归到本店，不留"无主"数据——按门店过滤时 0 会被漏掉，
 *    漏掉的数据在总部汇总里看不见，等于凭空少了一批病人；
 *  - 人员归属（users.clinic_id）决定默认门店；admin 可以切任意店（总部视角），
 *    非 admin 只能待在自己店里（切别人的店会被拒，不是悄悄切过去）；
 *  - 收入口径与报表一致：按就诊的 total_fee 求和、只算已完成（done）的就诊，
 *    不按收费单求和——两套口径并存会导致「门店收入」与「收费日结」对不上。
 * 本库不依赖 api.php 的 fail()：错误抛 InvalidArgumentException，由调用方转成响应。 */

function chain_status_map(): array {
    return ['active' => '营业', 'suspended' => '停业', 'closed' => '关店'];
}
function chain_kind_map(): array {
    return ['direct' => '直营', 'franchise' => '加盟'];
}

function chain_list(PDO $pdo): array {
    $st = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM users u WHERE u.clinic_id=c.id) user_cnt,
        (SELECT COUNT(*) FROM patients p WHERE p.clinic_id=c.id AND p.is_deleted=0) patient_cnt
        FROM clinics c ORDER BY c.status=\'active\' DESC, c.id');
    $rows = $st->fetchAll();
    $sMap = chain_status_map(); $kMap = chain_kind_map();
    foreach ($rows as &$r) {
        $r['status_cn'] = $sMap[$r['status']] ?? $r['status'];
        $r['kind_cn'] = $kMap[$r['kind']] ?? $r['kind'];
        $r['user_cnt'] = (int)$r['user_cnt'];
        $r['patient_cnt'] = (int)$r['patient_cnt'];
    }
    return $rows;
}

function chain_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM clinics WHERE id=? LIMIT 1');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) throw new InvalidArgumentException('门店不存在');
    $sMap = chain_status_map(); $kMap = chain_kind_map();
    $r['status_cn'] = $sMap[$r['status']] ?? $r['status'];
    $r['kind_cn'] = $kMap[$r['kind']] ?? $r['kind'];
    return $r;
}

/* 门店档案保存：code 唯一（重复编码会让监管上报/医保对账串账），name 必填 */
function chain_save(PDO $pdo, array $d, int $uid, string $uname): array {
    $id = (int)($d['id'] ?? 0);
    $code = strtoupper(trim((string)($d['code'] ?? '')));
    $name = trim((string)($d['name'] ?? ''));
    if ($code === '') throw new InvalidArgumentException('门店编码不能为空（监管上报要按编码区分门店）');
    if (!preg_match('/^[A-Z0-9\-]{2,20}$/', $code)) throw new InvalidArgumentException('门店编码只允许字母/数字/横线，2~20 位');
    if ($name === '') throw new InvalidArgumentException('门店名称不能为空');
    $kind = (string)($d['kind'] ?? 'direct');
    if (!isset(chain_kind_map()[$kind])) throw new InvalidArgumentException('门店类型不识别：' . $kind);
    $status = (string)($d['status'] ?? 'active');
    if (!isset(chain_status_map()[$status])) throw new InvalidArgumentException('门店状态不识别：' . $status);
    $openDate = trim((string)($d['open_date'] ?? ''));
    if ($openDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $openDate)) throw new InvalidArgumentException('开业日期格式应为 YYYY-MM-DD');

    $st = $pdo->prepare('SELECT id FROM clinics WHERE code=? AND id<>? LIMIT 1');
    $st->execute([$code, $id]);
    if ($st->fetchColumn()) throw new InvalidArgumentException('门店编码已被占用：' . $code);

    $row = ['code' => $code, 'name' => mb_substr($name, 0, 80),
        'short_name' => mb_substr(trim((string)($d['short_name'] ?? '')), 0, 30), 'kind' => $kind,
        'license_no' => mb_substr(trim((string)($d['license_no'] ?? '')), 0, 50),
        'org_code' => mb_substr(trim((string)($d['org_code'] ?? '')), 0, 40),
        'address' => mb_substr(trim((string)($d['address'] ?? '')), 0, 200),
        'phone' => mb_substr(trim((string)($d['phone'] ?? '')), 0, 30),
        'manager' => mb_substr(trim((string)($d['manager'] ?? '')), 0, 50),
        'open_date' => $openDate === '' ? null : $openDate,
        'status' => $status, 'note' => mb_substr(trim((string)($d['note'] ?? '')), 0, 255)];

    if ($id > 0) {
        $set = implode(',', array_map(fn($k) => "`$k`=?", array_keys($row)));
        $args = array_values($row);
        array_push($args, $uid, mb_substr($uname, 0, 50), $id);
        $pdo->prepare("UPDATE clinics SET $set, uid=?, uname=?, updated_at=NOW() WHERE id=?")->execute($args);
    } else {
        $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($row)));
        $ph = implode(',', array_fill(0, count($row), '?'));
        $args = array_values($row);
        array_push($args, $uid, mb_substr($uname, 0, 50));
        $pdo->prepare("INSERT INTO clinics ($cols, uid, uname) VALUES ($ph,?,?)")->execute($args);
        $id = (int)$pdo->lastInsertId();
    }
    return chain_get($pdo, $id);
}

/* 当前门店：会话里的选择优先（总部切换后保持），其次人员归属，最后回落到本店。
 * 会话里记的门店可能已被关店/删除，所以每次都要回库校验——否则会拿着一个不存在的门店去过滤，
 * 队列永远是空的，还看不出原因。 */
function chain_current(PDO $pdo): array {
    $want = (int)($_SESSION['clinic_id'] ?? 0);
    $uid = (int)($_SESSION['uid'] ?? 0);
    if ($want <= 0 && $uid > 0) {
        $st = $pdo->prepare('SELECT clinic_id FROM users WHERE id=? LIMIT 1');
        $st->execute([$uid]);
        $want = (int)$st->fetchColumn();
    }
    if ($want > 0) {
        $st = $pdo->prepare('SELECT * FROM clinics WHERE id=? LIMIT 1');
        $st->execute([$want]);
        $r = $st->fetch();
        if ($r) return $r;
    }
    $r = $pdo->query('SELECT * FROM clinics ORDER BY (status=\'active\') DESC, id LIMIT 1')->fetch();
    if (!$r) throw new InvalidArgumentException('还没有任何门店档案（先跑 sql/migrate_chain.sql）');
    return $r;
}
function chain_current_id(PDO $pdo): int {
    try { return (int)chain_current($pdo)['id']; } catch (Throwable $e) { return 0; }
}

/* 切换当前门店：admin 可切任意店（总部视角），其他人只能切自己归属的店。
 * 不悄悄切过去——切不动就报错，避免"以为切了、其实还在原店"的错觉。 */
function chain_switch(PDO $pdo, int $id, string $role): array {
    $c = chain_get($pdo, $id);
    if ($role !== 'admin') {
        $uid = (int)($_SESSION['uid'] ?? 0);
        $st = $pdo->prepare('SELECT clinic_id FROM users WHERE id=? LIMIT 1');
        $st->execute([$uid]);
        $own = (int)$st->fetchColumn();
        if ($own !== $id) throw new InvalidArgumentException('只能切到自己归属的门店（当前归属 ' . ($own ?: '未设置') . '）');
        /* 自己的店即使关店也允许切：否则归属门店被关后，这个人无处可去，连历史都看不了 */
    } elseif ($c['status'] === 'closed') {
        throw new InvalidArgumentException('「' . $c['name'] . '」已关店，总部视角不切过去（要看历史请先恢复营业）');
    }
    $_SESSION['clinic_id'] = $id;
    return $c;
}

/* 人员归属门店：一个人只能属于一家店（跨店兼职先按主店算，避免权限口径分裂） */
function chain_assign_user(PDO $pdo, int $uid, int $clinicId): array {
    chain_get($pdo, $clinicId);
    $st = $pdo->prepare('SELECT id, username, clinic_id FROM users WHERE id=? LIMIT 1');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u) throw new InvalidArgumentException('账号不存在');
    $pdo->prepare('UPDATE users SET clinic_id=? WHERE id=?')->execute([$clinicId, $uid]);
    return ['uid' => $uid, 'username' => $u['username'], 'clinic_id' => $clinicId];
}

function chain_users(PDO $pdo): array {
    $st = $pdo->query('SELECT u.id, u.username, u.role, u.clinic_id, c.name clinic_name, c.code clinic_code
        FROM users u LEFT JOIN clinics c ON c.id=u.clinic_id ORDER BY u.clinic_id, u.id');
    $rows = $st->fetchAll();
    foreach ($rows as &$r) { $r['clinic_id'] = (int)$r['clinic_id']; $r['id'] = (int)$r['id']; }
    return $rows;
}

/* 门店经营概览：按门店给出 患者数/今日接诊/本月接诊/本月收入/最近就诊。
 * 收入按 visits.total_fee 且只算 done——与业绩报表同口径，避免两套数对不上。 */
function chain_stats(PDO $pdo): array {
    $clinics = chain_list($pdo);
    $out = [];
    $stP = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE clinic_id=? AND is_deleted=0');
    $stT = $pdo->prepare("SELECT COUNT(*) FROM visits WHERE clinic_id=? AND DATE(registered_at)=CURDATE()");
    $stM = $pdo->prepare("SELECT COUNT(*) cnt, IFNULL(SUM(total_fee),0) fee FROM visits
        WHERE clinic_id=? AND status='done' AND registered_at>=DATE_FORMAT(CURDATE(),'%Y-%m-01')");
    $stL = $pdo->prepare('SELECT MAX(registered_at) FROM visits WHERE clinic_id=?');
    /* 上月同口径：月初打开页面时本月还是一片 0（今天才 1 号），只给本月会让人以为门店没生意 */
    $stPv = $pdo->prepare("SELECT COUNT(*) cnt, IFNULL(SUM(total_fee),0) fee FROM visits
        WHERE clinic_id=? AND status='done'
          AND registered_at>=DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH),'%Y-%m-01')
          AND registered_at<DATE_FORMAT(CURDATE(),'%Y-%m-01')");
    $tot = ['clinic_cnt' => count($clinics), 'patient_cnt' => 0, 'today_visits' => 0, 'month_visits' => 0, 'month_fee' => 0.0,
        'prev_visits' => 0, 'prev_fee' => 0.0];
    foreach ($clinics as $c) {
        $cid = (int)$c['id'];
        $stP->execute([$cid]); $pc = (int)$stP->fetchColumn();
        $stT->execute([$cid]); $tv = (int)$stT->fetchColumn();
        $stM->execute([$cid]); $m = $stM->fetch() ?: [];
        $stL->execute([$cid]); $last = $stL->fetchColumn();
        $stPv->execute([$cid]); $pv = $stPv->fetch() ?: [];
        $mv = (int)($m['cnt'] ?? 0); $mf = (float)($m['fee'] ?? 0);
        $pvv = (int)($pv['cnt'] ?? 0); $pvf = (float)($pv['fee'] ?? 0);
        $out[] = ['id' => $cid, 'code' => $c['code'], 'name' => $c['name'], 'status' => $c['status'],
            'status_cn' => $c['status_cn'], 'kind_cn' => $c['kind_cn'], 'user_cnt' => $c['user_cnt'],
            'patient_cnt' => $pc, 'today_visits' => $tv, 'month_visits' => $mv,
            'month_fee' => round($mf, 2), 'prev_visits' => $pvv, 'prev_fee' => round($pvf, 2),
            'last_visit' => $last ?: ''];
        $tot['patient_cnt'] += $pc; $tot['today_visits'] += $tv;
        $tot['month_visits'] += $mv; $tot['month_fee'] += $mf;
        $tot['prev_visits'] += $pvv; $tot['prev_fee'] += $pvf;
    }
    $tot['month_fee'] = round($tot['month_fee'], 2);
    $tot['prev_fee'] = round($tot['prev_fee'], 2);
    return ['rows' => $out, 'total' => $tot];
}

/* 跨门店对比：给定区间按门店给 新增患者/接诊人次/收入，用于总部横向比。
 * 新增患者按 patients.created_at 归属（建档门店），不是按就诊门店——
 * 一个患者可能在 A 店建档、B 店就诊，建档量才是门店自己拉来的客户。 */
function chain_overview(PDO $pdo, string $from, string $to): array {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) throw new InvalidArgumentException('区间格式应为 YYYY-MM-DD');
    if ($from > $to) throw new InvalidArgumentException('开始日期不能晚于结束日期');
    $stN = $pdo->prepare('SELECT clinic_id, COUNT(*) c FROM patients WHERE is_deleted=0 AND DATE(created_at) BETWEEN ? AND ? GROUP BY clinic_id');
    $stN->execute([$from, $to]);
    $newP = [];
    foreach ($stN->fetchAll() as $r) $newP[(int)$r['clinic_id']] = (int)$r['c'];
    $stV = $pdo->prepare("SELECT clinic_id, COUNT(*) c, IFNULL(SUM(total_fee),0) fee FROM visits
        WHERE DATE(registered_at) BETWEEN ? AND ? GROUP BY clinic_id");
    $stV->execute([$from, $to]);
    $vis = [];
    foreach ($stV->fetchAll() as $r) $vis[(int)$r['clinic_id']] = ['cnt' => (int)$r['c'], 'fee' => (float)$r['fee']];
    $rows = [];
    $tot = ['new_patients' => 0, 'visits' => 0, 'fee' => 0.0];
    foreach (chain_list($pdo) as $c) {
        $cid = (int)$c['id'];
        $np = $newP[$cid] ?? 0; $v = $vis[$cid] ?? ['cnt' => 0, 'fee' => 0.0];
        $rows[] = ['id' => $cid, 'code' => $c['code'], 'name' => $c['name'], 'status_cn' => $c['status_cn'],
            'new_patients' => $np, 'visits' => $v['cnt'], 'fee' => round($v['fee'], 2)];
        $tot['new_patients'] += $np; $tot['visits'] += $v['cnt']; $tot['fee'] += $v['fee'];
    }
    $tot['fee'] = round($tot['fee'], 2);
    return ['from' => $from, 'to' => $to, 'rows' => $rows, 'total' => $tot];
}
