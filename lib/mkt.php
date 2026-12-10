<?php
/* 有医帮 - 营销触达（人群筛选 → 批量触达 → 到店归因）
 * 定位：ABC 的「会员营销/短信群发/客户关怀」是把"该维护的人"变成"批量发出去的消息"，
 * 并且能看到发出去之后有没有人回来。本项目原先只有逐条随访任务（一个个打电话），
 * 没有批量触达、没有渠道队列、没有效果归因。
 *
 * 口径取舍：
 *  - 人群一律用聚合 SQL 算（就诊次数/累计消费/末次就诊间隔/会员等级/标签），
 *    不把患者明细拉到 PHP 里循环——上万患者时后者会把请求拖垮；
 *  - 渠道不假装直连网关：站内信立即送达（患者自助查询可读），短信/微信落"待发队列"，
 *    出口是导出 CSV 交服务商，或走 webhook（mkt.batch）推给网关订阅方；
 *  - 归因只认触达之后的就诊（sent_at 之后 30 天内），触达前的消费不算活动效果；
 *  - 逐人正文留痕（content）：复核时能看到到底给谁发了什么，不是只留一个模板。
 * 本库不依赖 api.php：错误抛 InvalidArgumentException。 */
/* 姓名/号码/正文三列密文入库：显式声明依赖，别靠 api.php 的加载顺序（wx.php 那次就是这么撞的）。 */
require_once __DIR__ . '/crypt.php';
require_once __DIR__ . '/name.php';
require_once __DIR__ . '/phone.php';

function mkt_channels(): array {
    return ['inbox' => '站内信', 'sms' => '短信', 'wechat' => '微信', 'phone' => '电话回访'];
}

function mkt_channel_cn(string $c): string {
    return mkt_channels()[$c] ?? $c;
}

function mkt_status_cn(string $s): string {
    return ['draft' => '草稿', 'running' => '执行中', 'sent' => '已发', 'done' => '已完成', 'canceled' => '已取消'][$s] ?? $s;
}

function mkt_target_status_cn(string $s): string {
    return ['queued' => '待发', 'sent' => '已发', 'failed' => '失败', 'skipped' => '跳过', 'arrived' => '已到店'][$s] ?? $s;
}

function mkt_org_name(): string {
    return defined('ORG_NAME') ? (string)ORG_NAME : '有医帮';
}

/* 模板变量：只认这几个占位符，其余原样保留（不做花哨语法，医生看得懂就行） */
function mkt_vars(array $r): array {
    $last = (string)($r['last_at'] ?? '');
    $gap = $last !== '' ? (int)floor((strtotime(date('Y-m-d')) - strtotime(substr($last, 0, 10))) / 86400) : 0;
    return [
        '{姓名}' => (string)($r['name'] ?? ''),
        '{末次就诊}' => $last !== '' ? substr($last, 0, 10) : '—',
        '{间隔天数}' => $gap > 0 ? (string)$gap : '0',
        '{机构}' => mkt_org_name(),
        '{会员等级}' => (string)($r['member_level'] ?? '普通'),
        '{累计消费}' => number_format((float)($r['fee'] ?? 0), 2, '.', ''),
    ];
}

function mkt_render(string $tpl, array $r): string {
    $s = strtr($tpl, mkt_vars($r));
    return mb_substr(trim($s), 0, 600);
}

/* 人群筛选 → SQL。条件都是可选的，空值表示不限。
 * 用 LEFT JOIN + GROUP BY 聚合，HAVING 里判就诊次数/累计消费/末次间隔——
 * 这样"从未就诊的人"也能被筛出来（cnt=0），而不是被 INNER JOIN 悄悄丢掉。 */
