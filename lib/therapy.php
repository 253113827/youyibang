<?php
/* 理疗预约与执行单（共享库）
 * 为什么单独成库：预约排期、时长计算、划扣次数、撤销复算这四件事互相咬合，
 * 散在 api.php 里必然出现「页面算一套、接口算一套」。这里做成唯一来源。
 * 本库不调用 api.php 的 fail()/ok()：业务错误一律抛 InvalidArgumentException，
 * 由接口层转成 400，页面层转成提示——两层共用同一套判定。 */

/* ---------- 预约状态 ---------- */
function therapy_status_map(): array {
    return [
        'booked'      => '已预约',
        'arrived'     => '已到店',
        'in_progress' => '理疗中',
        'done'        => '已完成',
        'no_show'     => '未到店',
        'cancelled'   => '已取消',
    ];
}
/* 允许的流转：只往前推，不跳级。跳级会让「到店时间/开始时间/结束时间」失去意义 */
function therapy_appt_flow(): array {
    return [
        'booked'      => ['arrived', 'no_show', 'cancelled'],
        'arrived'     => ['in_progress', 'cancelled'],
        'in_progress' => ['done', 'cancelled'],
        'done'        => [],
        /* no_show → arrived 是「纠正通道」，不是跳级：惰性流转（therapy_appt_expire_lazy）
         * 会在跨天时自动把 booked 记成 no_show，它只认状态、认不出"其实来了但没人点"。
         * 不给这条出路的话，一次误判就把记录钉死，柜台想改都改不回来。 */
        'no_show'     => ['arrived'],
        'cancelled'   => [],
    ];
}
function therapy_appt_terminal(): array { return ['done', 'no_show', 'cancelled']; }

/* 过期预约惰性流转：日期已经过去、还停在「已预约」的，一律记成「未到店」。
 *
 * 为什么要有：booked→no_show 原先只有柜台点「未到店」才会写。没人点，昨天的预约
 * 就永远停在 booked——当天的「已预约」虚高、「未到店」永远是 0，爽约这个事实一次
 * 都记不上，柜台翻到昨天还以为是"待来的患者"。跟 therapy_expire_lazy() 一个思路：
 * 事实该由事实本身推出来，不该等人去点。
 *
 * 只处理 appt_date 早于今天的：今天的预约时间过了也算在等（患者可能迟到，
 * 柜台还有机会点「到店」），跨天才判定爽约。
 */
function therapy_appt_expire_lazy(PDO $pdo): int {
    $n = $pdo->exec("UPDATE therapy_appointments SET status='no_show'
        WHERE status='booked' AND appt_date < CURDATE()");
    return (int)$n;
}

function therapy_check_transition(string $from, string $to): void {
    $m = therapy_status_map();
    if (!isset($m[$from])) throw new InvalidArgumentException('预约状态不识别：' . $from);
    if (!isset($m[$to])) throw new InvalidArgumentException('目标状态不识别：' . $to);
    $next = therapy_appt_flow()[$from] ?? [];
    if (!in_array($to, $next, true)) {
        $cn = array_map(fn($k) => $m[$k], $next);
        throw new InvalidArgumentException('不能从「' . $m[$from] . '」直接变成「' . $m[$to] . '」'
            . ($cn ? '，下一步只能是：' . implode('、', $cn) : '，已是终态'));
    }
}

/* ---------- 时长与排期 ---------- */
/* 结束时间 = 开始 + 项目时长。理疗不跨零点（跨零点意味着排期表本身乱了），直接拒 */
function therapy_end_time(string $start, int $minutes): string {
    if (!preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $start)) throw new InvalidArgumentException('预约时间格式不对：' . $start);
    $minutes = max(5, min(480, $minutes));
    $h = (int)substr($start, 0, 2);
    $i = (int)substr($start, 3, 2);
    $tot = $h * 60 + $i + $minutes;
    if ($tot >= 24 * 60) throw new InvalidArgumentException('按项目时长排到次日了，请把时间往前挪');
    return sprintf('%02d:%02d:00', intdiv($tot, 60), $tot % 60);
}
/* 排期冲突：同一执行人同一时间段已有未取消的预约即冲突。
 * 用「开始<他结束 且 结束>他开始」判定重叠，不用字符串比较——时间比较必须落到分钟数上。 */
