<?php
require_once __DIR__ . '/webhook.php'; /* member.changed 事件需要 emit 单点 */
require_once __DIR__ . '/phone.php'; /* 手机号盲索引：加密后模糊检索不能再用 LIKE */
/* 有医帮 - 会员储值/积分/卡项：口径唯一来源
 *
 * 为什么必须单点：储值余额是「钱」，任何一处算错、漏锁、漏记流水，账就对不上，
 * 而且事后无法复算（不像收费单有就诊可回溯）。因此：
 *   - 余额/积分的每一次变动都走本文件的 *_txn 系列，禁止页面或接口直接 UPDATE；
 *   - 每次变动写一条 member_logs（含变动后余额/积分），账本可逐笔复算；
 *   - 变动前必须 SELECT ... FOR UPDATE 锁住卡行，防并发覆盖（两笔同时充值只落一笔）；
 *   - 金额一律按分（两位小数）取整，避免 0.1+0.2 这类浮点误差进账。
 *
 * 积分规则（可在 appt_settings 调，取不到用默认）：
 *   member_points_rate 每消费 1 元返多少积分（默认 1.00）
 *   member_points_value 多少积分抵 1 元（默认 100）
 * 等级按累计充值自动判定：<1000 普通，≥1000 银卡，≥5000 金卡，≥20000 钻石。
 */

function member_settings(PDO $pdo): array {
    /* 闭包必须显式 use ($pdo)：不写就等于用了未定义的 $pdo，会在第一次 query 时崩 */
    $q = function (string $k, float $def) use ($pdo): float {
        $v = $pdo->query("SELECT v FROM appt_settings WHERE k='{$k}'")->fetchColumn();
        if ($v === false || $v === null || trim((string)$v) === '') return $def;
        $f = (float)$v;
        return $f >= 0 ? $f : $def;
    };
    return [
        'points_rate' => $q('member_points_rate', 1.00),   /* 消费返积分比例 */
        'points_value' => max(1.0, $q('member_points_value', 100.0)), /* 多少积分抵 1 元 */
    ];
}

function member_levels(): array {
    return [['level' => 'normal', 'name' => '普通会员', 'min' => 0.0],
        ['level' => 'silver', 'name' => '银卡会员', 'min' => 1000.0],
        ['level' => 'gold', 'name' => '金卡会员', 'min' => 5000.0],
        ['level' => 'diamond', 'name' => '钻石会员', 'min' => 20000.0]];
}
function member_level_name(string $lv): string {
    foreach (member_levels() as $l) if ($l['level'] === $lv) return $l['name'];
    return $lv;
}
/* 按累计充值判定等级；只升不降（客户充值攒到的等级不该因为消费掉余额就掉级） */
function member_level_for(float $totalRecharge): string {
    $lv = 'normal';
    foreach (member_levels() as $l) if ($totalRecharge >= $l['min']) $lv = $l['level'];
    return $lv;
}

function member_card_no(int $pid): string {
    return 'M' . str_pad((string)$pid, 6, '0', STR_PAD_LEFT);
}