function mkt_audience_sql(array $f): array {
    $where = ['p.is_deleted=0']; $args = [];
    $g = (string)($f['gender'] ?? '');
    if ($g !== '') { $where[] = 'p.gender=?'; $args[] = $g; }
    $lv = (string)($f['level'] ?? '');
    if ($lv !== '') { $where[] = 'p.member_level=?'; $args[] = $lv; }
    $tag = trim((string)($f['tag'] ?? ''));
    if ($tag !== '') { $where[] = 'p.tags LIKE ?'; $args[] = '%' . $tag . '%'; }
    if (!empty($f['has_phone'])) $where[] = "p.phone IS NOT NULL AND p.phone<>''";

    $having = [];
    /* 操作符只写比较符：写成 'cnt>=' 会拼出 "cnt cnt>= ?"（语法错、直接 500），
     * 这个错一直藏着——按就诊次数/消费筛选的人群条件从没人填过，填了才炸。 */
    foreach ([['cnt_min', '>=', 'int'], ['cnt_max', '<=', 'int']] as [$k, $op, $t]) {
        if (isset($f[$k]) && $f[$k] !== '' && $f[$k] !== null) { $having[] = "cnt $op ?"; $args[] = (int)$f[$k]; }
    }
    foreach ([['fee_min', '>=', 'num'], ['fee_max', '<=', 'num']] as [$k, $op, $t]) {
        if (isset($f[$k]) && $f[$k] !== '' && $f[$k] !== null) { $having[] = "fee $op ?"; $args[] = (float)$f[$k]; }
    }
    /* 末次就诊间隔：只在"有就诊"的人上有意义；没就诊的人 gap 为空，用条件排除掉 */
    $gapMin = (isset($f['gap_min']) && $f['gap_min'] !== '' && $f['gap_min'] !== null) ? (int)$f['gap_min'] : null;
    $gapMax = (isset($f['gap_max']) && $f['gap_max'] !== '' && $f['gap_max'] !== null) ? (int)$f['gap_max'] : null;
    if ($gapMin !== null || $gapMax !== null) {
        $having[] = 'last_at IS NOT NULL';
        if ($gapMin !== null) { $having[] = 'DATEDIFF(CURDATE(), last_at)>=?'; $args[] = $gapMin; }
        if ($gapMax !== null) { $having[] = 'DATEDIFF(CURDATE(), last_at)<=?'; $args[] = $gapMax; }
    }
    /* 年龄：age 是 varchar（有的存"32"有的存"32岁"），只按能转数字的算，转不出来的不参与年龄筛选 */
    $ageMin = (isset($f['age_min']) && $f['age_min'] !== '' && $f['age_min'] !== null) ? (int)$f['age_min'] : null;
    $ageMax = (isset($f['age_max']) && $f['age_max'] !== '' && $f['age_max'] !== null) ? (int)$f['age_max'] : null;
    if ($ageMin !== null || $ageMax !== null) {
        $where[] = "p.age REGEXP '^[0-9]+'";
        if ($ageMin !== null) { $where[] = 'CAST(p.age AS UNSIGNED)>=?'; $args[] = $ageMin; }
        if ($ageMax !== null) { $where[] = 'CAST(p.age AS UNSIGNED)<=?'; $args[] = $ageMax; }
    }
    if (!empty($f['birthday_month'])) {
        $where[] = 'p.birthdate IS NOT NULL';
    }
    $sql = 'SELECT p.id pid, p.name, p.phone, p.gender, p.age, p.member_level, p.tags, p.birthdate,
            COUNT(v.id) cnt, MAX(v.registered_at) last_at, COALESCE(SUM(v.total_fee),0) fee
            FROM patients p LEFT JOIN visits v ON v.patient_id=p.id
            WHERE ' . implode(' AND ', $where) . '
            GROUP BY p.id' . ($having ? ' HAVING ' . implode(' AND ', $having) : '') . '
            ORDER BY cnt DESC, fee DESC, p.id';
    return [$sql, $args];
}

