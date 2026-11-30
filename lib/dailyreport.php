<?php
/* 有医帮 - 经营日报（自动生成 + 定时推送）
 * 定位：ABC 的「日报推送」是给店长/管理层用的：每天固定时间把昨日经营结果送到手机/群里，
 * 不用登录后台翻报表。本项目原先只有"进页面看报表"，没人看就等于没有。
 * 口径取舍：
 *  - 数字全部来自 lib/report.php 的同一份实现（收入按 visits.total_fee，退款单列，净收入=收入-退款），
 *    日报、业绩报表、开放 API 三处必须同一个数，否则对账时没人解释得清差在哪；
 *  - 日报落库留档（daily_reports）：每天一份，可回看、可补发；重生成覆盖当天那份（不堆重复）；
 *  - 推送走已有的 webhook 通道（事件 report.daily），不另造一套推送协议；
 *    推送失败要写进日报行（push_msg），"以为推了其实没推"是最容易出事的地方；
 *  - 定时用 cron 每 10 分钟探一次，只在"到了配置时间且当天还没推过"时动作，
 *    这样推送时间改配置就生效，不用改 crontab。
 * 本库不依赖 api.php：错误抛 InvalidArgumentException。 */

require_once __DIR__ . '/report.php';
require_once __DIR__ . '/webhook.php';

function dr_settings(PDO $pdo): array {
    $st = $pdo->query("SELECT k, v FROM appt_settings WHERE k IN ('daily_push_on','daily_push_time','daily_push_note')");
    $kv = [];
    foreach ($st->fetchAll() as $r) $kv[$r['k']] = (string)$r['v'];
    $on = (int)($kv['daily_push_on'] ?? 0);
    $time = (string)($kv['daily_push_time'] ?? '');
    if (!preg_match('/^\d{2}:\d{2}$/', $time)) $time = '08:30';
    return ['on' => $on, 'time' => $time, 'note' => (string)($kv['daily_push_note'] ?? '')];
}
function dr_settings_save(PDO $pdo, array $d): array {
    $on = (int)($d['on'] ?? 0) ? 1 : 0;
    $time = trim((string)($d['time'] ?? ''));
    if (!preg_match('/^\d{2}:\d{2}$/', $time)) throw new InvalidArgumentException('推送时间格式应为 HH:MM');
    list($h, $m) = array_map('intval', explode(':', $time));
    if ($h > 23 || $m > 59) throw new InvalidArgumentException('推送时间超出范围（00:00~23:59）');
    $note = mb_substr(trim((string)($d['note'] ?? '')), 0, 100);
    $ins = $pdo->prepare('INSERT INTO appt_settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)');
    $ins->execute(['daily_push_on', (string)$on]);
    $ins->execute(['daily_push_time', $time]);
    $ins->execute(['daily_push_note', $note]);
    return dr_settings($pdo);
}

