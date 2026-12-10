<?php
require_once __DIR__ . '/webhook.php'; /* member.changed 事件需要 emit 单点 */
require_once __DIR__ . '/phone.php'; /* 手机号盲索引：加密后模糊检索不能再用 LIKE */
require_once __DIR__ . '/pay.php'; /* 收款方式白名单：储值/卡项落账前必须过同一套判据，不许各处再写一份 */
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

/* 积分规则可配置：此前只能改建库脚本里的两行 appt_settings，诊所想调"返积分比例"
 * 得进数据库。改规则只影响之后发生的消费/兑换——已经发出去的积分不按新规则重算，
 * 否则改一次规则就等于改写历史账，客户攒的分凭空变多变少。 */
function member_setting_save(PDO $pdo, float $rate, float $value): array {
    if ($rate < 0 || $rate > 100) throw new InvalidArgumentException('返积分比例需在 0-100 之间');
    if ($value < 1 || $value > 100000) throw new InvalidArgumentException('多少积分抵 1 元需在 1-100000 之间');
    $rate = round($rate, 2);
    $value = round($value, 2);
    $pdo->prepare("INSERT INTO appt_settings (k, v) VALUES ('member_points_rate', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)")
        ->execute([number_format($rate, 2, '.', '')]);
    $pdo->prepare("INSERT INTO appt_settings (k, v) VALUES ('member_points_value', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)")
        ->execute([number_format($value, 2, '.', '')]);
    return member_settings($pdo);
}

/* 会员卡备注：开卡时能填一次，之后就没有入口了。备注是柜台记"这人有啥特殊情况"的地方
 * （比如"只收现金""家属代付"），写不进去等于每次交接都要口头传。 */