function mkt_audience_count(PDO $pdo, array $f): int {
    [$sql, $args] = mkt_audience_sql($f);
    $st = $pdo->prepare('SELECT COUNT(*) FROM (' . $sql . ') t');
    $st->execute($args);
    return (int)$st->fetchColumn();
}

function mkt_audience_rows(PDO $pdo, array $f, int $limit = 50): array {
    [$sql, $args] = mkt_audience_sql($f);
    $limit = max(1, min(5000, $limit));
    $st = $pdo->prepare($sql . ' LIMIT ' . $limit);
    $st->execute($args);
    return $st->fetchAll();
}

/* 生日规则的人群：出生日期（月日）等于"今天 + days_before"的人。
 * 估算生日（birthdate_est=1，历史导入按年龄推出来的）也发：问候本身无害，
 * 而排除掉它们会让"全是估算数据"的库一个都发不出去（实测 371 个生日全是估算）。
 * 代价是估算生日可能不准——文案里不写具体岁数，就不至于说错。 */
function mkt_birthday_rows(PDO $pdo, int $daysBefore = 7, int $limit = 500): array {
    $st = $pdo->prepare("SELECT p.id pid, p.name, p.phone, p.gender, p.age, p.member_level, p.tags, p.birthdate,
        (SELECT COUNT(*) FROM visits v WHERE v.patient_id=p.id) cnt,
        (SELECT MAX(v.registered_at) FROM visits v WHERE v.patient_id=p.id) last_at,
        (SELECT COALESCE(SUM(v.total_fee),0) FROM visits v WHERE v.patient_id=p.id) fee
        FROM patients p
        WHERE p.is_deleted=0 AND p.birthdate IS NOT NULL
          AND DATE_FORMAT(p.birthdate,'%m-%d')=DATE_FORMAT(DATE_ADD(CURDATE(), INTERVAL ? DAY),'%m-%d')
        ORDER BY p.id LIMIT " . max(1, min(2000, $limit)));
    $st->execute([$daysBefore]);
    return $st->fetchAll();
}

/* 规则人群：自动活动的人群口径与手工筛选是两套（生日按日期匹配，不是"有生日的人"）。
 * 自动活动重新执行时必须回到规则取人——否则点一次「重跑」会把所有有生日的患者都算进来。 */
function mkt_rule_rows(PDO $pdo, string $kind, int $days, int $limit = 2000): array {
    if ($kind === 'birthday') return mkt_birthday_rows($pdo, $days, $limit);
    $gap = $kind === 'lost_winback' ? max(180, $days) : max(1, $days);
    return mkt_audience_rows($pdo, ['gap_min' => $gap, 'gap_max' => 3650], $limit);
}

function mkt_rules(PDO $pdo): array {    $rows = [];
    foreach ($pdo->query('SELECT * FROM mkt_rules ORDER BY kind')->fetchAll() as $r) {
        $r['on'] = (int)$r['on'];
        $rows[] = $r;
    }
    return $rows;
}

function mkt_rule_save(PDO $pdo, array $d): array {
    $kind = (string)($d['kind'] ?? '');
    if (!in_array($kind, ['birthday', 'sleep_wake', 'lost_winback'], true)) throw new InvalidArgumentException('规则不识别：' . $kind);
    $db = (int)($d['days_before'] ?? 0);
    if ($db < 0 || $db > 720) throw new InvalidArgumentException('天数应在 0-720 之间');
    $ch = (string)($d['channel'] ?? 'inbox');
    if (!isset(mkt_channels()[$ch])) throw new InvalidArgumentException('渠道不识别：' . $ch);
    $tpl = trim((string)($d['template'] ?? ''));
    if ($tpl === '') throw new InvalidArgumentException('文案模板不能为空');
    $pdo->prepare('INSERT INTO mkt_rules (kind,`on`,days_before,channel,template,note) VALUES (?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE `on`=VALUES(`on`), days_before=VALUES(days_before), channel=VALUES(channel), template=VALUES(template)')
        ->execute([$kind, (int)!empty($d['on']), $db, $ch, mb_substr($tpl, 0, 500), (string)($d['note'] ?? '')]);
    return ['rules' => mkt_rules($pdo)];
}

/* 建/改活动（草稿态）。人群条件存 JSON 原样，执行时再按同一份条件取人——
 * 存快照人数（planned_cnt）是为了让"当初打算发给多少人"有据可查。 */
function mkt_campaign_save(PDO $pdo, array $d, int $uid, string $uname): array {
    $id = (int)($d['id'] ?? 0);
    $name = trim((string)($d['name'] ?? ''));
    if ($name === '') throw new InvalidArgumentException('活动名称不能为空');
    $ch = (string)($d['channel'] ?? 'inbox');
    if (!isset(mkt_channels()[$ch])) throw new InvalidArgumentException('渠道不识别：' . $ch);
    $tpl = trim((string)($d['template'] ?? ''));
    if ($tpl === '') throw new InvalidArgumentException('文案模板不能为空');
    $aud = is_array($d['audience'] ?? null) ? $d['audience'] : (json_decode((string)($d['audience'] ?? ''), true) ?: []);
    $planned = mkt_audience_count($pdo, $aud);
    if ($planned <= 0) throw new InvalidArgumentException('按当前条件一个人都没筛到，请放宽条件');
    $cost = (float)($d['cost'] ?? 0);
    if ($cost < 0) throw new InvalidArgumentException('触达成本不能为负');
    if ($id > 0) {
        $st = $pdo->prepare('SELECT status FROM mkt_campaigns WHERE id=?');
        $st->execute([$id]);
        $cur = (string)($st->fetchColumn() ?: '');
        if ($cur === '') throw new InvalidArgumentException('活动不存在');
        /* 已发过的活动不再改人群（改了会和已生成的名单对不上），只允许改名/改文案成本 */
        if ($cur === 'sent' || $cur === 'done') {
            $pdo->prepare('UPDATE mkt_campaigns SET name=?, cost=? WHERE id=?')->execute([mb_substr($name, 0, 80), $cost, $id]);
        } else {
            $pdo->prepare('UPDATE mkt_campaigns SET name=?, channel=?, template=?, audience_json=?, planned_cnt=?, cost=?, status=\'draft\' WHERE id=?')
                ->execute([mb_substr($name, 0, 80), $ch, mb_substr($tpl, 0, 500),
                    mb_substr(json_encode($aud, JSON_UNESCAPED_UNICODE), 0, 1000), $planned, $cost, $id]);
        }
    } else {
        $pdo->prepare('INSERT INTO mkt_campaigns (name, channel, template, audience_json, status, planned_cnt, cost, uid, uname)
            VALUES (?,?,?,?,\'draft\',?,?,?,?)')
            ->execute([mb_substr($name, 0, 80), $ch, mb_substr($tpl, 0, 500),
                mb_substr(json_encode($aud, JSON_UNESCAPED_UNICODE), 0, 1000), $planned, $cost, $uid, mb_substr($uname, 0, 50)]);
        $id = (int)$pdo->lastInsertId();
    }
    $st = $pdo->prepare('SELECT * FROM mkt_campaigns WHERE id=?');
    $st->execute([$id]);
    return ['campaign' => $st->fetch(), 'planned' => $planned];
}

/* 执行：按条件取人 → 逐人渲染正文 → 落目标。
 * 站内信立即算"已发"（患者能立刻在自助查询看到）；短信/微信/电话落待发队列。
 * 已存在的目标（同活动同患者）不重复插入——重复执行不会把名单翻倍。 */
function mkt_run(PDO $pdo, int $id, int $uid, string $uname, int $cap = 2000): array {
    $st = $pdo->prepare('SELECT * FROM mkt_campaigns WHERE id=?');
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) throw new InvalidArgumentException('活动不存在');
    if ($c['status'] === 'canceled') throw new InvalidArgumentException('活动已取消，不能再执行');
    $aud = json_decode((string)$c['audience_json'], true) ?: [];
    /* 自动活动回规则取人：它的 audience_json 只记了"规则痕迹"，不能当筛选条件用 */
    if ((int)$c['auto'] === 1 && (string)$c['rule_kind'] !== '') {
        $rule = null;
        foreach (mkt_rules($pdo) as $r) { if ($r['kind'] === $c['rule_kind']) { $rule = $r; break; } }
        $rows = mkt_rule_rows($pdo, (string)$c['rule_kind'], $rule ? (int)$rule['days_before'] : 0, $cap);
    } else {
        $rows = mkt_audience_rows($pdo, $aud, $cap);
    }
    if (!$rows) throw new InvalidArgumentException('按当前条件一个人都没筛到');
    $ins = $pdo->prepare('INSERT INTO mkt_targets (campaign_id, patient_id, name, phone, content, status, sent_at, error)
        VALUES (?,?,?,?,?,?,?,?)');
    $made = 0; $skip = 0; $noPhone = 0;
    $immediate = $c['channel'] === 'inbox';
    /* 已有名单先取出来：唯一键 (campaign_id, patient_id) 会让重复插入直接抛异常，
     * 与其靠 ON DUPLICATE 猜 rowCount，不如自己判重——重复执行不该把名单翻倍，也不该炸掉请求 */
    $have = [];
    $st = $pdo->prepare('SELECT patient_id FROM mkt_targets WHERE campaign_id=?');
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) $have[(int)$p] = 1;
    foreach ($rows as $r) {
        $pid = (int)$r['pid'];
        if (isset($have[$pid])) { $skip++; continue; }
        $have[$pid] = 1;
        $phone = trim((string)($r['phone'] ?? ''));
        /* 短信/微信没手机号就发不出去：跳过并记原因，别让它一直卡在待发里 */
        if (!$immediate && $c['channel'] !== 'phone' && $phone === '') {
            /* 姓名与正文同样加密：跳过的人在名单里照样留着，"没号码"不改变"他是谁" */
            $ins->execute([$id, (int)$r['pid'], name_enc(mb_substr((string)$r['name'], 0, 50)), '',
                crypt_enc(mkt_render((string)$c['template'], $r)), 'skipped', null, '无手机号，无法发送']);
            $noPhone++;
            continue;
        }
        $ins->execute([$id, (int)$r['pid'], name_enc(mb_substr((string)$r['name'], 0, 50)), phone_enc(mb_substr($phone, 0, 20)),
            crypt_enc(mkt_render((string)$c['template'], $r)), $immediate ? 'sent' : 'queued',
            $immediate ? date('Y-m-d H:i:s') : null, '']);
        $made++;
    }
    $sent = (int)$pdo->query('SELECT COUNT(*) FROM mkt_targets WHERE campaign_id=' . (int)$id . " AND status IN ('sent','arrived')")->fetchColumn();
    $total = (int)$pdo->query('SELECT COUNT(*) FROM mkt_targets WHERE campaign_id=' . (int)$id)->fetchColumn();
    $pdo->prepare('UPDATE mkt_campaigns SET status=?, rendered_cnt=?, sent_cnt=?, started_at=NOW(), uid=?, uname=? WHERE id=?')
        ->execute([$sent > 0 ? 'sent' : 'running', $total, $sent, $uid, mb_substr($uname, 0, 50), $id]);
    return ['campaign_id' => $id, 'made' => $made, 'skipped_dup' => $skip, 'no_phone' => $noPhone, 'sent' => $sent];
}

function mkt_campaigns(PDO $pdo, int $limit = 100): array {
    $limit = max(1, min(500, $limit));
    return $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM mkt_targets t WHERE t.campaign_id=c.id AND t.status='queued') queued_cnt
        FROM mkt_campaigns c ORDER BY c.id DESC LIMIT $limit")->fetchAll();
}

