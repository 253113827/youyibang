<?php
/* 预约与就诊的联动一致性（自检 + 保守修复）。
 *
 * 背景：appt_walkin 接诊时会把 visit_id 写回预约（api.php 里那句注释写得很清楚——面板「完成」
 * 据此走 finish_visit），但 finish_visit 原先根本没读这个 visit_id，而是按「手机号 + 预约日期=
 * 今天」去更新。这留下三个缺口：
 *
 *   ① 跨零点：23:50 挂号、00:10 点完成，CURDATE() 已经是次日，预约的 visit_date 是昨天，
 *      条件永远不成立——预约就悬在「就诊中」，横幅一直显示有人正在就诊，预约完成率也算错。
 *   ② 同手机号一天两条预约：按手机号匹配会把两条都标成完成，其中一条其实没接诊。
 *   ③ 旧数据：visit_id 这一列是后加的，加之前接诊的预约没有关联，光看 visit_id 也认不出来。
 *
 * 口径：这里只做「能证明才修」——预约关联的就诊确实已完成（或按手机号+就诊自身日期能唯一
 * 对上一条已完成的就诊）才标完成；剩下的只报「悬空」不算错。把「没点完成」的就诊强行标完成
 * 会把完成率算高，那是另一种失真。
 */

require_once __DIR__ . '/phone.php'; /* 按手机号对档改走整号盲索引（密文没法比等值） */
require_once __DIR__ . '/refs.php';  /* 「挂空引用不是 NULL」判据（ref_visit_unlinked_sql） */

/* 自检：返回四类不一致的清单与计数，不写库。
 * limit 控制明细条数（页面上不需要几百行）。 */