function therapy_conflict(PDO $pdo, string $date, string $therapist, string $start, string $end, int $excludeId = 0): ?array {
    $therapist = trim($therapist);
    if ($therapist === '') return null; /* 不指定执行人 = 不占人，不做冲突判定 */
    $st = $pdo->prepare("SELECT id, appt_time, end_time, procedure_name, patient_id FROM therapy_appointments
        WHERE appt_date=? AND therapist=? AND status NOT IN ('cancelled','no_show') AND id<>?
          AND appt_time < ? AND end_time > ? ORDER BY appt_time LIMIT 1");
    $st->execute([$date, $therapist, $excludeId, $end, $start]);
    $r = $st->fetch();
    return $r ?: null;
}

/* ---------- 执行单 ---------- */
/* 惰性过期：查的时候把过期的置 expired，不依赖定时任务（诊所服务器没有 cron 也得出正确状态） */
function therapy_expire_lazy(PDO $pdo): int {
    $n = $pdo->exec("UPDATE therapy_orders SET status='expired'
        WHERE status='active' AND valid_until IS NOT NULL AND valid_until < CURDATE()");
    return (int)$n;
}

function therapy_order_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT o.*, p.name AS patient_name, p.phone AS patient_phone
        FROM therapy_orders o LEFT JOIN patients p ON p.id=o.patient_id WHERE o.id=? LIMIT 1');
    $st->execute([$id]);
    $o = $st->fetch();
    if (!$o) throw new InvalidArgumentException('执行单不存在');
    $o['remaining'] = max(0, (int)$o['total_times'] - (int)$o['used_times']);
    return $o;
}

function therapy_order_logs(PDO $pdo, int $orderId): array {
    $st = $pdo->prepare('SELECT * FROM therapy_logs WHERE order_id=? ORDER BY id');
    $st->execute([$orderId]);
    return $st->fetchAll();
}

/* 有效执行次数 = 执行留痕里没有被撤销的那些（撤销在同一 seq 上留一条 revoke）。
 * 这是「可复算」的落点：界面上显示的已用次数必须能被这个数对上。 */
function therapy_valid_exec_count(PDO $pdo, int $orderId): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM therapy_logs l
        WHERE l.order_id=? AND l.action='execute'
          AND NOT EXISTS (SELECT 1 FROM therapy_logs r WHERE r.order_id=l.order_id AND r.action='revoke' AND r.seq=l.seq)");
    $st->execute([$orderId]);
    return (int)$st->fetchColumn();
}

function therapy_write_log(PDO $pdo, int $orderId, int $patientId, int $apptId, string $action,
                           int $seq, int $usedAfter, string $therapist, string $note, int $uid, string $uname): int {
    $pdo->prepare('INSERT INTO therapy_logs (order_id, patient_id, appt_id, action, seq, used_after, therapist, note, uid, uname)
        VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$orderId, $patientId, $apptId, $action, $seq, $usedAfter, mb_substr($therapist, 0, 50),
            mb_substr($note, 0, 255), $uid, mb_substr($uname, 0, 50)]);
    return (int)$pdo->lastInsertId();
}

function therapy_order_create(PDO $pdo, int $patientId, int $procedureId, int $times, string $validUntil,
                              float $amount, string $note, int $uid, string $uname): array {
    if ($patientId <= 0) throw new InvalidArgumentException('缺患者');
    $times = (int)$times;
    if ($times < 1 || $times > 200) throw new InvalidArgumentException('疗程次数需在 1~200 之间');
    $st = $pdo->prepare("SELECT id, name FROM procedure_dict WHERE id=? LIMIT 1");
    $st->execute([$procedureId]);
    $p = $st->fetch();
    if (!$p) throw new InvalidArgumentException('理疗项目不存在');
    if ($validUntil === '') $validUntil = date('Y-m-d', strtotime('+365 days'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $validUntil)) throw new InvalidArgumentException('有效期格式应为 YYYY-MM-DD');
    if ($validUntil < date('Y-m-d')) throw new InvalidArgumentException('有效期不能早于今天');
    $amount = round(max(0, $amount), 2);

    $pdo->prepare('INSERT INTO therapy_orders (patient_id, procedure_id, procedure_name, total_times, used_times,
        valid_until, amount, status, note, created_by) VALUES (?,?,?,?,0,?,?,?,?,?)')
        ->execute([$patientId, (int)$p['id'], (string)$p['name'], $times, $validUntil, $amount, 'active',
            mb_substr($note, 0, 255), $uid]);
    $oid = (int)$pdo->lastInsertId();
    therapy_write_log($pdo, $oid, $patientId, 0, 'create', 0, 0, '', '开单：' . $p['name'] . ' ' . $times . ' 次，有效期至 ' . $validUntil, $uid, $uname);
    return therapy_order_get($pdo, $oid);
}