function mkt_get(PDO $pdo, int $id, int $limit = 300): array {
    $st = $pdo->prepare('SELECT * FROM mkt_campaigns WHERE id=?');
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) throw new InvalidArgumentException('活动不存在');
    $limit = max(1, min(2000, $limit));
    $st = $pdo->prepare("SELECT * FROM mkt_targets WHERE campaign_id=? ORDER BY (status='arrived') DESC, id LIMIT $limit");
    $st->execute([$id]);
    return ['campaign' => $c, 'targets' => $st->fetchAll()];
}

function mkt_cancel(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT status FROM mkt_campaigns WHERE id=?');
    $st->execute([$id]);
    if ($st->fetchColumn() === false) throw new InvalidArgumentException('活动不存在');
    $pdo->prepare("UPDATE mkt_campaigns SET status='canceled', finished_at=NOW() WHERE id=?")->execute([$id]);
    /* 待发的目标一并作废（已经发出去的不动，那是既成事实） */
    $n = $pdo->prepare("UPDATE mkt_targets SET status='skipped', error='活动取消' WHERE campaign_id=? AND status='queued'");
    $n->execute([$id]);
    return ['canceled_targets' => $n->rowCount()];
}

/* 导出待发队列（短信/微信交给服务商）：导出即视为交付，标记已发并写清楚"由服务商发送"。
 * 这是没有直连网关时最诚实的做法——不假装自己发了，但也不让队列烂在那里。 */