function member_remark(PDO $pdo, int $pid, string $remark): array {
    $remark = trim($remark);
    if (mb_strlen($remark) > 200) throw new InvalidArgumentException('备注不能超过 200 字');
    $st = $pdo->prepare("SELECT id FROM member_cards WHERE patient_id=?");
    $st->execute([$pid]);
    if (!$st->fetch()) throw new InvalidArgumentException('该患者还没有会员卡');
    $pdo->prepare("UPDATE member_cards SET remark=? WHERE patient_id=?")->execute([$remark, $pid]);
    return member_card($pdo, $pid) ?: [];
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
/* 等级序号：比较"升/降"只能按序号，不能按字符串（'gold' > 'diamond' 字符串比法是错的） */
function member_level_rank(string $lv): int {
    $i = 0;
    foreach (member_levels() as $n => $l) if ($l['level'] === $lv) $i = $n + 1;
    return $i;
}
/* 人工调整等级：充值自动判定会把人工升的等级降回去，所以充值路径改成"只升不降"。
 * 等级变动不动钱也不动积分，因此不写会员流水（流水是钱账，写进去会干扰"变动后余额"的复算语义），
 * 只进审计。 */
function member_level_set(PDO $pdo, int $pid, string $level, string $note): array {
    if (!in_array($level, ['normal', 'silver', 'gold', 'diamond'], true)) throw new InvalidArgumentException('未知的会员等级');
    if (trim($note) === '') throw new InvalidArgumentException('调整等级必须填写原因');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM member_cards WHERE patient_id=? FOR UPDATE");
        $st->execute([$pid]);
        $c = $st->fetch();
        if (!$c) throw new InvalidArgumentException('该患者还没有会员卡');
        if ($c['level'] === $level) throw new InvalidArgumentException('等级已经是「' . member_level_name($level) . '」');
        $pdo->prepare("UPDATE member_cards SET level=? WHERE id=?")->execute([$level, (int)$c['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return member_card($pdo, $pid) ?: [];
}

/* 挂失补卡：旧卡号作废、发新卡号。卡号是打印在实体卡上的，丢了就得换号——
 * 沿用旧号会让"这张卡到底在谁手里"说不清。新号形如 M000418R1，按患者+序号生成，不撞唯一键。 */
function member_reissue(PDO $pdo, int $pid, string $note, int $uid, string $uname): array {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM member_cards WHERE patient_id=? FOR UPDATE");
        $st->execute([$pid]);
        $c = $st->fetch();
        if (!$c) throw new InvalidArgumentException('该患者还没有会员卡');
        if ($c['status'] === 'closed') throw new InvalidArgumentException('已注销的卡不用补卡，重新开卡即可');
        $base = 'M' . str_pad((string)$pid, 6, '0', STR_PAD_LEFT) . 'R';
        $no = '';
        for ($n = 1; $n <= 99; $n++) {
            $try = $base . $n;
            $chk = $pdo->prepare("SELECT id FROM member_cards WHERE card_no=?");
            $chk->execute([$try]);
            if (!$chk->fetch()) { $no = $try; break; }
        }
        if ($no === '') throw new InvalidArgumentException('补卡次数过多（同一患者最多 99 次）');
        $old = (string)$c['card_no'];
        $pdo->prepare("UPDATE member_cards SET card_no=? WHERE id=?")->execute([$no, (int)$c['id']]);
        $c['card_no'] = $no;
        member_write_log($pdo, $c, 'reissue', 0, 0, '', '挂失补卡：' . $old . ' → ' . $no . ($note !== '' ? '（' . $note . '）' : ''), $uid, $uname);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return member_card($pdo, $pid) ?: [];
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
        VALUES (?,?, 'open', 0, 0, 0, 0, '', ?, ?, ?)")->execute([$cid, $pid, crypt_enc('开卡'), $uid, $uname]);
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
        crypt_enc(mb_substr($note, 0, 500)), $uid, $uname,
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
        /* 只升不降：人工调高的等级不能被一次充值按累计充值算回去（客户被"降级"是最伤信任的一种错） */
        if (member_level_rank($lv) < member_level_rank((string)$c['level'])) $lv = (string)$c['level'];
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
        /* 注销前还要求没有生效中的卡项：卡一注销就不能再核销，
         * 剩下的次数会静默作废——柜台看不见这笔损失，客户回头来吵时才被发现。 */
        if ($to === 'closed') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM member_package_orders WHERE patient_id=? AND status='active'");
            $st->execute([$pid]);
            if ((int)$st->fetchColumn() > 0) throw new InvalidArgumentException('注销前需先处理生效中的卡项（退卡或核销完）');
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

/* 余额退款：把储值余额退成现金/原路。此前只能靠「手工调整」减余额，
 * 调整是纠错工具、不是退款动作——不记支付方式，对账时分不清钱从哪个口袋出去的。
 * 累计充值不因退款回退（等级看的是历史贡献），累计消费也不动（退款不是消费）。 */
function member_refund_balance(PDO $pdo, int $pid, float $amount, string $method, string $note, int $uid, string $uname): array {
    $amount = round($amount, 2);
    if ($amount <= 0) throw new InvalidArgumentException('退款金额必须大于 0');
    if (!pay_method_valid($method)) throw new InvalidArgumentException('支付方式非法');
    $pdo->beginTransaction();
    try {
        $c = member_lock($pdo, $pid);
        $bal = round((float)$c['balance'], 2);
        if ($bal < $amount) throw new InvalidArgumentException('余额不足：当前 ' . number_format($bal, 2) . ' 元，本次退 ' . number_format($amount, 2) . ' 元');
        $newBal = round($bal - $amount, 2);
        $pdo->prepare("UPDATE member_cards SET balance=? WHERE id=?")->execute([$newBal, (int)$c['id']]);
        $c['balance'] = $newBal;
        member_write_log($pdo, $c, 'refund', -$amount, 0, $method, $note !== '' ? $note : ('余额退款 ' . number_format($amount, 2) . ' 元'), $uid, $uname);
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

/* 卡项过期惰性流转：查的时候把过期未用完的卡项置 expired，不依赖定时任务
 * （诊所服务器没有 cron 也得出正确状态）。跟 therapy_expire_lazy() 同一套思路——
 * 过期是个事实，不该等柜台去核销它才被记下来。
 *
 * 不流转的后果有两条，都是静默的：
 * ① 卡项负债总览里"已过期未用完"那一档按 status='expired' 筛，过期但没人碰过的
 *    卡项落在三档之外——少报负债，也少报"浪费了多少"；
 * ② 退卡退款只拒 status='expired'，于是同一张过期卡，被核销碰过的不能退、
 *    没人碰过的按未过期退钱——制度写"过期不退"，代码里一半能退。
 *
 * 只在读卡项时顺带跑一次，不进调用方的事务：先流转再锁行，状态已经是事实，
 * 省掉"锁住→改状态→commit→再抛错"这种别扭的写法。
 */
function member_pkg_expire_lazy(PDO $pdo): int {
    $n = $pdo->exec("UPDATE member_package_orders SET status='expired'
        WHERE status='active' AND valid_until IS NOT NULL AND valid_until < CURDATE()");
    return (int)$n;
}

function member_pkg_orders(PDO $pdo, int $pid): array {
    member_pkg_expire_lazy($pdo);   /* 打开会员卡时顺手把过期卡项标掉，页面才不会把过期卡显示成"生效" */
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
    member_pkg_expire_lazy($pdo);   /* 先流转再锁行：过期卡项必须给出"已过期"，不能显示成"生效"再报错 */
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
        /* 核销明细与次数更新同一事务：分开写会出现"次数扣了、明细没留"或反之，
         * 柜台对账时两边对不上，还得靠审计日志去猜。 */
        $pdo->prepare("INSERT INTO member_pkg_uses (order_id, patient_id, times_after, note, uid, username) VALUES (?,?,?,?,?,?)")
            ->execute([$orderId, (int)$o['patient_id'], $used, mb_substr($note, 0, 200), $uid, $uname]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=?");
    $st->execute([$orderId]);
    return $st->fetch() ?: [];
}

/* 退卡退款：只退未核销的次数，按次数比例折算回储值余额。
 * 已全部核销的不退（钱已经变成服务了）；已过期未用完的也不退——过期是客户自己放弃的时段，
 * 这条口径写在制度里，免得柜台各说各话。金额按剩余比例向下取整到分：
 * 宁可少退几分钱，也不能出现「退完比原价多」的账。 */
function member_pkg_refund(PDO $pdo, int $orderId, int $uid, string $uname, string $note = ''): array {
    member_pkg_expire_lazy($pdo);   /* 过期未流转的卡项若按 active 退钱，就成了"过期不退"制度里的例外 */
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=? FOR UPDATE");
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) throw new InvalidArgumentException('卡项记录不存在');
        if ($o['status'] === 'refunded') throw new InvalidArgumentException('该卡项已经退过');
        if ($o['status'] === 'used') throw new InvalidArgumentException('次数已全部核销，无可退');
        if ($o['status'] === 'expired') throw new InvalidArgumentException('卡项已过期，按制度不退（特殊处理请用手工调整）');
        /* 兜底：万一流转没跑（比如别的路径直接调这个函数），按有效期再判一次——
         * 制度写的是"过期不退"，不能因为状态字段没跟上就退出去。 */
        if ($o['valid_until'] !== null && $o['valid_until'] < date('Y-m-d'))
            throw new InvalidArgumentException('卡项已过期（有效期至 ' . $o['valid_until'] . '），按制度不退');
        $total = max(1, (int)$o['times_total']);
        $remain = $total - (int)$o['times_used'];
        if ($remain <= 0) throw new InvalidArgumentException('次数已全部核销，无可退');
        $price = round((float)$o['price'], 2);
        $refund = floor($price * $remain / $total * 100) / 100;
        if ($refund <= 0) throw new InvalidArgumentException('可退金额不足 0.01 元');
        $c = member_lock($pdo, (int)$o['patient_id']);
        $bal = round((float)$c['balance'] + $refund, 2);
        /* 卡项购买时整笔计入累计消费，退了未用部分就要把对应金额从累计消费里扣回来，
         * 否则「累计消费」永远大于实际消耗，会员等级与消费分析都会被抬高。 */
        $cons = round(max(0, (float)$c['total_consume'] - $refund), 2);
        $pdo->prepare("UPDATE member_cards SET balance=?, total_consume=? WHERE id=?")->execute([$bal, $cons, (int)$c['id']]);
        $pdo->prepare("UPDATE member_package_orders SET status='refunded' WHERE id=?")->execute([$orderId]);
        $c['balance'] = $bal; $c['total_consume'] = $cons;
        member_write_log($pdo, $c, 'pkg_refund', $refund, 0, 'balance',
            '退卡：' . $o['name'] . ' 未用 ' . $remain . '/' . $total . ' 次，退 ' . number_format($refund, 2) . ' 元'
            . ($note !== '' ? '（' . $note . '）' : ''), $uid, $uname, 'PKGR' . $orderId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=?");
    $st->execute([$orderId]);
    return $st->fetch() ?: [];
}

/* 延期：只改有效期，不动钱。已过期的卡延期后回到生效（前提是还有剩余次数）——
 * 「客户出差两个月回来，卡过期了」是柜台最常见的诉求；已用完的卡延期没有意义，拒掉。 */
function member_pkg_extend(PDO $pdo, int $orderId, int $days, int $uid, string $uname, string $note = ''): array {
    member_pkg_expire_lazy($pdo);   /* 过期卡延期是允许的，但得先让状态与事实一致，否则续完还是"生效" */
    $days = (int)$days;
    if ($days <= 0) throw new InvalidArgumentException('延期天数必须大于 0');
    if ($days > 365) throw new InvalidArgumentException('单次延期不能超过 365 天');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=? FOR UPDATE");
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) throw new InvalidArgumentException('卡项记录不存在');
        if ($o['status'] === 'refunded') throw new InvalidArgumentException('已退卡的记录不能再延期');
        if ($o['status'] === 'used') throw new InvalidArgumentException('次数已全部核销，延期没有意义');
        /* 起算点取「原有效期」与「今天」中较晚的那个：过期卡从今天续，
         * 未过期卡在原到期日上叠加，两种都不吃亏。 */
        $base = max((string)$o['valid_until'], date('Y-m-d'));
        $until = date('Y-m-d', strtotime($base . ' +' . $days . ' days'));
        $status = ((int)$o['times_used'] < (int)$o['times_total']) ? 'active' : 'used';
        $pdo->prepare("UPDATE member_package_orders SET valid_until=?, status=? WHERE id=?")->execute([$until, $status, $orderId]);
        $pid = (int)$o['patient_id'];
        $st = $pdo->prepare("SELECT * FROM member_cards WHERE patient_id=?");
        $st->execute([$pid]);
        $c = $st->fetch();
        if ($c) {
            member_write_log($pdo, $c, 'pkg_extend', 0, 0, '',
                '卡项延期：' . $o['name'] . ' 有效期延至 ' . $until . ($note !== '' ? '（' . $note . '）' : ''), $uid, $uname, 'PKGE' . $orderId);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $st = $pdo->prepare("SELECT * FROM member_package_orders WHERE id=?");
    $st->execute([$orderId]);
    return $st->fetch() ?: [];
}

/* 卡项字典维护：此前套餐只能靠建库脚本里的三条种子数据，改价要动数据库。
 * 改价/改名只影响之后购买的卡项——已购记录存的是购买时快照（name/price/times_total），
 * 这是有意的：改价不能改写客户已经买下的东西。 */
function member_pkg_save(PDO $pdo, int $id, array $d): array {
    /* 改一项就清空其它项是这类"整表单保存"接口最常见的坑：调用方少传一个键，
     * 库里那列就被写成空。这里缺键时取原值，只有显式传了才改。 */
    $cur = [];
    if ($id > 0) {
        $st = $pdo->prepare("SELECT * FROM member_packages WHERE id=?");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) throw new InvalidArgumentException('卡项不存在');
    }
    $pick = function (string $k, $def = '') use ($d, $cur) {
        if (array_key_exists($k, $d)) return $d[$k];
        return $cur[$k] ?? $def;
    };
    $name = trim((string)$pick('name'));
    if ($name === '') throw new InvalidArgumentException('卡项名称必填');
    if (mb_strlen($name) > 80) throw new InvalidArgumentException('卡项名称不能超过 80 字');
    $price = round((float)$pick('price', 0), 2);
    if ($price < 0) throw new InvalidArgumentException('价格不能为负');
    if ($price > 1000000) throw new InvalidArgumentException('价格过大（上限 100 万元）');
    $times = (int)$pick('times', 0);
    if ($times < 1 || $times > 999) throw new InvalidArgumentException('次数需在 1-999 之间');
    $days = (int)$pick('valid_days', 0);
    if ($days < 1 || $days > 3650) throw new InvalidArgumentException('有效期需在 1-3650 天之间');
    $items = mb_substr(trim((string)$pick('items')), 0, 500);
    $active = ((int)$pick('active', 1)) === 1 ? 1 : 0;
    if ($id > 0) {
        $pdo->prepare("UPDATE member_packages SET name=?, price=?, items=?, times=?, valid_days=?, active=? WHERE id=?")
            ->execute([$name, $price, $items, $times, $days, $active, $id]);
    } else {
        $pdo->prepare("INSERT INTO member_packages (name, price, items, times, valid_days, active) VALUES (?,?,?,?,?,?)")
            ->execute([$name, $price, $items, $times, $days, $active]);
        $id = (int)$pdo->lastInsertId();
    }
    $st = $pdo->prepare("SELECT * FROM member_packages WHERE id=?");
    $st->execute([$id]);
    return $st->fetch() ?: [];
}

/* 流水类型的中文名：导出 CSV 用，与前端 KIND 映射保持一致（前端漏一个就会导出英文枚举） */
function member_kind_cn(string $k): string {
    $m = ['open' => '开卡', 'recharge' => '充值', 'consume' => '消费', 'points_earn' => '积分入账',
        'points_redeem' => '积分兑换', 'adjust' => '手工调整', 'freeze' => '冻结', 'unfreeze' => '解冻',
        'close' => '注销', 'refund' => '余额退款', 'pkg_refund' => '卡项退款', 'pkg_extend' => '卡项延期',
        'reissue' => '挂失补卡'];
    return $m[$k] ?? $k;
}


/* 姓名/号码/卡号匹配：加密之后姓名与号码只能走盲索引，抽出来给"搜索"与"台账"共用——
 * 两处各写一份，迟早一处改了另一处没改（比如以后加证件号检索）。 */
function member_kw_filter(PDO $pdo, string $kw, array &$args): string {
    $args[] = '%' . $kw . '%';
    $f = '(c.card_no LIKE ?';
    $nids = name_search_ids($pdo, $kw);
    if ($nids) { $f .= ' OR p.id IN (' . implode(',', array_fill(0, count($nids), '?')) . ')'; array_push($args, ...$nids); }
    $kwi = phone_search_ids($pdo, $kw);
    if ($kwi) { $f .= ' OR p.id IN (' . implode(',', array_fill(0, count($kwi), '?')) . ')'; array_push($args, ...$kwi); }
    return $f . ')';
}

/* 核销明细：柜台要回答"这张卡哪天用掉几次、谁核销的"，审计日志是"谁改了什么"，
 * 不是客户视角的消费记录，翻不动。 */
function member_pkg_uses(PDO $pdo, int $orderId, int $limit = 100): array {
    $limit = max(1, min(300, $limit));
    $st = $pdo->prepare("SELECT * FROM member_pkg_uses WHERE order_id=? ORDER BY id DESC LIMIT {$limit}");
    $st->execute([$orderId]);
    return $st->fetchAll();
}

/* 搜索：按姓名/电话/卡号找会员（也返回未开卡的患者，方便现场直接开卡） */
function member_search(PDO $pdo, string $kw, int $limit = 30): array {
    $kw = trim($kw);
    $limit = max(1, min(100, $limit));
    $args = [];
    $w = 'p.is_deleted=0';
    if ($kw !== '') $w .= ' AND ' . member_kw_filter($pdo, $kw, $args);
    $sql = "SELECT p.id AS patient_id, p.name, p.phone, p.gender, p.age,
                   c.id AS card_id, c.card_no, c.level, c.balance, c.points, c.status AS card_status,
                   c.total_recharge, c.total_consume
            FROM patients p LEFT JOIN member_cards c ON c.patient_id=p.id
            WHERE {$w} ORDER BY (c.id IS NULL), p.id DESC LIMIT {$limit}";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/* 会员台账：按等级/状态/余额区间筛选 + 排序 + 分页。
 * 原搜索只给一个关键词、最多 100 行，几百个会员的诊所没法"看看金卡都谁、余额还剩多少"。
 * 排序键走白名单：拼进 SQL 的 ORDER BY 不能用外部字符串，否则一个笔误就是 500。 */
function member_list(PDO $pdo, array $f, int $page = 1, int $size = 20): array {
    $size = max(5, min(100, $size));
    $page = max(1, $page);
    $off = ($page - 1) * $size;
    $args = [];
    $w = 'p.is_deleted=0';
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') $w .= ' AND ' . member_kw_filter($pdo, $kw, $args);
    $lv = (string)($f['level'] ?? '');
    if (in_array($lv, ['normal', 'silver', 'gold', 'diamond'], true)) { $w .= ' AND c.level=?'; $args[] = $lv; }
    $stt = (string)($f['status'] ?? '');
    if ($stt === 'none') {
        $w .= ' AND c.id IS NULL';
    } elseif (in_array($stt, ['active', 'frozen', 'closed'], true)) {
        $w .= ' AND c.status=?'; $args[] = $stt;
    }
    if (($f['bmin'] ?? '') !== '') { $w .= ' AND c.balance>=?'; $args[] = (float)$f['bmin']; }
    if (($f['bmax'] ?? '') !== '') { $w .= ' AND c.balance<=?'; $args[] = (float)$f['bmax']; }
    $sorts = ['balance' => 'c.balance DESC, c.id DESC', 'points' => 'c.points DESC, c.id DESC',
        'recharge' => 'c.total_recharge DESC, c.id DESC', 'consume' => 'c.total_consume DESC, c.id DESC',
        'recent' => 'c.opened_at DESC, c.id DESC', 'id' => 'p.id DESC'];
    $order = $sorts[(string)($f['sort'] ?? '')] ?? $sorts['balance'];
    $from = " FROM patients p LEFT JOIN member_cards c ON c.patient_id=p.id WHERE {$w}";
    $st = $pdo->prepare("SELECT COUNT(*) AS n, IFNULL(SUM(c.balance),0) AS sum_balance, IFNULL(SUM(c.points),0) AS sum_points{$from}");
    $st->execute($args);
    $agg = $st->fetch() ?: [];
    $total = (int)($agg['n'] ?? 0);
    $st = $pdo->prepare("SELECT p.id AS patient_id, p.name, p.phone, p.gender, p.age,
            c.id AS card_id, c.card_no, c.level, c.balance, c.points, c.status AS card_status,
            c.total_recharge, c.total_consume, c.opened_at
        {$from} ORDER BY {$order} LIMIT {$size} OFFSET {$off}");
    $st->execute($args);
    return ['rows' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'size' => $size,
        'pages' => (int)ceil($total / $size), 'sum_balance' => (float)($agg['sum_balance'] ?? 0),
        'sum_points' => (int)($agg['sum_points'] ?? 0)];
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

/* ===== 会员经营分析：趋势与沉睡 =====
 *
 * 为什么需要：会员页此前只有"当下"的数字——余额合计、今日充值/消费、卡项在效。这三个数
 * 回答不了经营者真正会问的两个问题：
 *   1) 生意在往上还是往下？（储值进来多少、消费出去多少，近一年怎么走）
 *   2) 哪些人卡里还有钱却已经很久不来了？（沉淀余额 = 预收款负债，也是流失前兆）
 * 两个问题都要"按月"和"按人"看，所以拆成两个函数，不塞进 member_stats——那个函数是
 * KPI 口径，多塞进去会让页面每刷新一次都跑一遍全表聚合。
 *
 * 口径（写死，不让人凭记忆猜）：
 *  - 趋势按 member_logs 逐月聚合：recharge 取正额、consume 取负额的相反数（流水里消费记负数，
 *    直接 SUM 会得到"负数消费"）；月份骨架用 PHP 生成而不是 SQL 生成，缺月补 0——
 *    没有骨架的话"这个月没充值"会从图上消失，看起来像数据丢了；
 *  - 沉睡按"有余额 + 正常状态 + 最近一次消费早于 N 天（或从未消费）"判定。**不看开卡时间**：
 *    开卡后一直没消费的人也在沉睡名单里，那正是最该被唤醒的一批；
 *  - 冻结/注销卡不进沉睡名单：它们不是"沉睡"，是"已处置"，混进去会让名单虚高。
 *  - 余额是钱，不是积分：沉睡口径只看 balance>0，不看 points——积分沉淀不构成预收款负债。
 */
function member_trend(PDO $pdo, int $months = 12): array {
    $months = max(1, min(36, $months));
    /* 月份骨架：从本月往前推 N 个月，键为 YYYY-MM。用 PHP 生成而不是 SQL 递归，
     * 因为 MySQL 版本差异下递归 CTE 不一定可用（本项目跑 5.7）。 */
    $keys = [];
    $y = (int)date('Y'); $m = (int)date('n');
    for ($i = $months - 1; $i >= 0; $i--) {
        $t = mktime(0, 0, 0, $m - $i, 1, $y);
        $keys[] = date('Y-m', $t);
    }
    $from = $keys[0] . '-01 00:00:00';
    $rows = [];
    try {
        $st = $pdo->prepare("SELECT DATE_FORMAT(created_at,'%Y-%m') AS m,
                IFNULL(SUM(CASE WHEN kind='recharge' THEN amount ELSE 0 END),0) AS recharge,
                IFNULL(SUM(CASE WHEN kind='consume' THEN -amount ELSE 0 END),0) AS consume,
                IFNULL(SUM(CASE WHEN kind='recharge' THEN 1 ELSE 0 END),0) AS recharge_cnt,
                IFNULL(SUM(CASE WHEN kind='consume' THEN 1 ELSE 0 END),0) AS consume_cnt,
                IFNULL(SUM(CASE WHEN kind='consume' THEN -amount ELSE 0 END),0)
                  - IFNULL(SUM(CASE WHEN kind='recharge' THEN amount ELSE 0 END),0) AS net_out
            FROM member_logs WHERE created_at >= ? GROUP BY m");
        $st->execute([$from]);
        foreach ($st->fetchAll() as $r) $rows[(string)$r['m']] = $r;
    } catch (Throwable $e) {}
    $out = [];
    $sumR = 0.0; $sumC = 0.0;
    foreach ($keys as $k) {
        $r = $rows[$k] ?? [];
        $rec = round((float)($r['recharge'] ?? 0), 2);
        $con = round((float)($r['consume'] ?? 0), 2);
        $sumR += $rec; $sumC += $con;
        $out[] = ['month' => $k, 'recharge' => $rec, 'consume' => $con,
            'recharge_cnt' => (int)($r['recharge_cnt'] ?? 0), 'consume_cnt' => (int)($r['consume_cnt'] ?? 0),
            'net_out' => round($con - $rec, 2)];
    }
    return ['months' => $out, 'sum_recharge' => round($sumR, 2), 'sum_consume' => round($sumC, 2),
        'ratio' => $sumR > 0 ? round($sumC / $sumR, 3) : 0.0];
}

/* 沉睡会员：卡正常、最近一次消费早于 $days 天（或从未消费），且**还有已付未取的东西**——
 * 要么卡里有钱，要么卡项还有没做完的次数。
 *
 * 口径为什么从"只看余额"扩到"余额或次数"：卡项的钱在购买那一刻就从余额扣走了，
 * 余额因此变成 0，可服务一次都还没取——按旧口径这种人根本进不了名单，等于把
 * "钱已付、服务未取"那一半负债漏掉。次数也是预收款，只是记在另一本账上。
 *
 * 返回每行的 reason 说明为什么进名单：balance（有钱）/ pkg（有次数）/ both。
 */
function member_dormant(PDO $pdo, int $days = 90, int $limit = 200): array {
    $days = max(1, min(3650, $days));
    $limit = max(1, min(500, $limit));
    /* 一次性把"卡正常且还有已付未取"的卡连同最近消费时间取出来，再在 PHP 侧按天数筛。
     * 不在 SQL 里写 HAVING 子查询的原因：最近消费时间是子查询，重复算两遍没意义；
     * 且这批卡的数量级（几百到几千）解密后过滤的代价远小于两次全表聚合。
     * 卡项剩余次数按"active 且未过期"算——过期没做完的次数不该再算作可唤醒的服务。 */
    $rows = [];
    try {
        $st = $pdo->prepare("SELECT c.id AS card_id, c.card_no, c.level, c.balance, c.points, c.opened_at,
                p.id AS patient_id, p.name AS patient_name, p.phone AS patient_phone,
                /* 最近到店消费：必须排除买卡项那条 consume——卡项购买是从余额扣款，
                 * 流水记成 consume + ref=PKGxx，但它不是到店消费。不排除的话，一个一年
                 * 没来、只是买了张卡的人会被判成「刚消费过」，沉睡名单永远漏掉他。 */
                (SELECT MAX(l.created_at) FROM member_logs l WHERE l.card_id=c.id AND l.kind='consume'
                    AND (l.ref IS NULL OR l.ref NOT LIKE 'PKG%')) AS last_consume,
                (SELECT MAX(l.created_at) FROM member_logs l WHERE l.card_id=c.id AND l.kind='recharge') AS last_recharge,
                (SELECT IFNULL(SUM(GREATEST(o.times_total-o.times_used,0)),0) FROM member_package_orders o
                    WHERE o.patient_id=c.patient_id AND o.status='active'
                      AND (o.valid_until IS NULL OR o.valid_until>=CURDATE())) AS pkg_left,
                (SELECT IFNULL(SUM(GREATEST(o.times_total-o.times_used,0) * o.price / NULLIF(o.times_total,0)),0)
                    FROM member_package_orders o
                    WHERE o.patient_id=c.patient_id AND o.status='active'
                      AND (o.valid_until IS NULL OR o.valid_until>=CURDATE())) AS pkg_value
            FROM member_cards c JOIN patients p ON p.id=c.patient_id
            WHERE c.status='active' AND p.is_deleted=0
              AND (c.balance>0 OR EXISTS (SELECT 1 FROM member_package_orders o
                    WHERE o.patient_id=c.patient_id AND o.status='active' AND o.times_total>o.times_used))");
        $st->execute();
        foreach ($st->fetchAll() as $r) {
            $lc = (string)($r['last_consume'] ?? '');
            $gap = $lc === '' ? null : (int)floor((time() - strtotime($lc)) / 86400);
            /* 从未消费 = 沉睡（开卡后一直没动，正是最该唤醒的一批）；有消费但超过天数 = 沉睡 */
            if ($gap !== null && $gap < $days) continue;
            $bal = (float)$r['balance'];
            $pk = (int)$r['pkg_left'];
            if ($bal <= 0 && $pk <= 0) continue;   /* 两种"已付未取"都没有，不算沉睡 */
            $r['days_gap'] = $gap;   /* null 表示从未消费，页面显示"从未消费"而不是"0 天" */
            $r['reason'] = ($bal > 0 && $pk > 0) ? 'both' : ($bal > 0 ? 'balance' : 'pkg');
            $rows[] = $r;
        }
    } catch (Throwable $e) { return ['rows' => [], 'cnt' => 0, 'balance' => 0.0, 'pkg_times' => 0, 'pkg_value' => 0.0, 'days' => $days]; }
    /* 排序：折算价值从高到低——余额加未核销次数折价。同样是沉睡，五千块的比五十块的
     * 更值得打一个电话；只有次数的也一样，那几次是他已经付过钱的服务。 */
    usort($rows, function ($a, $b) {
        return ((float)$b['balance'] + (float)$b['pkg_value']) <=> ((float)$a['balance'] + (float)$a['pkg_value']);
    });
    $bal = 0.0; $pk = 0; $pkv = 0.0;
    foreach ($rows as $r) { $bal += (float)$r['balance']; $pk += (int)$r['pkg_left']; $pkv += (float)$r['pkg_value']; }
    $allBal = 0.0;
    try { $allBal = (float)$pdo->query("SELECT IFNULL(SUM(balance),0) FROM member_cards WHERE status='active'")->fetchColumn(); } catch (Throwable $e) {}
    return ['rows' => array_slice($rows, 0, $limit), 'cnt' => count($rows),
        'balance' => round($bal, 2), 'all_balance' => round($allBal, 2),
        'pkg_times' => $pk, 'pkg_value' => round($pkv, 2),
        'share' => $allBal > 0 ? round($bal / $allBal, 4) : 0.0, 'days' => $days];
}

/* 卡项未核销总览：已售出、还没做完的次数，按"预付负债"口径统计。
 *
 * 为什么单列一份：卡项的钱在购买时就从余额扣走了，于是余额表看着很干净，
 * 而未核销的次数既不在余额里、也不在积分里——它是另一本账上的负债。只报
 * "余额合计"等于告诉老板"欠客户这么多"，却漏掉"还欠着这些次服务"。
 * 折算金额按原价均摊到次数（price/times_total × 剩余次数），是估值不是退款承诺。
 *
 * 三个数字分开报：可用的（active 未过期）、即将过期的（30 天内到期）、已过期未用完的
 * （过期后次数作废，但值得知道有多少"浪费掉了"——它解释客诉，也提示该提前提醒）。
 */
function member_pkg_exposure(PDO $pdo, int $soonDays = 30): array {
    $soonDays = max(1, min(180, $soonDays));
    $out = ['orders' => 0, 'patients' => 0, 'times' => 0, 'value' => 0.0,
            'expiring' => 0, 'expiring_times' => 0, 'expired_times' => 0, 'expired_value' => 0.0,
            'soon_days' => $soonDays, 'swept' => 0, 'list' => []];
    try {
        /* 统计前先做一次惰性流转，让 status 与有效期一致（页面读卡项时也会跑，这里再兜一次） */
        $out['swept'] = member_pkg_expire_lazy($pdo);
        /* 可用：active 且未过期（valid_until 为空视为长期有效） */
        $r = $pdo->query("SELECT COUNT(*) o, COUNT(DISTINCT patient_id) p,
                IFNULL(SUM(times_total-times_used),0) t,
                IFNULL(SUM((times_total-times_used) * price / NULLIF(times_total,0)),0) v
            FROM member_package_orders
            WHERE status='active' AND times_total>times_used
              AND (valid_until IS NULL OR valid_until>=CURDATE())")->fetch();
        $out['orders'] = (int)$r['o']; $out['patients'] = (int)$r['p'];
        $out['times'] = (int)$r['t']; $out['value'] = round((float)$r['v'], 2);
        /* 即将过期：30 天内到期且还有次数——这批该提前打电话，过期就作废 */
        $r2 = $pdo->query("SELECT COUNT(*) o, IFNULL(SUM(times_total-times_used),0) t
            FROM member_package_orders
            WHERE status='active' AND times_total>times_used
              AND valid_until IS NOT NULL AND valid_until>=CURDATE()
              AND valid_until<=DATE_ADD(CURDATE(), INTERVAL {$soonDays} DAY)")->fetch();
        $out['expiring'] = (int)$r2['o']; $out['expiring_times'] = (int)$r2['t'];
        /* 已过期未用完：次数已经作废，但要说得出"浪费了多少"。
         * 判据不依赖 status——只按有效期与剩余次数算。流转是"让状态追上事实"，
         * 统计口径不能反过来依赖流转有没有跑（第 64 章的教训：口径不能挂在另一个动作上）。 */
        $r3 = $pdo->query("SELECT IFNULL(SUM(times_total-times_used),0) t,
                IFNULL(SUM((times_total-times_used) * price / NULLIF(times_total,0)),0) v
            FROM member_package_orders
            WHERE times_total>times_used AND status IN ('active','expired')
              AND valid_until IS NOT NULL AND valid_until<CURDATE()")->fetch();
        $out['expired_times'] = (int)$r3['t']; $out['expired_value'] = round((float)$r3['v'], 2);
        /* 明细：即将过期的逐条列出（按到期日升序，最急的在前） */
        $st = $pdo->prepare("SELECT o.id, o.patient_id, p.name AS patient_name, p.phone AS patient_phone,
                o.name AS package_name, o.times_total, o.times_used, o.valid_until
            FROM member_package_orders o JOIN patients p ON p.id=o.patient_id
            WHERE o.status='active' AND o.times_total>o.times_used
              AND o.valid_until IS NOT NULL AND o.valid_until>=CURDATE()
              AND o.valid_until<=DATE_ADD(CURDATE(), INTERVAL {$soonDays} DAY)
              AND p.is_deleted=0
            ORDER BY o.valid_until ASC LIMIT 100");
        $st->execute();
        $out['list'] = $st->fetchAll();
    } catch (Throwable $e) {}
    return $out;
}

/* ---------------- 会员两本账对账（余额/积分/卡项次数） ----------------
 *
 * 为什么要有这一段：会员卡上有三个数（余额、积分、卡项已用次数），而每一个数都另有一份
 * 明细账（member_logs 流水、member_pkg_uses 核销明细）。两本账不一致时**没有任何运行时症状**：
 * 页面照常显示、消费照常扣、核销照常过，只是数字对不上——而"钱对不上"这件事，只有主动去比才看得见。
 *
 * 线上实况决定了这条通道必须靠造数取证：库里只有 1 张卡、0 张卡项订单、1 条流水，
 * 四类差异全是 0。0 不等于没问题，等于**还没机会出问题**，所以通道先建好，造数验证它真能报出来。
 *
 * 六类差异，按"能不能从明细复算"分两类处置：
 *   · 明细比卡上的数**多** → 卡上的数少记了，可补（补的是客户的钱/次数，安全方向）；
 *   · 明细比卡上的数**少** → 卡上的数多记了，只报不动（削等于把客户的钱/次数拿走，需要人看）；
 *   · 快照不符（最后一条流水的 balance_after ≠ 卡余额）→ 有写路径绕过了流水，只报不动。
 *
 * 补也要走流水：直接 UPDATE 余额而不记流水，修完流水累计还是短一截，下次对账照样不符——
 * 与第七十四章「合计不许有第二条写路径」是同一个道理：修复动作本身不许绕过账本。
 */

/* 对账：返回六类计数与样本。样本带上算出来的值与卡上的值，人一眼能看出差多少。 */
function member_selfcheck(PDO $pdo, int $sample = 20): array
{
    $out = [
        'cards' => 0, 'pkg_orders' => 0,
        'bal_lt_ledger' => 0, 'bal_gt_ledger' => 0,
        'pts_lt_ledger' => 0, 'pts_gt_ledger' => 0,
        'pkg_lt_uses' => 0, 'pkg_gt_uses' => 0,
        'rec_lt_ledger' => 0, 'rec_gt_ledger' => 0,
        'cons_lt_ledger' => 0, 'cons_gt_ledger' => 0,
        'lvl_diff' => 0,
        'snap_diff' => 0,
        'bal_delta' => 0.0, 'pts_delta' => 0, 'pkg_delta' => 0,
        'rec_delta' => 0.0, 'cons_delta' => 0.0,
        'rows' => [], 'pkg_rows' => [], 'acc_rows' => [], 'snap_rows' => [],
    ];
    $out['cards'] = (int)$pdo->query('SELECT COUNT(*) FROM member_cards')->fetchColumn();
    $out['pkg_orders'] = (int)$pdo->query('SELECT COUNT(*) FROM member_package_orders')->fetchColumn();

    /* 余额/积分：卡上的值 vs 流水累计。流水是账本，卡上的数是账本的余额结果。
     * 空流水（一张卡一条都没有）按 0 算——开卡会写一条 amount=0 的 open 流水，所以真卡不会空。 */
    $q = $pdo->query("SELECT c.id, c.patient_id, c.card_no, c.balance, c.points, c.level,
            c.total_recharge, c.total_consume,
            IFNULL((SELECT SUM(l.amount) FROM member_logs l WHERE l.card_id=c.id), 0) AS led_bal,
            IFNULL((SELECT SUM(l.points_delta) FROM member_logs l WHERE l.card_id=c.id), 0) AS led_pts,
            IFNULL((SELECT SUM(l.amount) FROM member_logs l WHERE l.card_id=c.id AND l.kind='recharge'), 0) AS led_rec,
            IFNULL((SELECT SUM(-l.amount) FROM member_logs l WHERE l.card_id=c.id AND l.kind IN ('consume','pkg_refund')), 0) AS led_cons_raw
        FROM member_cards c");
    foreach ($q->fetchAll() as $r) {
        $db = round((float)$r['balance'], 2);
        $lb = round((float)$r['led_bal'], 2);
        $dp = (int)$r['points'];
        $lp = (int)$r['led_pts'];
        $row = ['card_id' => (int)$r['id'], 'patient_id' => (int)$r['patient_id'], 'card_no' => (string)$r['card_no'],
                'stored' => $db, 'calc' => $lb, 'diff' => round($lb - $db, 2),
                'pts_stored' => $dp, 'pts_calc' => $lp, 'pts_diff' => $lp - $dp];
        if (abs($lb - $db) > 0.01) {
            if ($lb > $db) { $out['bal_lt_ledger']++; $out['bal_delta'] = round($out['bal_delta'] + ($lb - $db), 2); }
            else { $out['bal_gt_ledger']++; }
            if (count($out['rows']) < $sample) $out['rows'][] = $row;
        }
        if ($lp !== $dp) {
            if ($lp > $dp) { $out['pts_lt_ledger']++; $out['pts_delta'] += ($lp - $dp); }
            else { $out['pts_gt_ledger']++; }
            if (count($out['rows']) < $sample && !in_array($row, $out['rows'], true)) $out['rows'][] = $row;
        }

        /* 累计充值 / 累计消费：与余额同一个形状——它们是累加型冗余列（充值加、消费加、退卡减），
         * 与流水之间没有任何强制关系，靠「读现值再写回」维护，任何一处绕过 member_write_log
         * 的动作（历史导入、手工改库、脚本补数）都会让它与账本分叉，而且不报错、不崩，
         * 只是「累计消费」这个数在页面上说谎——它还是会员等级的判定依据。
         * 累计消费按 member_pkg_refund 的 max(0,…) 同口径截断：退卡退得比消费多时卡上记 0，
         * 账本算出来是负数，不截断就会报一条永远修不掉的假差异。 */
        $recDb = round((float)$r['total_recharge'], 2);
        $recLed = round((float)$r['led_rec'], 2);
        $consDb = round((float)$r['total_consume'], 2);
        $consLed = round(max(0.0, (float)$r['led_cons_raw']), 2);
        $lvlCur = (string)$r['level'];
        $lvlCalc = member_level_for($recLed);
        $accDiff = false;
        if (abs($recLed - $recDb) > 0.01) {
            $accDiff = true;
            if ($recLed > $recDb) { $out['rec_lt_ledger']++; $out['rec_delta'] = round($out['rec_delta'] + ($recLed - $recDb), 2); }
            else { $out['rec_gt_ledger']++; }
        }
        if (abs($consLed - $consDb) > 0.01) {
            $accDiff = true;
            if ($consLed > $consDb) { $out['cons_lt_ledger']++; $out['cons_delta'] = round($out['cons_delta'] + ($consLed - $consDb), 2); }
            else { $out['cons_gt_ledger']++; }
        }
        /* 等级：按累计充值自动判定的结果与卡上等级不一致就报出来，但**不计入 mismatch**。
         * 等级允许人工调整（member_level_set 可升可降），代码判不了这次差异是「漏升」还是
         * 「人工降级」，所以它是一类提示而不是缺陷——只有累计充值本次被校正时，修复才会
         * 按「只升不降」把等级跟着升（那时累计变了，等级必须跟着变，是同一件事的两面）。 */
        if (member_level_rank($lvlCalc) !== member_level_rank($lvlCur)) {
            $out['lvl_diff']++;
        }
        if ($accDiff) {
            if (count($out['acc_rows']) < $sample) {
                $out['acc_rows'][] = ['card_id' => (int)$r['id'], 'patient_id' => (int)$r['patient_id'], 'card_no' => (string)$r['card_no'],
                    'level' => $lvlCur, 'lvl_calc' => $lvlCalc,
                    'rec_stored' => $recDb, 'rec_calc' => $recLed, 'rec_diff' => round($recLed - $recDb, 2),
                    'cons_stored' => $consDb, 'cons_calc' => $consLed, 'cons_diff' => round($consLed - $consDb, 2)];
            }
        }
    }

    /* 卡项次数：times_used vs 核销明细条数。核销明细是证据，次数是计数。 */
    $q = $pdo->query("SELECT o.id, o.patient_id, o.package_id, o.times_total, o.times_used, o.status, o.price,
            (SELECT COUNT(*) FROM member_pkg_uses u WHERE u.order_id=o.id) AS uses
        FROM member_package_orders o");
    foreach ($q->fetchAll() as $r) {
        $tu = (int)$r['times_used'];
        $us = (int)$r['uses'];
        if ($tu === $us) continue;
        $row = ['order_id' => (int)$r['id'], 'patient_id' => (int)$r['patient_id'], 'package_id' => (int)$r['package_id'],
                'times_total' => (int)$r['times_total'], 'times_used' => $tu, 'uses' => $us, 'status' => (string)$r['status'],
                'diff' => $us - $tu];
        if ($us > $tu) { $out['pkg_lt_uses']++; $out['pkg_delta'] += ($us - $tu); }
        else { $out['pkg_gt_uses']++; }
        if (count($out['pkg_rows']) < $sample) $out['pkg_rows'][] = $row;
    }

    /* 快照不符：每条流水都记了「变动后余额」，最后一条必须等于卡上的余额。
     * 这一类抓的是「有人绕过 member_write_log 直接改了余额」——那种改法不会留下流水，
     * 累计可能碰巧还对得上（改的是余额而不是流水），只有快照能揭出来。 */
    $q = $pdo->query("SELECT c.id, c.patient_id, c.card_no, c.balance, l.balance_after, l.id AS log_id, l.kind
        FROM member_cards c
        JOIN member_logs l ON l.id = (SELECT MAX(x.id) FROM member_logs x WHERE x.card_id=c.id)");
    foreach ($q->fetchAll() as $r) {
        $db = round((float)$r['balance'], 2);
        $sn = round((float)$r['balance_after'], 2);
        if (abs($db - $sn) <= 0.01) continue;
        $out['snap_diff']++;
        if (count($out['snap_rows']) < $sample) {
            $out['snap_rows'][] = ['card_id' => (int)$r['id'], 'patient_id' => (int)$r['patient_id'],
                'card_no' => (string)$r['card_no'], 'balance' => $db, 'snap' => $sn, 'log_id' => (int)$r['log_id'],
                'kind' => (string)$r['kind'], 'diff' => round($db - $sn, 2)];
        }
    }

    $out['mismatch'] = $out['bal_lt_ledger'] + $out['bal_gt_ledger'] + $out['pts_lt_ledger'] + $out['pts_gt_ledger']
        + $out['pkg_lt_uses'] + $out['pkg_gt_uses']
        + $out['rec_lt_ledger'] + $out['rec_gt_ledger'] + $out['cons_lt_ledger'] + $out['cons_gt_ledger'];
    $out['ok'] = $out['mismatch'] === 0 && $out['snap_diff'] === 0;
    return $out;
}

/* 修复：只补不削。补的方向是「把卡上的数补到流水算出来的数」，不是「给流水再加一笔」——
 * 这一点第一版做错过：余额 60、流水累计 100 时，若按差额给余额加 40 并记一笔 +40 流水，
 * 流水累计变成 140、余额 100，两本账差得更远。差额不是新发生的钱，是**卡上的数落后于账本**，
 * 所以补记流水记 0 元变动、只留变动后余额快照与说明（人看得出这次校正了什么）。
 * 削的一律不动，只报数——余额/次数是客户手里的东西，减之前要有人看过。 */
function member_recon_fix(PDO $pdo, bool $dry = true, int $limit = 0, int $uid = 0, string $uname = 'system'): array
{
    $r = member_selfcheck($pdo, 200);
    $done = ['bal' => 0, 'pts' => 0, 'pkg' => 0, 'rec' => 0, 'cons' => 0];
    $delta = ['bal' => 0.0, 'pts' => 0, 'pkg' => 0, 'rec' => 0.0, 'cons' => 0.0];
    $skip = [];
    $n = 0;
    foreach ($r['rows'] as $row) {
        if ($limit > 0 && $n >= $limit) break;
        $b = (float)$row['diff'];
        $p = (int)$row['pts_diff'];
        if ($b <= 0.01 && $p <= 0) { $skip[] = ['card_id' => $row['card_id'], 'why' => '卡上的数比明细多，只报不动']; continue; }
        $n++;
        if ($dry) {
            if ($b > 0.01) { $done['bal']++; $delta['bal'] = round($delta['bal'] + $b, 2); }
            if ($p > 0) { $done['pts']++; $delta['pts'] += $p; }
            continue;
        }
        $pdo->beginTransaction();
        try {
            $c = member_lock($pdo, (int)$row['patient_id']);
            $newBal = $b > 0.01 ? round((float)$row['calc'], 2) : round((float)$c['balance'], 2);
            $newPts = $p > 0 ? (int)$row['pts_calc'] : (int)$c['points'];
            $pdo->prepare('UPDATE member_cards SET balance=?, points=? WHERE id=?')->execute([$newBal, $newPts, (int)$c['id']]);
            $c['balance'] = $newBal; $c['points'] = $newPts;
            /* 0 元变动 + 快照：记的是「卡上的数校正到账本的值」，不是「又发生了一笔钱」 */
            member_write_log($pdo, $c, 'adjust', 0, 0, '',
                '对账补记：流水累计 ' . $row['calc'] . ' 元 / ' . $row['pts_calc'] . ' 分，卡上原为 ' . $row['stored'] . ' 元 / ' . $row['pts_stored'] . ' 分',
                $uid, $uname);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if ($b > 0.01) { $done['bal']++; $delta['bal'] = round($delta['bal'] + $b, 2); }
        if ($p > 0) { $done['pts']++; $delta['pts'] += $p; }
    }
    foreach ($r['pkg_rows'] as $row) {
        if ($limit > 0 && $n >= $limit) break;
        if ((int)$row['diff'] <= 0) { $skip[] = ['order_id' => $row['order_id'], 'why' => '次数比明细多，明细丢了，只报不动']; continue; }
        $n++;
        $new = (int)$row['uses'];
        $st = $new >= (int)$row['times_total'] ? 'used' : ($row['status'] === 'active' ? 'active' : (string)$row['status']);
        if ($dry) { $done['pkg']++; $delta['pkg'] += (int)$row['diff']; continue; }
        /* 次数是计数、明细是证据：明细多出来几条就说明有核销没计数，按明细补计数。
         * 状态跟着次数走（用满即 used），但不碰已过期/已退款的单子——那是别的动作定的事实。 */
        $pdo->prepare('UPDATE member_package_orders SET times_used=?, status=? WHERE id=?')
            ->execute([$new, $st, (int)$row['order_id']]);
        $done['pkg']++; $delta['pkg'] += (int)$row['diff'];
    }
    /* 累计充值 / 累计消费：与余额同一条原则——把卡上的数补到账本算出的数，多记的只报不动。
     * 等级是累计充值的函数，所以「本次补了累计充值」时按只升不降把等级跟着升；若累计没被改，
     * 等级差异一律不动（那是人工调整的结果，member_level_set 允许升降）。 */
    foreach ($r['acc_rows'] as $row) {
        if ($limit > 0 && $n >= $limit) break;
        $dr = (float)$row['rec_diff'];
        $dc = (float)$row['cons_diff'];
        if ($dr <= 0.01 && $dc <= 0.01) { $skip[] = ['card_id' => $row['card_id'], 'why' => '累计充值/累计消费比账本多，只报不动']; continue; }
        $n++;
        if ($dry) {
            if ($dr > 0.01) { $done['rec']++; $delta['rec'] = round($delta['rec'] + $dr, 2); }
            if ($dc > 0.01) { $done['cons']++; $delta['cons'] = round($delta['cons'] + $dc, 2); }
            continue;
        }
        $pdo->beginTransaction();
        try {
            $c = member_lock($pdo, (int)$row['patient_id']);
            $newRec = $dr > 0.01 ? round((float)$row['rec_calc'], 2) : round((float)$c['total_recharge'], 2);
            $newCons = $dc > 0.01 ? round((float)$row['cons_calc'], 2) : round((float)$c['total_consume'], 2);
            /* 只升不降：累计充值被校正后等级跟着走，但人工调高的等级不能被算回去 */
            $lv = (string)$c['level'];
            if ($dr > 0.01) {
                $calc = member_level_for($newRec);
                if (member_level_rank($calc) > member_level_rank($lv)) $lv = $calc;
            }
            $pdo->prepare('UPDATE member_cards SET total_recharge=?, total_consume=?, level=? WHERE id=?')
                ->execute([$newRec, $newCons, $lv, (int)$c['id']]);
            $c['total_recharge'] = $newRec; $c['total_consume'] = $newCons; $c['level'] = $lv;
            member_write_log($pdo, $c, 'adjust', 0, 0, '',
                '对账补记：累计充值 ' . $row['rec_calc'] . ' 元 / 累计消费 ' . $row['cons_calc'] . ' 元，卡上原为 '
                . $row['rec_stored'] . ' 元 / ' . $row['cons_stored'] . ' 元（等级 ' . $lv . '）',
                $uid, $uname);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if ($dr > 0.01) { $done['rec']++; $delta['rec'] = round($delta['rec'] + $dr, 2); }
        if ($dc > 0.01) { $done['cons']++; $delta['cons'] = round($delta['cons'] + $dc, 2); }
    }
    return ['dry' => $dry, 'fixed' => $done, 'delta' => $delta, 'skipped' => count($skip),
            'skip_rows' => array_slice($skip, 0, 20), 'before' => ['mismatch' => $r['mismatch'], 'snap_diff' => $r['snap_diff'],
            'lvl_diff' => $r['lvl_diff']]];
}