/* 划扣一次：锁行 → 校验 → 序号自增 → 留痕 → 回填预约。
 * 锁行是必须的：两个理疗师同时点划扣，不加锁就会把 10 次用成 11 次。 */
function therapy_execute(PDO $pdo, int $orderId, int $apptId, string $therapist, string $note, int $uid, string $uname): array {
    $pdo->beginTransaction();
    try {
        therapy_expire_lazy($pdo);
        $st = $pdo->prepare('SELECT * FROM therapy_orders WHERE id=? FOR UPDATE');
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) throw new InvalidArgumentException('执行单不存在');
        if ($o['status'] === 'void') throw new InvalidArgumentException('执行单已作废，不能划扣');
        if ($o['status'] === 'expired' || ($o['valid_until'] && $o['valid_until'] < date('Y-m-d')))
            throw new InvalidArgumentException('执行单已过期（有效期至 ' . $o['valid_until'] . '）');
        if ((int)$o['used_times'] >= (int)$o['total_times'])
            throw new InvalidArgumentException('次数已用完（' . $o['total_times'] . '/' . $o['total_times'] . '）');

        /* 序号取全部留痕的最大值再 +1：撤销留下的空号不复用，留痕才不会互相覆盖 */
        $seq = (int)$pdo->query('SELECT IFNULL(MAX(seq),0) FROM therapy_logs WHERE order_id=' . (int)$orderId)->fetchColumn() + 1;
        $used = (int)$o['used_times'] + 1;

        if ($apptId > 0) {
            $st = $pdo->prepare("SELECT * FROM therapy_appointments WHERE id=? LIMIT 1");
            $st->execute([$apptId]);
            $a = $st->fetch();
            if (!$a) throw new InvalidArgumentException('关联的预约不存在');
            if ((int)$a['patient_id'] !== (int)$o['patient_id']) throw new InvalidArgumentException('预约与执行单不是同一位患者');
        }

        $pdo->prepare('UPDATE therapy_orders SET used_times=?, status=? WHERE id=?')
            ->execute([$used, $used >= (int)$o['total_times'] ? 'used' : 'active', $orderId]);
        therapy_write_log($pdo, $orderId, (int)$o['patient_id'], $apptId, 'execute', $seq, $used,
            $therapist, $note !== '' ? $note : '第 ' . $seq . ' 次划扣', $uid, $uname);
        if ($apptId > 0) {
            $pdo->prepare("UPDATE therapy_appointments SET status='done', order_id=? WHERE id=? AND status<>'done'")
                ->execute([$orderId, $apptId]);
        }
        $pdo->commit();
        $out = therapy_order_get($pdo, $orderId);
        $out['seq'] = $seq;
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* 撤销划扣：只能撤销「最新一次有效执行」。撤销中间那次会让后面的序号与次数对不上账，
 * 所以宁可让操作员按顺序撤，也不允许跳撤。 */
function therapy_revoke(PDO $pdo, int $orderId, string $note, int $uid, string $uname): array {
    if (trim($note) === '') throw new InvalidArgumentException('撤销要写原因');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM therapy_orders WHERE id=? FOR UPDATE');
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) throw new InvalidArgumentException('执行单不存在');
        if ($o['status'] === 'void') throw new InvalidArgumentException('执行单已作废，无需撤销');
        if ((int)$o['used_times'] <= 0) throw new InvalidArgumentException('还没有执行过，无可撤销');

        $st = $pdo->prepare("SELECT l.* FROM therapy_logs l
            WHERE l.order_id=? AND l.action='execute'
              AND NOT EXISTS (SELECT 1 FROM therapy_logs r WHERE r.order_id=l.order_id AND r.action='revoke' AND r.seq=l.seq)
            ORDER BY l.seq DESC LIMIT 1");
        $st->execute([$orderId]);
        $last = $st->fetch();
        if (!$last) throw new InvalidArgumentException('没有可撤销的执行记录');
        /* 只允许撤最新一次：如果它不是最大 seq，说明后面还有有效执行 */
        $maxSeq = (int)$pdo->query("SELECT IFNULL(MAX(seq),0) FROM therapy_logs WHERE order_id=" . (int)$orderId . " AND action='execute'")->fetchColumn();
        if ((int)$last['seq'] !== $maxSeq)
            throw new InvalidArgumentException('只能从最后一次往前撤（当前最后一次是第 ' . $maxSeq . ' 次）');

        $used = max(0, (int)$o['used_times'] - 1);
        $pdo->prepare('UPDATE therapy_orders SET used_times=?, status=? WHERE id=?')
            ->execute([$used, 'active', $orderId]);
        therapy_write_log($pdo, $orderId, (int)$o['patient_id'], (int)$last['appt_id'], 'revoke',
            (int)$last['seq'], $used, (string)$last['therapist'], $note, $uid, $uname);
        $pdo->commit();
        $out = therapy_order_get($pdo, $orderId);
        $out['revoked_seq'] = (int)$last['seq'];
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* 作废执行单：有已执行次数时不允许直接作废（次数已经用掉了，作废会让留痕凭空消失），
 * 要求先把剩余次数处理掉（转卡或退费），或明确写原因强制作废——这里选择「已执行过就拒」，口径更硬。 */
function therapy_order_void(PDO $pdo, int $orderId, string $note, int $uid, string $uname): array {
    if (trim($note) === '') throw new InvalidArgumentException('作废要写原因');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM therapy_orders WHERE id=? FOR UPDATE');
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) throw new InvalidArgumentException('执行单不存在');
        if ($o['status'] === 'void') throw new InvalidArgumentException('已经是作废状态');
        if ((int)$o['used_times'] > 0)
            throw new InvalidArgumentException('已执行 ' . $o['used_times'] . ' 次，不能直接作废（先撤销或按剩余次数退费）');
        $pdo->prepare("UPDATE therapy_orders SET status='void' WHERE id=?")->execute([$orderId]);
        therapy_write_log($pdo, $orderId, (int)$o['patient_id'], 0, 'void', 0, 0, '', $note, $uid, $uname);
        $pdo->commit();
        return therapy_order_get($pdo, $orderId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* ---------- 预约 ---------- */
function therapy_appt_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT a.*, p.name AS patient_name, p.phone AS patient_phone
        FROM therapy_appointments a LEFT JOIN patients p ON p.id=a.patient_id WHERE a.id=? LIMIT 1');
    $st->execute([$id]);
    $a = $st->fetch();
    if (!$a) throw new InvalidArgumentException('预约不存在');
    return $a;
}

function therapy_appt_save(PDO $pdo, array $in, int $uid): array {
    $pid = (int)($in['patient_id'] ?? 0);
    if ($pid <= 0) throw new InvalidArgumentException('缺患者');
    $procId = (int)($in['procedure_id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM procedure_dict WHERE id=? LIMIT 1');
    $st->execute([$procId]);
    $p = $st->fetch();
    if (!$p) throw new InvalidArgumentException('理疗项目不存在');
    $date = (string)($in['appt_date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new InvalidArgumentException('预约日期格式应为 YYYY-MM-DD');
    $time = (string)($in['appt_time'] ?? '');
    $dur = (int)($p['duration_min'] ?? 30);
    if ($dur < 5) $dur = 30;
    $end = therapy_end_time($time, $dur);
    $therapist = trim((string)($in['therapist'] ?? ''));
    $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 255);

    $cf = therapy_conflict($pdo, $date, $therapist, $time, $end);
    if ($cf) throw new InvalidArgumentException('排期冲突：' . $therapist . ' 在 ' . substr($cf['appt_time'], 0, 5)
        . '~' . substr($cf['end_time'], 0, 5) . ' 已有「' . $cf['procedure_name'] . '」');

    $pdo->prepare('INSERT INTO therapy_appointments (patient_id, procedure_id, procedure_name, duration_min,
        appt_date, appt_time, end_time, therapist, status, note, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$pid, (int)$p['id'], (string)$p['name'], $dur, $date, $time, $end, $therapist, 'booked', $note, $uid]);
    return therapy_appt_get($pdo, (int)$pdo->lastInsertId());
}

function therapy_appt_set_status(PDO $pdo, int $id, string $to, int $uid): array {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM therapy_appointments WHERE id=? FOR UPDATE');
        $st->execute([$id]);
        $a = $st->fetch();
        if (!$a) throw new InvalidArgumentException('预约不存在');
        therapy_check_transition((string)$a['status'], $to);
        $pdo->prepare('UPDATE therapy_appointments SET status=? WHERE id=?')->execute([$to, $id]);
        $pdo->commit();
        return therapy_appt_get($pdo, $id);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* ---------- 列表与统计 ---------- */
function therapy_appts_of_day(PDO $pdo, string $date): array {
    therapy_appt_expire_lazy($pdo);   /* 翻到昨天的排期时，未到店的必须已显示为未到店 */
    $st = $pdo->prepare("SELECT a.*, p.name AS patient_name, p.phone AS patient_phone,
        (SELECT COUNT(*) FROM therapy_orders o WHERE o.patient_id=a.patient_id AND o.procedure_id=a.procedure_id AND o.status='active') AS active_orders
        FROM therapy_appointments a LEFT JOIN patients p ON p.id=a.patient_id
        WHERE a.appt_date=? ORDER BY a.appt_time");
    $st->execute([$date]);
    return $st->fetchAll();
}

/* 按天查执行单：当天被划扣过的执行单（执行留痕里的日期），以及当天开的单。
 * 理疗师每天要对的账是「今天做了几次、给谁做的」，所以以留痕日期为准。 */
function therapy_orders_of_day(PDO $pdo, string $date): array {
    therapy_expire_lazy($pdo);
    $st = $pdo->prepare("SELECT o.*, p.name AS patient_name, p.phone AS patient_phone,
        (SELECT COUNT(*) FROM therapy_logs l WHERE l.order_id=o.id AND l.action='execute' AND DATE(l.created_at)=?) AS exec_today,
        (SELECT COUNT(*) FROM therapy_logs l WHERE l.order_id=o.id AND l.action='execute'
            AND NOT EXISTS (SELECT 1 FROM therapy_logs r WHERE r.order_id=l.order_id AND r.action='revoke' AND r.seq=l.seq)) AS exec_valid
        FROM therapy_orders o LEFT JOIN patients p ON p.id=o.patient_id
        WHERE o.id IN (SELECT order_id FROM therapy_logs WHERE DATE(created_at)=?)
           OR DATE(o.created_at)=?
        ORDER BY o.id DESC LIMIT 200");
    $st->execute([$date, $date, $date]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['remaining'] = max(0, (int)$r['total_times'] - (int)$r['used_times']);
    return $rows;
}

function therapy_orders_of_patient(PDO $pdo, int $pid): array {
    therapy_expire_lazy($pdo);
    $st = $pdo->prepare('SELECT * FROM therapy_orders WHERE patient_id=? ORDER BY id DESC');
    $st->execute([$pid]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['remaining'] = max(0, (int)$r['total_times'] - (int)$r['used_times']);
    return $rows;
}

function therapy_dict(PDO $pdo): array {
    $st = $pdo->query("SELECT id, name, price, duration_min, course_times FROM procedure_dict
        WHERE therapy=1 ORDER BY name");
    return $st->fetchAll();
}

function therapy_stats(PDO $pdo, string $date): array {
    therapy_expire_lazy($pdo);
    therapy_appt_expire_lazy($pdo);   /* 过去日期还停在 booked 的先记成未到店，否则爽约数永远是 0 */
    $st = $pdo->prepare("SELECT
        IFNULL(SUM(status='booked'),0) AS booked,
        IFNULL(SUM(status='arrived'),0) AS arrived,
        IFNULL(SUM(status='in_progress'),0) AS in_progress,
        IFNULL(SUM(status='done'),0) AS done,
        IFNULL(SUM(status='no_show'),0) AS no_show,
        IFNULL(SUM(status='cancelled'),0) AS cancelled
        FROM therapy_appointments WHERE appt_date=?");
    $st->execute([$date]);
    $r = $st->fetch() ?: [];
    $st = $pdo->prepare("SELECT COUNT(*) FROM therapy_logs WHERE action='execute' AND DATE(created_at)=?");
    $st->execute([$date]);
    $r['exec_today'] = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) FROM therapy_orders WHERE status='active'");
    $st->execute([]);
    $r['active_orders'] = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) FROM therapy_orders WHERE status='active' AND used_times>=total_times-2 AND used_times<total_times");
    $st->execute([]);
    $r['near_done'] = (int)$st->fetchColumn(); /* 剩 ≤2 次：该提醒续卡了 */
    /* 爽约率：没来的人 ÷ 该来的人（到店/理疗中/已完成/未到店）。取消不算——那是提前说过的，
     * 跟"约了不来"是两件事。分母为 0 时给 0，不给 null（页面要能直接显示百分比）。 */
    $due = (int)$r['arrived'] + (int)$r['in_progress'] + (int)$r['done'] + (int)$r['no_show'];
    $r['no_show_rate'] = $due > 0 ? round((int)$r['no_show'] / $due, 4) : 0.0;
    $r['due_total'] = $due;
    return $r;
}

/* 执行次数与留痕的复算（第八十章）。
 * 缺陷形状：`therapy_orders.used_times` 是「已划扣几次」这个事实的**计数**，而 `therapy_logs` 是
 * 逐笔留痕（每次 execute 记 used_after、撤销记 revoke 并占用同一个 seq）。两者靠写路径维护，
 * 任何绕过 `therapy_write_log()` 的动作（历史导入、手工改库、脚本补数、批量修数）都会让它们分叉，
 * 而且不报错——只是剩余次数、卡项负债、按剩余次数算的退费金额一起错。
 *
 * 留痕比次数更可信：它有 seq（撤销后空号不复用）、有 used_after（每一步的变动后次数），
 * 所以核对按「留痕净次数 − 卡上的次数」算方向，和会员卡项同一条口径（第七十七章）。
 *
 * 补记的方向要注意一处不对称：会员流水里可以塞一条 0 元 adjust，理疗留痕的 action 枚举里
 * **没有 adjust**（create/execute/revoke/void/expire）。硬塞一条 execute 会把次数算多，塞 revoke
 * 又要配一对，所以补计数时**不往凭据里塞假动作**——留痕是凭据、次数是计数，补的是计数，
 * 凭据一个字没动。这次修正靠审计留痕（api 层写 audit），不靠 therapy_logs。 */
function therapy_selfcheck(PDO $pdo, int $sample = 20): array {
    $out = ['orders' => 0, 'cnt_lt_trace' => 0, 'cnt_gt_trace' => 0, 'snap_diff' => 0, 'seq_bad' => 0,
            'delta' => 0, 'rows' => [], 'seq_rows' => [], 'ok' => true];
    $q = $pdo->query("SELECT o.id, o.patient_id, o.procedure_name, o.total_times, o.used_times, o.status,
            (SELECT COUNT(*) FROM therapy_logs l WHERE l.order_id=o.id AND l.action='execute'
                AND NOT EXISTS (SELECT 1 FROM therapy_logs r WHERE r.order_id=o.id AND r.action='revoke' AND r.seq=l.seq)) AS net_exec,
            (SELECT COUNT(*) FROM therapy_logs l WHERE l.order_id=o.id AND l.action='execute') AS all_exec,
            (SELECT COUNT(*) FROM therapy_logs l WHERE l.order_id=o.id AND l.action='revoke') AS revokes,
            (SELECT used_after FROM therapy_logs l WHERE l.order_id=o.id ORDER BY l.id DESC LIMIT 1) AS last_after,
            (SELECT action FROM therapy_logs l WHERE l.order_id=o.id ORDER BY l.id DESC LIMIT 1) AS last_action
        FROM therapy_orders o");
    foreach ($q->fetchAll() as $r) {
        $out['orders']++;
        $tu = (int)$r['used_times'];
        $net = (int)$r['net_exec'];
        $row = ['order_id' => (int)$r['id'], 'patient_id' => (int)$r['patient_id'], 'procedure_name' => (string)$r['procedure_name'],
                'total_times' => (int)$r['total_times'], 'times_used' => $tu, 'net_exec' => $net,
                'all_exec' => (int)$r['all_exec'], 'revokes' => (int)$r['revokes'], 'status' => (string)$r['status'],
                'diff' => $net - $tu];
        $hit = false;
        if ($net > $tu) { $out['cnt_lt_trace']++; $out['delta'] += ($net - $tu); $hit = true; }
        elseif ($net < $tu) { $out['cnt_gt_trace']++; $hit = true; }
        /* 快照：最后一条留痕的 used_after 必须等于卡上的次数。次数对得上但快照对不上，
         * 说明有人改了次数又补了留痕（或改了留痕没改次数）——只看净次数看不出来。 */
        if ((int)$r['last_after'] !== $tu) {
            $out['snap_diff']++;
            $hit = true;
            $row['last_after'] = (int)$r['last_after'];
            $row['last_action'] = (string)($r['last_action'] ?? '');
        }
        if ($hit && count($out['rows']) < $sample) $out['rows'][] = $row;
    }
    /* 留痕自身：同一执行单同一 seq 出现两条 execute，说明撤销后序号被复用——留痕会互相覆盖，
     * 之后按 seq 复算全错。这一类只报不动（改哪条都可能错，要人看）。 */
    $q = $pdo->query("SELECT order_id, seq, COUNT(*) n FROM therapy_logs WHERE action='execute' GROUP BY order_id, seq HAVING COUNT(*)>1");
    foreach ($q->fetchAll() as $r) {
        $out['seq_bad']++;
        if (count($out['seq_rows']) < $sample) $out['seq_rows'][] = ['order_id' => (int)$r['order_id'], 'seq' => (int)$r['seq'], 'n' => (int)$r['n']];
    }
    $out['ok'] = $out['cnt_lt_trace'] === 0 && $out['cnt_gt_trace'] === 0 && $out['snap_diff'] === 0 && $out['seq_bad'] === 0;
    return $out;
}

/* 修复：只补不削，与会员卡项同一条口径。
 * 补的方向是把计数补到留痕净次数；次数比留痕多的（留痕丢了）只报不动——留痕少一条可能是撤销、
 * 也可能是留痕被删，代码判不了，减次数等于替客户把用掉的次数还回去。
 * 状态跟着次数走（用满即 used），但不碰已作废（void）与已过期（expired）——那是别的动作定下的事实。 */
function therapy_recon_fix(PDO $pdo, bool $dry = true, int $uid = 0, string $uname = 'system'): array {
    $r = therapy_selfcheck($pdo, 500);
    $fixed = 0; $delta = 0; $skip = [];
    /* 序号重复的执行单：同一 seq 两条 execute，净次数会多算一条，拿它当依据补计数等于把错抄上去。
     * 先按全库查出这批 id（不受 sample 限制），一律只报不动。 */
    $badSeq = [];
    $q = $pdo->query("SELECT DISTINCT order_id FROM therapy_logs WHERE action='execute' GROUP BY order_id, seq HAVING COUNT(*)>1");
    foreach ($q->fetchAll() as $x) $badSeq[(int)$x['order_id']] = true;
    foreach ($r['rows'] as $row) {
        if (isset($badSeq[(int)$row['order_id']])) {
            $skip[] = ['order_id' => $row['order_id'], 'why' => '序号重复（撤销后序号被复用），留痕净次数不可信，只报不动'];
            continue;
        }
        if ((int)$row['diff'] <= 0) { $skip[] = ['order_id' => $row['order_id'], 'why' => '次数比留痕多（留痕丢了），只报不动']; continue; }
        $new = (int)$row['net_exec'];
        if ($dry) { $fixed++; $delta += (int)$row['diff']; continue; }
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM therapy_orders WHERE id=? FOR UPDATE');
            $st->execute([(int)$row['order_id']]);
            $o = $st->fetch();
            if (!$o) { $pdo->rollBack(); continue; }
            $status = $new >= (int)$o['total_times'] ? 'used'
                : (in_array((string)$o['status'], ['void', 'expired'], true) ? (string)$o['status'] : 'active');
            $pdo->prepare('UPDATE therapy_orders SET used_times=?, status=? WHERE id=?')
                ->execute([$new, $status, (int)$row['order_id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $fixed++; $delta += (int)$row['diff'];
    }
    return ['dry' => $dry, 'fixed' => $fixed, 'delta' => $delta, 'skipped' => count($skip),
            'skip_rows' => array_slice($skip, 0, 20),
            'before' => ['cnt_lt_trace' => $r['cnt_lt_trace'], 'cnt_gt_trace' => $r['cnt_gt_trace'],
                'snap_diff' => $r['snap_diff'], 'seq_bad' => $r['seq_bad']]];
}