function mkt_export_rows(PDO $pdo, int $id, bool $mark = true): array {
    $st = $pdo->prepare("SELECT * FROM mkt_targets WHERE campaign_id=? AND status='queued' ORDER BY id");
    $st->execute([$id]);
    $rows = $st->fetchAll();
    if ($mark && $rows) {
        $up = $pdo->prepare("UPDATE mkt_targets SET status='sent', sent_at=NOW(), error='导出 CSV 交付服务商' WHERE id=?");
        foreach ($rows as $r) $up->execute([(int)$r['id']]);
        $sent = (int)$pdo->query('SELECT COUNT(*) FROM mkt_targets WHERE campaign_id=' . (int)$id . " AND status IN ('sent','arrived')")->fetchColumn();
        $pdo->prepare("UPDATE mkt_campaigns SET sent_cnt=?, status='sent' WHERE id=?")->execute([$sent, $id]);
    }
    return $rows;
}

/* 走 webhook 把整批待发消息推给网关订阅方（mkt.batch 事件）。
 * 有订阅方接了就标记已发（网关接手）；没有订阅方就保持待发，不谎报。 */
function mkt_push_batch(PDO $pdo, int $id, int $uid, string $uname): array {
    $st = $pdo->prepare('SELECT * FROM mkt_campaigns WHERE id=?');
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) throw new InvalidArgumentException('活动不存在');
    $st = $pdo->prepare("SELECT * FROM mkt_targets WHERE campaign_id=? AND status='queued' ORDER BY id");
    $st->execute([$id]);
    $rows = $st->fetchAll();
    if (!$rows) throw new InvalidArgumentException('没有待发消息（可能已导出或已发）');
    require_once __DIR__ . '/webhook.php';
    $n = webhook_emit_safe($pdo, 'mkt.batch', [
        'campaign_id' => $id, 'campaign' => $c['name'], 'channel' => $c['channel'],
        'count' => count($rows), 'operator' => $uname,
        'messages' => array_map(fn($r) => ['patient_id' => (int)$r['patient_id'], 'name' => $r['name'],
            'phone' => $r['phone'], 'content' => $r['content']], $rows),
    ]);
    if ($n > 0) {
        $up = $pdo->prepare("UPDATE mkt_targets SET status='sent', sent_at=NOW(), error='已推送网关订阅方' WHERE id=?");
        foreach ($rows as $r) $up->execute([(int)$r['id']]);
        $sent = (int)$pdo->query('SELECT COUNT(*) FROM mkt_targets WHERE campaign_id=' . (int)$id . " AND status IN ('sent','arrived')")->fetchColumn();
        $pdo->prepare("UPDATE mkt_campaigns SET sent_cnt=?, status='sent' WHERE id=?")->execute([$sent, $id]);
    }
    return ['subs' => $n, 'pushed' => $n > 0 ? count($rows) : 0];
}