/* 卡 + 患者基本信息（一次查全，页面与接口都用这个，避免两处拼字段拼出差异） */
function member_card(PDO $pdo, int $pid): ?array {
    $st = $pdo->prepare("SELECT c.*, p.name AS patient_name, p.phone AS patient_phone, p.gender, p.age
        FROM member_cards c JOIN patients p ON p.id=c.patient_id WHERE c.patient_id=? LIMIT 1");
    $st->execute([$pid]);
    $r = $st->fetch();
    return $r ?: null;
}

function member_ledger(PDO $pdo, int $cid, int $limit = 100): array {
    $limit = max(1, min(500, $limit));
    $st = $pdo->prepare("SELECT * FROM member_logs WHERE card_id=? ORDER BY id DESC LIMIT {$limit}");
    $st->execute([$cid]);
    return $st->fetchAll();
}

/* 开卡：一人一卡（uk_patient 唯一）。重复开卡直接返回原卡，不报错——
 * 收银员点两下不该弹红字，幂等比报错更符合现场。 */
function member_open(PDO $pdo, int $pid, int $uid, string $uname, string $remark = ''): array {
    $card = member_card($pdo, $pid);
    if ($card) return $card;
    $st = $pdo->prepare("SELECT id FROM patients WHERE id=? AND is_deleted=0");
    $st->execute([$pid]);
    if (!$st->fetch()) throw new InvalidArgumentException('患者不存在或已删除');
    $st = $pdo->prepare("INSERT INTO member_cards (patient_id, card_no, level, balance, points, total_recharge, total_consume,
        status, opened_at, remark, created_uid, created_username) VALUES (?,?, 'normal', 0, 0, 0, 0, 'active', NOW(), ?, ?, ?)");
    $st->execute([$pid, member_card_no($pid), mb_substr($remark, 0, 200), $uid, $uname]);
    $cid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_logs (card_id, patient_id, kind, amount, points_delta, balance_after, points_after, method, note, uid, username)
        VALUES (?,?, 'open', 0, 0, 0, 0, '', '开卡', ?, ?)")->execute([$cid, $pid, $uid, $uname]);
    return member_card($pdo, $pid) ?: [];
}

/* 取卡并加行锁。所有金额变动都从这里进去，漏锁就会并发覆盖。 */
function member_lock(PDO $pdo, int $pid): array {
    $st = $pdo->prepare("SELECT * FROM member_cards WHERE patient_id=? FOR UPDATE");
    $st->execute([$pid]);
    $c = $st->fetch();
    if (!$c) throw new InvalidArgumentException('该患者还没有会员卡，请先开卡');
    if ($c['status'] === 'frozen') throw new InvalidArgumentException('会员卡已冻结，不能变动余额/积分');
    if ($c['status'] === 'closed') throw new InvalidArgumentException('会员卡已注销，不能变动余额/积分');
    return $c;
}

function member_write_log(PDO $pdo, array $c, string $kind, float $amount, int $pointsDelta, string $method, string $note, int $uid, string $uname, string $ref = ''): void {
    $pdo->prepare("INSERT INTO member_logs (card_id, patient_id, kind, amount, points_delta, balance_after, points_after, method, ref, note, uid, username)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")->execute([
        (int)$c['id'], (int)$c['patient_id'], $kind, round($amount, 2), $pointsDelta,
        round((float)$c['balance'], 2), (int)$c['points'], $method, mb_substr($ref, 0, 40),
        mb_substr($note, 0, 500), $uid, $uname,
    ]);
    /* 会员变动事件挂在这个记账点：开卡/充值/消费/兑换/调整/套餐买卖都要经过它，
     * 挂一处就全覆盖；在每个动作里各挂一遍迟早漏一个（漏的那个订阅方永远收不到）。 */
    webhook_emit_safe($pdo, 'member.changed', [
        'patient_id' => (int)$c['patient_id'], 'card_no' => (string)($c['card_no'] ?? ''),
        'kind' => $kind, 'amount' => round($amount, 2), 'points_delta' => $pointsDelta,
        'balance' => round((float)$c['balance'], 2), 'points' => (int)$c['points'],
        'level' => (string)($c['level'] ?? ''), 'ref' => $ref,
    ]);
}

/* 充值：加余额、记累计充值、按累计充值重算等级 */
function member_recharge(PDO $pdo, int $pid, float $amount, string $method, string $note, int $uid, string $uname): array {
    $amount = round($amount, 2);
    if ($amount <= 0) throw new InvalidArgumentException('充值金额必须大于 0');
    if ($amount > 100000) throw new InvalidArgumentException('单笔充值不能超过 10 万元');
    if (!pay_method_valid($method)) throw new InvalidArgumentException('支付方式非法');
    $pdo->beginTransaction();
    try {
        $c = member_lock($pdo, $pid);
        $bal = round((float)$c['balance'] + $amount, 2);
        $tot = round((float)$c['total_recharge'] + $amount, 2);
        $lv = member_level_for($tot);
        $pdo->prepare("UPDATE member_cards SET balance=?, total_recharge=?, level=? WHERE id=?")
            ->execute([$bal, $tot, $lv, (int)$c['id']]);
        $c['balance'] = $bal; $c['total_recharge'] = $tot; $c['level'] = $lv;
        member_write_log($pdo, $c, 'recharge', $amount, 0, $method, $note, $uid, $uname);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return member_card($pdo, $pid) ?: [];
}

/* 储值消费：余额不足直接拒（不允许透支），同时按比例返积分并记累计消费 */
function member_consume(PDO $pdo, int $pid, float $amount, string $note, int $uid, string $uname, string $ref = ''): array {
    $amount = round($amount, 2);
    if ($amount <= 0) throw new InvalidArgumentException('消费金额必须大于 0');
    $set = member_settings($pdo);
    $pdo->beginTransaction();
    try {
        $c = member_lock($pdo, $pid);
        $bal = round((float)$c['balance'], 2);
        if ($bal < $amount) {
            throw new InvalidArgumentException('余额不足：当前 ' . number_format($bal, 2) . ' 元，本次需 ' . number_format($amount, 2) . ' 元');
        }
        $newBal = round($bal - $amount, 2);
        $earn = (int)floor($amount * $set['points_rate']);
        $pts = (int)$c['points'] + $earn;
        $cons = round((float)$c['total_consume'] + $amount, 2);
        $pdo->prepare("UPDATE member_cards SET balance=?, points=?, total_consume=? WHERE id=?")
            ->execute([$newBal, $pts, $cons, (int)$c['id']]);
        $c['balance'] = $newBal; $c['points'] = $pts; $c['total_consume'] = $cons;
        member_write_log($pdo, $c, 'consume', -$amount, 0, 'balance', $note, $uid, $uname, $ref);
        if ($earn > 0) member_write_log($pdo, $c, 'points_earn', 0, $earn, '', '消费返积分 ' . $earn, $uid, $uname, $ref);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return member_card($pdo, $pid) ?: [];
}

/* 积分兑换：积分按 member_points_value 折算成储值余额（等价于「积分当钱存进卡」）。
 * 不做「积分抵扣订单」，因为收费单目前不认积分；转余额后客户随时可用，口径也简单可复算。 */
function member_redeem(PDO $pdo, int $pid, int $points, int $uid, string $uname, string $note = ''): array {
    if ($points <= 0) throw new InvalidArgumentException('兑换积分必须大于 0');
    $set = member_settings($pdo);
    $pdo->beginTransaction();
    try {
        $c = member_lock($pdo, $pid);
        if ((int)$c['points'] < $points) throw new InvalidArgumentException('积分不足：当前 ' . (int)$c['points'] . ' 分');
        $cash = round($points / $set['points_value'], 2);
        if ($cash <= 0) throw new InvalidArgumentException('兑换金额不足 0.01 元，请多攒一点积分');
        $pts = (int)$c['points'] - $points;
        $bal = round((float)$c['balance'] + $cash, 2);
        $pdo->prepare("UPDATE member_cards SET points=?, balance=? WHERE id=?")->execute([$pts, $bal, (int)$c['id']]);
        $c['points'] = $pts; $c['balance'] = $bal;
        member_write_log($pdo, $c, 'points_redeem', $cash, -$points, '', $note !== '' ? $note : ('积分兑换 ' . $points . ' 分'), $uid, $uname);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return member_card($pdo, $pid) ?: [];
}

/* 冻结/解冻/注销：注销要求余额为 0（钱不能凭空消失），否则先退余额再注销 */
function member_set_status(PDO $pdo, int $pid, string $to, int $uid, string $uname, string $note = ''): array {
    $ok = ['active' => '正常', 'frozen' => '冻结', 'closed' => '注销'];
    if (!isset($ok[$to])) throw new InvalidArgumentException('未知的卡状态');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM member_cards WHERE patient_id=? FOR UPDATE");
        $st->execute([$pid]);
        $c = $st->fetch();
        if (!$c) throw new InvalidArgumentException('该患者还没有会员卡');
        if ($c['status'] === $to) throw new InvalidArgumentException('卡已经是「' . $ok[$to] . '」状态');
        if ($to === 'closed' && round((float)$c['balance'], 2) != 0.0) {
            throw new InvalidArgumentException('注销前需先退完余额（当前 ' . number_format((float)$c['balance'], 2) . ' 元）');
        }
        $pdo->prepare("UPDATE member_cards SET status=? WHERE id=?")->execute([$to, (int)$c['id']]);
        $c['status'] = $to;
        member_write_log($pdo, $c, $to === 'active' ? 'unfreeze' : ($to === 'frozen' ? 'freeze' : 'close'),
            0, 0, '', $note !== '' ? $note : ('状态改为' . $ok[$to]), $uid, $uname);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return member_card($pdo, $pid) ?: [];
}

/* 手动调整余额/积分（对账纠错用）：必须填原因，且要写调整后值 */
function member_adjust(PDO $pdo, int $pid, float $amount, int $pointsDelta, string $note, int $uid, string $uname): array {
    if ($note === '') throw new InvalidArgumentException('调整余额/积分必须填写原因');
    $amount = round($amount, 2);
    $pointsDelta = (int)$pointsDelta;
    if ($amount == 0.0 && $pointsDelta === 0) throw new InvalidArgumentException('金额与积分都没变');
    $pdo->beginTransaction();
    try {
        $c = member_lock($pdo, $pid);
        $bal = round((float)$c['balance'] + $amount, 2);
        $pts = (int)$c['points'] + $pointsDelta;
        if ($bal < 0) throw new InvalidArgumentException('调整后余额为负，请检查');
        if ($pts < 0) throw new InvalidArgumentException('调整后积分为负，请检查');
        $pdo->prepare("UPDATE member_cards SET balance=?, points=? WHERE id=?")->execute([$bal, $pts, (int)$c['id']]);
        $c['balance'] = $bal; $c['points'] = $pts;
        member_write_log($pdo, $c, 'adjust', $amount, $pointsDelta, '', $note, $uid, $uname);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return member_card($pdo, $pid) ?: [];
}

/* ---- 卡项（套餐） ---- */
function member_packages(PDO $pdo, bool $activeOnly = true): array {
    $w = $activeOnly ? ' WHERE active=1' : '';
    return $pdo->query("SELECT * FROM member_packages{$w} ORDER BY id")->fetchAll();
}

function member_pkg_orders(PDO $pdo, int $pid): array {
    $st = $pdo->prepare("SELECT o.*, p.name AS package_name FROM member_package_orders o
        LEFT JOIN member_packages p ON p.id=o.package_id WHERE o.patient_id=? ORDER BY o.id DESC");
    $st->execute([$pid]);
    return $st->fetchAll();
}

/* 购买卡项：从储值余额扣款（余额不足拒），生成持有记录并写流水。
 * 卡项属于「预付消费」，钱已经从余额扣走，所以余额变动必须留痕。 */
function member_pkg_buy(PDO $pdo, int $pid, int $pkgId, int $uid, string $uname, string $note = ''): array {
    $st = $pdo->prepare("SELECT * FROM member_packages WHERE id=? AND active=1");
    $st->execute([$pkgId]);
    $pkg = $st->fetch();
    if (!$pkg) throw new InvalidArgumentException('卡项不存在或已下架');
    $price = round((float)$pkg['price'], 2);
    $pdo->beginTransaction();
    try {
        $c = member_lock($pdo, $pid);
        $bal = round((float)$c['balance'], 2);
        if ($bal < $price) throw new InvalidArgumentException('余额不足：当前 ' . number_format($bal, 2) . ' 元，卡项需 ' . number_format($price, 2) . ' 元');
        $newBal = round($bal - $price, 2);
        $cons = round((float)$c['total_consume'] + $price, 2);
        $pdo->prepare("UPDATE member_cards SET balance=?, total_consume=? WHERE id=?")->execute([$newBal, $cons, (int)$c['id']]);
        $c['balance'] = $newBal; $c['total_consume'] = $cons;
        $until = date('Y-m-d', strtotime('+' . max(0, (int)$pkg['valid_days']) . ' days'));
        $pdo->prepare("INSERT INTO member_package_orders (patient_id, package_id, name, price, times_total, times_used, valid_until, status)
            VALUES (?,?,?,?,?,0,?, 'active')")
            ->execute([$pid, $pkgId, (string)$pkg['name'], $price, max(1, (int)$pkg['times']), $until]);
        $oid = (int)$pdo->lastInsertId();
        member_write_log($pdo, $c, 'consume', -$price, 0, 'balance', $note !== '' ? $note : ('购买卡项：' . $pkg['name']), $uid, $uname, 'PKG' . $oid);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=?");
    $st->execute([$oid]);
    return $st->fetch() ?: [];
}

/* 核销一次卡项：次数用尽自动置 used；过期或已用完的拒 */
function member_pkg_use(PDO $pdo, int $orderId, int $uid, string $uname, string $note = ''): array {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=? FOR UPDATE");
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) throw new InvalidArgumentException('卡项记录不存在');
        if ($o['status'] !== 'active') throw new InvalidArgumentException('该卡项不是生效状态（' . $o['status'] . '）');
        if ($o['valid_until'] < date('Y-m-d')) {
            $pdo->prepare("UPDATE member_package_orders SET status='expired' WHERE id=?")->execute([$orderId]);
            $pdo->commit();
            throw new InvalidArgumentException('卡项已过期（有效期至 ' . $o['valid_until'] . '）');
        }
        $used = (int)$o['times_used'] + 1;
        $total = (int)$o['times_total'];
        if ($used > $total) throw new InvalidArgumentException('次数已用完（' . $total . ' 次）');
        $status = $used >= $total ? 'used' : 'active';
        $pdo->prepare("UPDATE member_package_orders SET times_used=?, status=? WHERE id=?")->execute([$used, $status, $orderId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=?");
    $st->execute([$orderId]);
    return $st->fetch() ?: [];
}

/* 搜索：按姓名/电话/卡号找会员（也返回未开卡的患者，方便现场直接开卡） */
function member_search(PDO $pdo, string $kw, int $limit = 30): array {
    $kw = trim($kw);
    $limit = max(1, min(100, $limit));
    $args = [];
    $w = 'p.is_deleted=0';
    if ($kw !== '') {
        $w .= ' AND (c.card_no LIKE ?';
        $like = '%' . $kw . '%';
        $args = [$like];
        /* 姓名加密后 LIKE 一条都命中不了，改走子串盲索引（口径见 lib/name.php） */
        $nids = name_search_ids($pdo, $kw);
        if ($nids) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($nids), '?')) . ')'; array_push($args, ...$nids); }
        /* 手机号走盲索引：输入 138 仍出所有 138 开头的号码，口径见 lib/phone.php */
        $kwi = phone_search_ids($pdo, $kw);
        if ($kwi) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($kwi), '?')) . ')'; array_push($args, ...$kwi); }
        $w .= ')';
    }
    $sql = "SELECT p.id AS patient_id, p.name, p.phone, p.gender, p.age,
                   c.id AS card_id, c.card_no, c.level, c.balance, c.points, c.status AS card_status,
                   c.total_recharge, c.total_consume
            FROM patients p LEFT JOIN member_cards c ON c.patient_id=p.id
            WHERE {$w} ORDER BY (c.id IS NULL), p.id DESC LIMIT {$limit}";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

function member_stats(PDO $pdo): array {
    /* SUM(...) 在零行时返回 NULL，KPI 会显示空白而不是 0，一律 IFNULL 兜底 */
    $row = $pdo->query("SELECT COUNT(*) AS cards,
        IFNULL(SUM(balance),0) AS balance_sum,
        IFNULL(SUM(points),0) AS points_sum,
        IFNULL(SUM(status='active'),0) AS active_cnt,
        IFNULL(SUM(status='frozen'),0) AS frozen_cnt,
        IFNULL(SUM(level='silver'),0) AS silver, IFNULL(SUM(level='gold'),0) AS gold,
        IFNULL(SUM(level='diamond'),0) AS diamond
        FROM member_cards")->fetch() ?: [];
    $row['recharge_today'] = (float)$pdo->query("SELECT IFNULL(SUM(amount),0) FROM member_logs WHERE kind='recharge' AND DATE(created_at)=CURDATE()")->fetchColumn();
    $row['consume_today'] = (float)$pdo->query("SELECT IFNULL(-SUM(amount),0) FROM member_logs WHERE kind='consume' AND DATE(created_at)=CURDATE()")->fetchColumn();
    $row['pkg_active'] = (int)$pdo->query("SELECT COUNT(*) FROM member_package_orders WHERE status='active'")->fetchColumn();
    $s = member_settings($pdo);
    $row['points_rate'] = $s['points_rate'];
    $row['points_value'] = $s['points_value'];
    return $row;
}