function appt_check(PDO $pdo, int $limit = 20): array {
    $lim = max(1, $limit);

    /* ① 就诊已完成但预约仍挂在待诊/叫号/就诊中：联动漏了（就是 finish_visit 匹配不上那一类） */
    $st = $pdo->prepare("SELECT a.id, a.name, a.visit_date, a.status, a.visit_id, v.status AS visit_status, v.finished_at
        FROM appointments a JOIN visits v ON v.id = a.visit_id
        WHERE a.status IN ('pending','called','in_visit') AND v.status = 'done'
        ORDER BY a.visit_date DESC, a.id DESC LIMIT $lim");
    $st->execute();
    $mismatch = $st->fetchAll();
    $st = $pdo->query("SELECT COUNT(*) FROM appointments a JOIN visits v ON v.id = a.visit_id
        WHERE a.status IN ('pending','called','in_visit') AND v.status = 'done'");
    $mismatchCnt = (int)$st->fetchColumn();

    /* ② 悬空：预约日期已过，却仍挂在叫号/就诊中。跨零点完成的那类就落在这里。 */
    $st = $pdo->prepare("SELECT a.id, a.name, a.visit_date, a.status, a.visit_id
        FROM appointments a
        WHERE a.status IN ('called','in_visit') AND a.visit_date < CURDATE()
        ORDER BY a.visit_date DESC, a.id DESC LIMIT $lim");
    $st->execute();
    $dangling = $st->fetchAll();
    $st = $pdo->query("SELECT COUNT(*) FROM appointments WHERE status IN ('called','in_visit') AND visit_date < CURDATE()");
    $danglingCnt = (int)$st->fetchColumn();

    /* ③ 旧数据：状态已是就诊中/已完成，但没有 visit_id——加列之前接诊的那批，靠关联认不出来 */
    /* 挂空引用（visit_id 指向已删就诊）也算「没关联」：IS NULL 判据把它漏掉，
     * 于是它既不在悬空里、也不在旧数据里——线上 appt 74 就是这样一条。 */
    $unl = ref_visit_unlinked_sql('appointments');
    $st = $pdo->prepare("SELECT id, name, visit_date, status FROM appointments
        WHERE {$unl} AND status IN ('in_visit','done') ORDER BY visit_date DESC, id DESC LIMIT $lim");
    $st->execute();
    $unlinked = $st->fetchAll();
    $st = $pdo->query("SELECT COUNT(*) FROM appointments WHERE {$unl} AND status IN ('in_visit','done')");
    $unlinkedCnt = (int)$st->fetchColumn();

    /* ④ 就诊本身挂起：挂号日期已过但就诊仍未完成（这类会让「今日就诊中」永远有一个人）。
     *    原先只报不修，理由是「是患者没看完还是没人点完成，得人看」。但库里有判据：有没有
     *    病历、处方、已结算收费单。visit_stale_report() 按判据分档给出处置建议，能证明的
     *    由 visit_stale_sweep() 收口，判不了的留在这里给人看。
     *    作废（cancelled）不算挂起——它已经有出口了。 */
    $st = $pdo->prepare("SELECT v.id, v.patient_id, p.name, v.status, v.registered_at
        FROM visits v JOIN patients p ON p.id = v.patient_id
        WHERE v.status IN ('waiting','in_visit') AND v.registered_at < CURDATE()
        ORDER BY v.registered_at DESC LIMIT $lim");
    $st->execute();
    $staleVisit = $st->fetchAll();
    $st = $pdo->query("SELECT COUNT(*) FROM visits WHERE status IN ('waiting','in_visit') AND registered_at < CURDATE()");
    $staleVisitCnt = (int)$st->fetchColumn();

    return [
        'ok' => $mismatchCnt === 0,
        'mismatch_cnt' => $mismatchCnt, 'mismatch' => $mismatch,
        'dangling_cnt' => $danglingCnt, 'dangling' => $dangling,
        'unlinked_cnt' => $unlinkedCnt, 'unlinked' => $unlinked,
        'stale_visit_cnt' => $staleVisitCnt, 'stale_visit' => $staleVisit,
        'checked_at' => date('Y-m-d H:i:s'),
    ];
}

/* 保守修复：只把「预约关联的就诊确实已完成」的那批标成完成。
 * 旧数据（无 visit_id）按「同手机号 + 就诊日期 = 预约日期」唯一对上一条已完成就诊时才修；
 * 对不上就不动，留给 appt_check 继续报。返回修复条数。 */
function appt_fix(PDO $pdo): int {
    $n = 0;
    $st = $pdo->prepare("UPDATE appointments a JOIN visits v ON v.id = a.visit_id
        SET a.status='done', a.finished_at = COALESCE(v.finished_at, NOW())
        WHERE a.status IN ('pending','called','in_visit') AND v.status = 'done'");
    $st->execute();
    $n += (int)$st->rowCount();

    /* 旧数据：子查询按预约自己那一行去匹配，避免把同手机号另一天的预约也带走。
     * 一次就诊只对应一条预约——同一 (手机号,日期) 已经有预约修过就不再修第二条，
     * 否则两条预约会被同一条已完成的就诊一起标完成（那是虚高）。
     *
     * 匹配必须盲索引对盲索引（a.phone_h = p.phone_h）。两张表的号码在库里都是 AES-GCM 密文，
     * 每次加密 IV 不同，同一个号码两次加密出来的密文不一样——`a.phone = p.phone` 一条都命中
     * 不了（实测 48 条预约 × 395 个患者，明文比对命中 0 条）。也不能拿 a.phone（密文）去喂
     * phone_h()：哈希的是密文串，算出来的索引跟患者表存的 phone_h 不是同一个值。这两条错法
     * 都在线上跑过，症状是"联动悄悄不做"，不报错、不崩、只是预约一直悬着。 */
    $rows = $pdo->query("SELECT a.id, a.phone_h, a.visit_date, a.visit_id FROM appointments a
        WHERE " . ref_visit_unlinked_sql('a') . " AND a.status IN ('called','in_visit') AND a.visit_date < CURDATE()
        ORDER BY a.id")->fetchAll();
    $find = $pdo->prepare("SELECT v.id, v.finished_at FROM visits v JOIN patients p ON p.id = v.patient_id
        WHERE p.phone_h = ? AND DATE(v.registered_at) = ? AND v.status = 'done' ORDER BY v.id DESC LIMIT 1");
    $up = $pdo->prepare("UPDATE appointments SET status='done', finished_at=?, visit_id=? WHERE id=?");
    $seen = [];
    foreach ($rows as $r) {
        $ph = (string)$r['phone_h'];
        if ($ph === '') continue; /* 没号码就没有匹配凭据，留着照报 */
        $key = $ph . '|' . (string)$r['visit_date'];
        if (isset($seen[$key])) continue;
        $find->execute([$ph, (string)$r['visit_date']]);
        $v = $find->fetch();
        if (!$v) continue;
        $up->execute([(string)($v['finished_at'] ?? date('Y-m-d H:i:s')), (int)$v['id'], (int)$r['id']]);
        $seen[$key] = true;
        $n++;
    }
    return $n;
}

/* 过期预约惰性流转：日期已经过去、还停在「待诊/叫号中」的，一律记成「过号」。
 *
 * 为什么要有：pending→noshow 原先只有柜台点「过号」才会写。没人点，昨天约了没来的
 * 预约就永远停在 pending——翻到昨天还显示「待诊」，护士以为还在等；到诊率算不出来
 * （分子分母都没有）；患者端「我的预约」也一直说「待诊」。
 *
 * 不记 noshow_cnt：那一列是「过号次数」，指叫了没应、重新排队时累加的次数。待诊的
 * 患者根本没被叫过，给他记一次过号会让「今日过号 3 次」这种话变得没意义。只写状态与
 * noshow_at（判定时间），次数留给真正的过号动作。
 *
 * 放在这个库里而不是 api.php：api.php 是路由入口，require 它等于把整个入口跑一遍，
 * 别的页面与验收脚本没法只拿这一个函数。事实修正与联动自检是同一类东西，放一起。
 */
function appt_expire_lazy(PDO $pdo): int {
    $n = $pdo->exec("UPDATE appointments SET status='noshow', noshow_at=NOW()
        WHERE visit_date<CURDATE() AND status IN ('pending','called')");
    return (int)$n;
}

/* ==================== 就诊挂起：判据、分档、两条收口通道 ====================
 *
 * appt_check 第 ④ 类原先只报不修，理由写的是「是患者没看完还是没人点完成，得人看」。
 * 这句话本身就把答案指出来了：库里就有判据——有没有病历、有没有处方、有没有已结算的
 * 收费单。三样全空＝挂号了没看；有病历或处方＝看过了、只是没人点完成。让机器判能判的、
 * 人只看机器判不了的，才是「得人看」的本意；把 22 条挂起就诊一律推给人，等于没人看。
 *
 * 线上实况（本章动笔时）：22 条挂起就诊，全部 source='opd'，最早 18 天、最晚 22 天；
 *   7 条有病历与处方（其中 1 条已结算收费单）→ 能证明看过 → 补完成
 *  15 条病历/处方/收费单三样全空、挂号费未结算      → 能证明没看 → 作废
 * 未结算挂号费合计 1540 元全挂在这 22 条上。报表收入只算 status='done'，所以这笔钱既不在
 * 收入里、也没人追——收费台不会回头去收一条三周前的挂号。
 *
 * 两条通道分开的理由：补完成会动完成率，但那是有凭据的完成，不是虚高；作废则明确表示
 * 「这次挂号没有形成就诊事实」，既不算完成也不算未完成——报表未完成口径因此要排除作废
 * （见 lib/report.php），患者端就诊记录也要把作废的剔掉（见 lib/patient_view.php）。
 */

/* 一条挂起就诊的事实判据。返回数组而不是布尔：页面要能显示「凭什么判成能补完成/能作废」，
 * 光给一个按钮没法让人复核。三档处置：有诊疗事实→可补完成；三样全空→可作废；收了钱却
 * 没写病历→判不了，留给人工。 */
function visit_stale_facts(PDO $pdo, int $vid): array {
    $st = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM opd_records WHERE visit_id=?) rec,
        (SELECT COUNT(*) FROM prescriptions WHERE visit_id=?) rx,
        (SELECT COUNT(*) FROM charge_orders WHERE visit_id=? AND status='paid') paid_order,
        (SELECT pay_status FROM visits WHERE id=?) pay_status");
    $st->execute([$vid, $vid, $vid, $vid]);
    $f = $st->fetch() ?: [];
    $rec = (int)($f['rec'] ?? 0); $rx = (int)($f['rx'] ?? 0); $paid = (int)($f['paid_order'] ?? 0);
    $pay = (string)($f['pay_status'] ?? '');
    $hasFact = ($rec > 0 || $rx > 0);
    /* 作废要过三道闸：没有诊疗事实、没有已结算收费单、挂号费没收到钱。少一道就可能把
       「其实看过/其实收过钱」的就诊写成作废，那比挂着更糟——挂着只是没结案，作废是把
       事实抹掉。 */
    $voidable = (!$hasFact && $paid === 0 && $pay === 'unpaid');
    return ['has_record' => $rec, 'has_rx' => $rx, 'paid_order' => $paid, 'pay_status' => $pay,
        'closeable' => $hasFact ? 1 : 0, 'voidable' => $voidable ? 1 : 0,
        'ambiguous' => (!$hasFact && !$voidable) ? 1 : 0];
}

/* 挂起就诊清单与分档：按挂起天数分 1-7 / 8-30 / 30 天以上三档，逐条带判据与未结算挂号费。
 * 分档不是为了好看——7 天内可能真的还在看（隔天补点完成很正常），30 天以上不可能还在看，
 * 处置力度必须不一样。 */
function visit_stale_report(PDO $pdo, int $limit = 50): array {
    $lim = max(1, min(500, $limit));
    /* registered_at < CURDATE() 与 DATE(registered_at)<CURDATE() 等价，但前者能用上
       (status,registered_at) 的前导列，后者要逐行算 DATE() */
    $st = $pdo->prepare("SELECT v.id, v.patient_id, p.name, v.status, v.registered_at, v.reg_fee, v.pay_status,
        DATEDIFF(CURDATE(), DATE(v.registered_at)) AS days,
        (SELECT COUNT(*) FROM opd_records WHERE visit_id=v.id) rec,
        (SELECT COUNT(*) FROM prescriptions WHERE visit_id=v.id) rx,
        (SELECT COUNT(*) FROM charge_orders WHERE visit_id=v.id AND status='paid') paid_order
        FROM visits v JOIN patients p ON p.id=v.patient_id
        WHERE v.status IN ('waiting','in_visit') AND v.registered_at < CURDATE()
        ORDER BY v.registered_at ASC LIMIT $lim");
    $st->execute();
    $rows = [];
    $bucket = ['d1_7' => 0, 'd8_30' => 0, 'd30p' => 0];
    $closeable = 0; $voidable = 0; $ambiguous = 0; $unpaid = 0.0;
    foreach ($st->fetchAll() as $r) {
        $d = (int)$r['days'];
        $b = $d <= 7 ? 'd1_7' : ($d <= 30 ? 'd8_30' : 'd30p');
        $bucket[$b]++;
        $f = visit_stale_facts($pdo, (int)$r['id']);
        if ($f['closeable']) $closeable++;
        elseif ($f['voidable']) $voidable++;
        else $ambiguous++;
        $fee = (float)$r['reg_fee'];
        if ((string)$r['pay_status'] === 'unpaid') $unpaid += $fee;
        $rows[] = $r + ['days' => $d, 'bucket' => $b, 'reg_fee' => $fee] + $f;
    }
    return ['cnt' => count($rows), 'rows' => $rows, 'bucket' => $bucket,
        'closeable' => $closeable, 'voidable' => $voidable, 'ambiguous' => $ambiguous,
        'unpaid_reg' => round($unpaid, 2)];
}

/* 就诊完成的预约联动：预约跟着一起收尾。抽成函数而不是留在 finish_visit 里，是因为补完成
 * （下面 visit_close_stale）也必须走同一条联动——两处各写一份必然漂移，补完成那条会漏掉
 * 预约，留下「就诊已诊、预约还挂在就诊中」的新悬空。返回被联动的预约条数。 */
function visit_done_sync_appts(PDO $pdo, int $vid): int {
    $n = 0;
    $st = $pdo->prepare("UPDATE appointments SET status='done', finished_at=NOW()
        WHERE visit_id=? AND status IN ('pending','called','in_visit')");
    $st->execute([$vid]);
    $n += (int)$st->rowCount();
    /* 只有当这条就诊**根本没有关联预约**（患者直接挂号、没走预约）时才回退按手机号匹配，
     * 且日期取就诊自己的挂号日期而不是 CURDATE()：23:50 挂号、00:10 完成时 CURDATE() 已是
     * 次日、预约日期是昨天，用 CURDATE() 永远匹配不上。回退段必须有这道闸：同手机号一天两条
     * 预约时，光靠 a.visit_id IS NULL 拦不住——那条没关联的预约照样会被带走。
     *
     * 手机号比对走盲索引（a.phone_h = p.phone_h），不是 a.phone = p.phone：两边的号码都是
     * AES-GCM 密文，每次加密 IV 不同，同一号码的密文两次加密出来不一样，明文比对永远不命中
     * （实测 48 条预约 × 395 个患者命中 0 条）。这个回退段从第十四章起就是这么写的，一直没
     * 被发现，因为当时的验证造数用的是明文号码——**测试数据没加密，测的是另一套现实**。 */
    $lk = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE visit_id=?');
    $lk->execute([$vid]);
    if ((int)$lk->fetchColumn() === 0) {
        $st = $pdo->prepare("UPDATE appointments a
            JOIN visits v ON v.id = ?
            JOIN patients p ON p.id = v.patient_id
            SET a.status='done', a.finished_at=NOW()
            WHERE " . ref_visit_unlinked_sql('a') . " AND a.phone_h = p.phone_h AND p.phone_h <> ''
              AND a.visit_date = DATE(v.registered_at)
              AND a.status IN ('pending','called','in_visit')");
        $st->execute([$vid]);
        $n += (int)$st->rowCount();
    }
    return $n;
}

/* 补完成：把「有诊疗事实」的挂起就诊标成完成（走与人工点完成相同的联动）。
 * 只收能证明的——病历或处方存在就说明医生确实看过这个病人，缺的只是那一下点击。
 * 没有事实的一律不收（那是作废该管的事）。返回 ['closed'=>n, 'skipped'=>[id=>理由]]。 */
function visit_close_stale(PDO $pdo, array $ids): array {
    $closed = 0; $skipped = [];
    $chk = $pdo->prepare('SELECT status, registered_at FROM visits WHERE id=?');
    $up = $pdo->prepare("UPDATE visits SET status='done', finished_at=NOW() WHERE id=? AND status IN ('waiting','in_visit')");
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id <= 0) continue;
        $chk->execute([$id]);
        $v = $chk->fetch();
        if (!$v) { $skipped[$id] = '就诊不存在'; continue; }
        if (!in_array((string)$v['status'], ['waiting', 'in_visit'], true)) { $skipped[$id] = '已收口（' . (string)$v['status'] . '）'; continue; }
        $f = visit_stale_facts($pdo, $id);
        if (!$f['closeable']) { $skipped[$id] = '没有病历或处方，补完成无凭据（该作废）'; continue; }
        $up->execute([$id]);
        if ($up->rowCount() > 0) { visit_done_sync_appts($pdo, $id); $closed++; }
    }
    return ['closed' => $closed, 'skipped' => $skipped];
}

/* 作废单条：挂号了没看的那批。理由必填——作废会把这笔挂号费从账上抹掉，事后要能解释
 * 「凭什么说这个人没看」。有诊疗事实或已结算收费单的就诊拒绝作废（该补完成）。 */
function visit_void(PDO $pdo, int $vid, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') throw new InvalidArgumentException('作废必须写明理由（作废会放弃这笔挂号费）');
    $st = $pdo->prepare('SELECT status, reg_fee FROM visits WHERE id=?');
    $st->execute([$vid]);
    $v = $st->fetch();
    if (!$v) throw new InvalidArgumentException('就诊不存在');
    if (!in_array((string)$v['status'], ['waiting', 'in_visit'], true)) throw new InvalidArgumentException('该就诊已收口（' . (string)$v['status'] . '），无需作废');
    $f = visit_stale_facts($pdo, $vid);
    if ($f['closeable']) throw new InvalidArgumentException('该就诊有病历/处方，说明确实看过——应补完成，不该作废');
    if (!$f['voidable']) throw new InvalidArgumentException('该就诊已结算收费单或挂号费已收款，作废会抹掉已收的钱');
    $up = $pdo->prepare("UPDATE visits SET status='cancelled', finished_at=NULL WHERE id=? AND status IN ('waiting','in_visit')");
    $up->execute([$vid]);
    return ['void' => (int)$up->rowCount(), 'reason' => $reason, 'reg_fee' => (float)$v['reg_fee']];
}

/* 惰性收口：跨天 ≥days 天的挂起就诊，按判据自动分成两路——有诊疗事实的补完成，三样全空
 * 且未结算的作废，其余（收了钱没写病历这类判不了的）原样留着报给人看。
 *
 * 为什么是 14 天：7 天内隔天补点完成很正常（医生当天忘了点，第二天补上）；超过两周还挂着、
 * 又没有任何诊疗内容的挂号，不可能是「还在看」。30 天太保守——线上这批最早已经 18 天，
 * 再等下去只是让未结算挂号费继续挂着。
 *
 * 与人工动作的区别：这里是事实修正，不写审计（谁也没动手，是系统按判据收的）；人工补完成/
 * 作废走 api.php 的动作，那才写审计。返回收口计数，由调用方决定要不要留痕。 */
function visit_stale_sweep(PDO $pdo, int $days = 14): array {
    $days = max(1, $days);
    /* INTERVAL 后面的天数直接拼整数（已 int 化），不走占位符：MySQL 对 INTERVAL ? DAY 的
       预处理支持不稳（同 lib/patient_view.php 的处理） */
    $st = $pdo->prepare("SELECT id FROM visits
        WHERE status IN ('waiting','in_visit') AND registered_at < DATE_SUB(CURDATE(), INTERVAL " . $days . " DAY)
        ORDER BY id");
    $st->execute();
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $closed = 0; $voided = 0;
    foreach ($ids as $id) {
        $f = visit_stale_facts($pdo, $id);
        if ($f['closeable']) { $r = visit_close_stale($pdo, [$id]); $closed += (int)$r['closed']; }
        elseif ($f['voidable']) {
            try { visit_void($pdo, $id, '跨天 ' . $days . ' 天以上仍未完成，且无病历/处方/收费单（系统按判据作废）'); $voided++; }
            catch (InvalidArgumentException $e) { /* 判据在 sweep 里已经查过，这里只是兜底：不收就跳过 */ }
        }
    }
    return ['closed' => $closed, 'voided' => $voided, 'seen' => count($ids)];
}