/* 到店归因：对已发目标找 sent_at 之后 window 天内的就诊，记到店时间与消费。
 * 只认触达之后的就诊——触达前的消费不算活动效果，否则老客户的历史消费会把 ROI 撑爆。 */
function mkt_attr(PDO $pdo, int $id, int $window = 30): array {
    $window = max(1, min(180, $window));
    $st = $pdo->prepare("SELECT * FROM mkt_targets WHERE campaign_id=? AND status IN ('sent','arrived') AND sent_at IS NOT NULL");
    $st->execute([$id]);
    $rows = $st->fetchAll();
    $q = $pdo->prepare('SELECT id, registered_at, COALESCE(total_fee,0) fee FROM visits
        WHERE patient_id=? AND registered_at>=? AND registered_at<DATE_ADD(?, INTERVAL ? DAY) ORDER BY registered_at LIMIT 1');
    $up = $pdo->prepare("UPDATE mkt_targets SET status='arrived', arrived_at=?, arrived_visit_id=?, arrived_fee=? WHERE id=?");
    $arrived = 0; $rev = 0.0;
    foreach ($rows as $r) {
        $q->execute([(int)$r['patient_id'], $r['sent_at'], $r['sent_at'], $window]);
        $v = $q->fetch();
        if (!$v) continue;
        $up->execute([$v['registered_at'], (int)$v['id'], (float)$v['fee'], (int)$r['id']]);
        $arrived++; $rev += (float)$v['fee'];
    }
    $pdo->prepare('UPDATE mkt_campaigns SET arrived_cnt=?, revenue=? WHERE id=?')->execute([$arrived, $rev, $id]);
    return ['arrived' => $arrived, 'revenue' => round($rev, 2), 'window' => $window, 'checked' => count($rows)];
}

function mkt_stats(PDO $pdo): array {
    $c = $pdo->query("SELECT COUNT(*) cnt, SUM(status IN ('sent','done')) sent_cnt FROM mkt_campaigns")->fetch() ?: [];
    /* 已发口径含 arrived：到店是"已发"之后的状态，把它剔出去会让已发数凭空变少 */
    $t = $pdo->query("SELECT COUNT(*) cnt, SUM(status IN ('sent','arrived')) sent, SUM(status='queued') queued,
        SUM(status='arrived') arrived, SUM(status='skipped') skipped,
        COALESCE(SUM(arrived_fee),0) revenue FROM mkt_targets")->fetch() ?: [];
    $month = $pdo->query("SELECT COUNT(*) FROM mkt_targets WHERE created_at>=DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
    $out = [];
    foreach (['cnt', 'sent_cnt'] as $k) $out['camp_' . $k] = (int)($c[$k] ?? 0);
    foreach (['cnt', 'sent', 'queued', 'arrived', 'skipped'] as $k) $out['target_' . $k] = (int)($t[$k] ?? 0);
    $out['revenue'] = round((float)($t['revenue'] ?? 0), 2);
    $out['month_targets'] = (int)$month;
    $out['arrive_rate'] = $out['target_sent'] > 0 ? round($out['target_arrived'] / $out['target_sent'] * 100, 1) : 0.0;
    return $out;
}

/* 自动关怀：按启用的规则找人群 → 建活动并直接执行。
 * 同一天同一规则不重复建（自动活动按"规则+日期"去重），避免 cron 每跑一次就多一个活动。 */
function mkt_auto_scan(PDO $pdo, int $uid, string $uname): array {
    $out = [];
    foreach (mkt_rules($pdo) as $r) {
        if (!$r['on']) { $out[$r['kind']] = ['skipped' => '规则未启用']; continue; }
        $kind = (string)$r['kind'];
        $days = (int)$r['days_before'];
        $rows = mkt_rule_rows($pdo, $kind, $days);
        if (!$rows) { $out[$kind] = ['rows' => 0, 'note' => '今天没有人命中']; continue; }
        $name = ['birthday' => '生日关怀', 'sleep_wake' => '沉睡唤醒', 'lost_winback' => '流失挽回'][$kind] . ' ' . date('Y-m-d');
        $st = $pdo->prepare("SELECT id FROM mkt_campaigns WHERE auto=1 AND rule_kind=? AND DATE(created_at)=CURDATE() LIMIT 1");
        $st->execute([$kind]);
        $cid = (int)($st->fetchColumn() ?: 0);
        if ($cid > 0) { $out[$kind] = ['campaign_id' => $cid, 'note' => '今天已生成过，跳过']; continue; }
        $pdo->prepare('INSERT INTO mkt_campaigns (name, channel, template, audience_json, status, auto, rule_kind, planned_cnt, uid, uname)
            VALUES (?,?,?,?,?,1,?,?,?,?)')
            ->execute([mb_substr($name, 0, 80), $r['channel'], $r['template'],
                $kind === 'birthday' ? json_encode(['birthday_month' => 1], JSON_UNESCAPED_UNICODE) : json_encode(['gap_min' => $kind === 'lost_winback' ? max(180, $days) : $days], JSON_UNESCAPED_UNICODE),
                'draft', $kind, count($rows), $uid, mb_substr($uname, 0, 50)]);
        $cid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO mkt_targets (campaign_id, patient_id, name, phone, content, status, sent_at, error)
            VALUES (?,?,?,?,?,?,?,?)');
        $immediate = $r['channel'] === 'inbox';
        $made = 0;
        foreach ($rows as $x) {
            $phone = trim((string)($x['phone'] ?? ''));
            if (!$immediate && $r['channel'] !== 'phone' && $phone === '') continue;
            $ins->execute([$cid, (int)$x['pid'], name_enc(mb_substr((string)$x['name'], 0, 50)), phone_enc(mb_substr($phone, 0, 20)),
                crypt_enc(mkt_render((string)$r['template'], $x)), $immediate ? 'sent' : 'queued',
                $immediate ? date('Y-m-d H:i:s') : null, '']);
            $made++;
        }
        $sent = (int)$pdo->query('SELECT COUNT(*) FROM mkt_targets WHERE campaign_id=' . $cid . " AND status IN ('sent','arrived')")->fetchColumn();
        $pdo->prepare('UPDATE mkt_campaigns SET status=?, rendered_cnt=?, sent_cnt=?, started_at=NOW() WHERE id=?')
            ->execute([$sent > 0 ? 'sent' : 'running', $made, $sent, $cid]);
        $out[$kind] = ['campaign_id' => $cid, 'rows' => count($rows), 'made' => $made, 'sent' => $sent];
    }
    return $out;
}

/* 站内信：患者自助查询里能读到的消息（按患者 id 取已发的 inbox 目标） */
function mkt_inbox(PDO $pdo, int $pid, int $limit = 20): array {
    if ($pid <= 0) return [];
    $limit = max(1, min(100, $limit));
    $st = $pdo->prepare("SELECT t.id, t.content, t.sent_at, t.read_at, c.name campaign, c.channel
        FROM mkt_targets t JOIN mkt_campaigns c ON c.id=t.campaign_id
        WHERE t.patient_id=? AND c.channel='inbox' AND t.status IN ('sent','arrived')
        ORDER BY t.id DESC LIMIT $limit");
    $st->execute([$pid]);
    return $st->fetchAll();
}