/* 生成某日日报。日期必须是 YYYY-MM-DD 且不晚于今天（未来日期没有数据，生成出来一片 0 会被当成"没生意"）。 */
function dr_build(PDO $pdo, string $date): array {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new InvalidArgumentException('日期格式应为 YYYY-MM-DD');
    $ts = strtotime($date);
    if ($ts === false) throw new InvalidArgumentException('日期不合法：' . $date);
    if ($date > date('Y-m-d')) throw new InvalidArgumentException('不能生成未来日期的日报：' . $date);
    $prevDate = date('Y-m-d', strtotime($date . ' -1 day'));

    $cur = report_agg_pdo($pdo, $date, $date);
    $prev = report_agg_pdo($pdo, $prevDate, $prevDate);
    $cmp = [];
    foreach (['visits', 'revenue', 'net_revenue', 'new_patients'] as $k) {
        $cmp[$k] = ['now' => $cur[$k], 'prev' => $prev[$k], 'delta' => report_delta_pdo($cur[$k], $prev[$k])];
    }

    /* 医生榜：只看当日，按收入排序取前 5（日报是给管理层看重点，不是给全院排名） */
    $st = $pdo->prepare("SELECT doctor_id, COUNT(*) visits, COALESCE(SUM(total_fee),0) fee
        FROM visits WHERE DATE(registered_at)=? GROUP BY doctor_id ORDER BY fee DESC LIMIT 5");
    $st->execute([$date]);
    $names = dr_doctor_names($pdo);
    $byDoc = [];
    foreach ($st->fetchAll() as $r) {
        $byDoc[] = ['doctor_id' => (int)$r['doctor_id'],
            'doctor' => $names[(int)$r['doctor_id']] ?? ('医生#' . $r['doctor_id']),
            'visits' => (int)$r['visits'], 'fee' => round((float)$r['fee'], 2)];
    }

    /* 库存：缺货与低库存都要报——缺货影响今天能不能开方，低库存影响明天 */
    $st = $pdo->prepare("SELECT name, stock, min_stock FROM drug_dict WHERE stock<=0 OR stock<min_stock ORDER BY stock ASC LIMIT 6");
    $st->execute();
    $stock = [];
    foreach ($st->fetchAll() as $r) {
        $stock[] = ['name' => (string)$r['name'], 'stock' => round((float)$r['stock'], 2),
            'min_stock' => round((float)$r['min_stock'], 2)];
    }
    $st = $pdo->query("SELECT SUM(stock<=0) out_cnt, SUM(stock<min_stock AND stock>0) low_cnt FROM drug_dict");
    $sc = $st->fetch() ?: [];
    $stockCnt = ['out' => (int)($sc['out_cnt'] ?? 0), 'low' => (int)($sc['low_cnt'] ?? 0)];

    /* 待办：待收款单 / 待随访 / 待处理回调失败（管理层每天该处理的尾巴） */
    $pendCharge = (int)$pdo->query("SELECT COUNT(*) FROM charge_orders WHERE status='pending'")->fetchColumn();
    $pendFollow = (int)$pdo->query("SELECT COUNT(*) FROM followup_tasks WHERE status='pending'")->fetchColumn();
    $failHooks = (int)$pdo->query("SELECT COUNT(*) FROM webhook_deliveries WHERE status='failed'")->fetchColumn();

    return ['date' => $date, 'prev_date' => $prevDate, 'built_at' => date('Y-m-d H:i:s'),
        'metrics' => $cur, 'prev' => $prev, 'cmp' => $cmp, 'doctors' => $byDoc,
        'stock' => $stock, 'stock_cnt' => $stockCnt,
        'todo' => ['pend_charge' => $pendCharge, 'pend_followup' => $pendFollow, 'fail_hook' => $failHooks]];
}

/* 医生名解析：只在本库内用，避免与 api.php 的 doctor_names 口径打架（那边带角色前缀，日报要短名）。
 * 注意 users 表没有 name 列，姓名在 real_name；也不按 role 过滤——管理员本人也会接诊，
 * 只查 role='doctor' 会把他显示成"医生#1"。没填真名时退回账号名。 */
function dr_doctor_names(PDO $pdo): array {
    $st = $pdo->query("SELECT id, username, real_name FROM users");
    $m = [];
    foreach ($st->fetchAll() as $r) {
        $n = trim((string)($r['real_name'] ?? ''));
        if ($n === '') $n = trim((string)($r['username'] ?? ''));
        $m[(int)$r['id']] = $n;
    }
    /* 内置管理员（ADMIN_USER）不在 users 表，uid=1 是历史默认接诊人：用常量兜底，
       否则日报里会出现「医生#1」，管理层看不出那是谁。 */
    if (!isset($m[1]) && defined('ADMIN_USER') && (string)ADMIN_USER !== '') $m[1] = (string)ADMIN_USER;
    return $m;
}

/* 纯文本摘要：微信/短信/群机器人直接可读，不用客户端解析 JSON */
function dr_text(array $d): string {
    $m = $d['metrics']; $c = $d['cmp'];
    $fmt = fn($v) => number_format((float)$v, 2, '.', '');
    $pct = function ($x) {
        if ($x === null) return '（前一日无数据，不可比）';
        return ($x >= 0 ? '+' : '') . $x . '%';
    };
    $lines = [];
    $lines[] = '【有医帮·经营日报】' . $d['date'];
    $lines[] = '接诊 ' . $m['visits'] . ' 人次（已完成 ' . $m['done_visits'] . ($m['unfinished_visits'] > 0 ? '，未完成 ' . $m['unfinished_visits'] : '')
        . '；初诊 ' . $m['first_cnt'] . ' / 复诊 ' . $m['revisit_cnt'] . '），较前一日 ' . $pct($c['visits']['delta']);
    $lines[] = '收入 ¥' . $fmt($m['revenue']) . '（净 ¥' . $fmt($m['net_revenue']) . '），较前一日 ' . $pct($c['revenue']['delta']);
    $lines[] = '新增患者 ' . $m['new_patients'] . ' 人，人均 ¥' . $fmt($m['avg_fee']) . '，复诊率 ' . $m['revisit_rate'] . '%';
    if ($m['refund_cnt'] > 0) $lines[] = '退款 ' . $m['refund_cnt'] . ' 笔 ¥' . $fmt($m['refund_fee']) . '（净收入已扣减）';
    $lines[] = '费用构成（仅已完成就诊）：挂号 ¥' . $fmt($m['reg']) . ' / 中药 ¥' . $fmt($m['herb']) . ' / 治疗 ¥' . $fmt($m['treat']) . ' / 西药 ¥' . $fmt($m['drug']);
    if ($d['doctors']) {
        $parts = [];
        foreach ($d['doctors'] as $x) $parts[] = $x['doctor'] . ' ' . $x['visits'] . ' 人次 ¥' . $fmt($x['fee']);
        $lines[] = '医生榜：' . implode('；', $parts);
    } else {
        $lines[] = '医生榜：当日无接诊';
    }
    $lines[] = '库存：缺货 ' . $d['stock_cnt']['out'] . ' 个 / 低库存 ' . $d['stock_cnt']['low'] . ' 个'
        . ($d['stock'] ? '（' . implode('、', array_map(fn($s) => $s['name'], array_slice($d['stock'], 0, 4))) . '…）' : '');
    $t = $d['todo'];
    $lines[] = '待办：待收费单 ' . $t['pend_charge'] . ' 张 / 待随访 ' . $t['pend_followup'] . ' 人'
        . ($t['fail_hook'] > 0 ? ' / 回调失败 ' . $t['fail_hook'] . ' 条' : '');
    return implode("\n", $lines);
}

/* 落库：同日重生成覆盖（date 唯一键），保留生成时间与推送状态 */
function dr_save(PDO $pdo, array $d, int $uid = 0, string $uname = ''): array {
    $text = dr_text($d);
    $payload = json_encode($d, JSON_UNESCAPED_UNICODE);
    $pdo->prepare("INSERT INTO daily_reports (date, payload, text, uid, uname, created_at)
        VALUES (?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE payload=VALUES(payload), text=VALUES(text), uid=VALUES(uid), uname=VALUES(uname)")
        ->execute([$d['date'], $payload, $text, $uid, mb_substr($uname, 0, 50)]);
    $st = $pdo->prepare('SELECT * FROM daily_reports WHERE date=?');
    $st->execute([$d['date']]);
    return $st->fetch();
}

function dr_get(PDO $pdo, string $date): ?array {
    $st = $pdo->prepare('SELECT * FROM daily_reports WHERE date=?');
    $st->execute([$date]);
    $r = $st->fetch();
    if (!$r) return null;
    $r['data'] = json_decode((string)$r['payload'], true) ?: [];
    return $r;
}

function dr_list(PDO $pdo, int $limit = 60): array {
    $limit = max(1, min(200, $limit));
    /* 列表要能直接看出"那天生意怎么样"，所以把关键指标从载荷里取出来；
     * 取不出来（老记录/载荷损坏）就给 0 而不是让整页报错。 */
    $st = $pdo->query("SELECT id, date, pushed_at, push_ok, push_msg, created_at, uname,
        CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.metrics.visits')) AS SIGNED) visits,
        CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.metrics.revenue')) AS DECIMAL(12,2)) revenue,
        CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.metrics.net_revenue')) AS DECIMAL(12,2)) net_revenue,
        CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.metrics.new_patients')) AS SIGNED) new_patients
        FROM daily_reports ORDER BY date DESC LIMIT $limit");
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        foreach (['visits', 'new_patients'] as $k) $r[$k] = (int)($r[$k] ?? 0);
        foreach (['revenue', 'net_revenue'] as $k) $r[$k] = round((float)($r[$k] ?? 0), 2);
    }
    return $rows;
}

/* 推送：走 webhook 的 report.daily 事件（订阅方自己决定收哪里），并把结果写回日报行。
 * 没有任何订阅时也要落一句"无订阅"，否则页面上看不出"为什么没推"。 */
function dr_push(PDO $pdo, string $date, int $uid = 0, string $uname = ''): array {
    $row = dr_get($pdo, $date);
    if (!$row) throw new InvalidArgumentException('该日期还没有日报，先生成：' . $date);
    $st = $pdo->prepare("SELECT COUNT(*) FROM webhook_subs WHERE active=1 AND (event='report.daily' OR event='*')");
    $st->execute();
    $subs = (int)$st->fetchColumn();
    if ($subs === 0) {
        $pdo->prepare("UPDATE daily_reports SET pushed_at=NOW(), push_ok=0, push_msg='没有启用中的 report.daily 订阅，未推送' WHERE date=?")->execute([$date]);
        return ['ok' => false, 'subs' => 0, 'msg' => '没有启用中的 report.daily 订阅，未推送'];
    }
    $sent = 0;
    /* 记本轮起点 id：投递结果按"本轮新增的留痕"统计，不去猜 payload 字符串匹配（同一天重推时更准） */
    $baseId = (int)$pdo->query("SELECT IFNULL(MAX(id),0) FROM webhook_deliveries")->fetchColumn();
    try {
        $sent = webhook_emit($pdo, 'report.daily', [
            'date' => $date, 'text' => (string)$row['text'], 'metrics' => $row['data']['metrics'] ?? [],
            'todo' => $row['data']['todo'] ?? [], 'generated_by' => $uname !== '' ? $uname : 'system']);
    } catch (Throwable $e) {
        $sent = 0;
    }
    $st = $pdo->prepare("SELECT SUM(status='ok') ok_cnt, SUM(status<>'ok') bad_cnt FROM webhook_deliveries WHERE id>? AND event='report.daily'");
    $st->execute([$baseId]);
    $r = $st->fetch() ?: [];
    $okc = (int)($r['ok_cnt'] ?? 0); $badc = (int)($r['bad_cnt'] ?? 0);
    $msg = $sent === 0 ? '未匹配到订阅（或事件未注册）'
        : ('投递 ' . $sent . ' 条：成功 ' . $okc . ' / 失败 ' . $badc);
    $pdo->prepare('UPDATE daily_reports SET pushed_at=NOW(), push_ok=?, push_msg=? WHERE date=?')
        ->execute([$okc > 0 ? 1 : 0, mb_substr($msg, 0, 200), $date]);
    return ['ok' => $okc > 0, 'subs' => $subs, 'sent' => $sent, 'ok_cnt' => $okc, 'bad_cnt' => $badc, 'msg' => $msg];
}

/* 定时入口的判断：到了配置时间、且昨日日报还没推过，才动作（cron 每 10 分钟调一次也不会重复推） */
function dr_due(PDO $pdo): array {
    $s = dr_settings($pdo);
    if (!$s['on']) return ['due' => false, 'why' => '推送未开启'];
    $now = date('H:i');
    if ($now < $s['time']) return ['due' => false, 'why' => '未到推送时间（' . $s['time'] . '）'];
    $date = date('Y-m-d', strtotime('-1 day'));
    $row = dr_get($pdo, $date);
    if ($row && $row['pushed_at']) return ['due' => false, 'why' => '昨日日报已推送（' . $row['pushed_at'] . '）'];
    return ['due' => true, 'why' => '', 'date' => $date, 'time' => $s['time']];
}
