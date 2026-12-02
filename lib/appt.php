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

/* 自检：返回三类不一致的清单与计数，不写库。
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
    $st = $pdo->prepare("SELECT id, name, visit_date, status FROM appointments
        WHERE visit_id IS NULL AND status IN ('in_visit','done') ORDER BY visit_date DESC, id DESC LIMIT $lim");
    $st->execute();
    $unlinked = $st->fetchAll();
    $st = $pdo->query("SELECT COUNT(*) FROM appointments WHERE visit_id IS NULL AND status IN ('in_visit','done')");
    $unlinkedCnt = (int)$st->fetchColumn();

    /* ④ 就诊本身挂起：挂号日期已过但就诊仍未完成（这类会让「今日就诊中」永远有一个人）。
     *    只报不修——是患者没看完还是没人点完成，得人看。 */
    $st = $pdo->prepare("SELECT v.id, v.patient_id, p.name, v.status, v.registered_at
        FROM visits v JOIN patients p ON p.id = v.patient_id
        WHERE v.status <> 'done' AND DATE(v.registered_at) < CURDATE()
        ORDER BY v.registered_at DESC LIMIT $lim");
    $st->execute();
    $staleVisit = $st->fetchAll();
    $st = $pdo->query("SELECT COUNT(*) FROM visits WHERE status <> 'done' AND DATE(registered_at) < CURDATE()");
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
     * 否则两条预约会被同一条已完成的就诊一起标完成（那是虚高）。 */
    $rows = $pdo->query("SELECT a.id, a.phone, a.visit_date FROM appointments a
        WHERE a.visit_id IS NULL AND a.status IN ('called','in_visit') AND a.visit_date < CURDATE()
        ORDER BY a.id")->fetchAll();
    $find = $pdo->prepare("SELECT v.id, v.finished_at FROM visits v JOIN patients p ON p.id = v.patient_id
        WHERE p.phone_h = ? AND DATE(v.registered_at) = ? AND v.status = 'done' ORDER BY v.id DESC LIMIT 1");
    $up = $pdo->prepare("UPDATE appointments SET status='done', finished_at=?, visit_id=? WHERE id=?");
    $seen = [];
    foreach ($rows as $r) {
        $key = (string)$r['phone'] . '|' . (string)$r['visit_date'];
        if (isset($seen[$key])) continue;
        $find->execute([phone_h((string)$r['phone']), (string)$r['visit_date']]);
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
