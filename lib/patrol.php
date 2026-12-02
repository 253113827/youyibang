<?php
/* 有医帮 · 安全巡检台账（等保「制度与记录」里"巡检记录留存"那一条）
 *
 * 缺口：制度 4.1 写着"每日检查备份/异地副本/审计链，每周检查账号与失败登录，巡检记录留存，
 * 异常项写明处置结论"——但系统里**没有地方记这件事**。记录只存在于运维的脑子里和聊天记录里，
 * 测评时问一句"上个月的巡检记录呢"，只能翻聊天记录。
 *
 * 做法：把"能自动查的"自动查出来（复用安全中心已有的单点实现，不另写一份判断逻辑），
 * 落成一条台账记录；人只需要写"异常怎么处置了"并签收。这样台账里既有机器看到的实况，
 * 也有人的处置结论——两者缺一，这条记录就不成立：
 *   - 只有机器数据没有人签收 → 证明不了"有人看过"；
 *   - 只有人写"一切正常"没有机器数据 → 证明不了"当时确实正常"。
 *
 * 口径：
 *   - 每天一条（kind=daily）、每周一条（kind=weekly），同一天重复采集就更新同一条（不刷一堆重复行）；
 *   - 自动采集的项 st 是 ok/warn/bad；需要人判断的项 st 是 manual（如"账号清单与实际在岗人员是否一致"，
 *     机器只能给出"启用 N 个、90 天未登录 M 个"，对不上人还是得人看）；
 *   - 有异常（warn/bad）而没写处置结论 → 拒绝签收。制度要求"异常项写明处置结论"，
 *     允许空结论等于把这条制度架空。
 */

require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/sec.php';
require_once __DIR__ . '/crypt.php'; /* 加密覆盖面：密钥是否在位、密文里是否还混着明文行 */

/* 磁盘余量：php-fpm 受 open_basedir 限制，disk_free_space('/') 在页面侧可能取不到，
 * 所以 cron 采集脚本会另写一份 /www/backup/yyb/disk_state.json 作为兜底。
 * 取不到就报"取不到"，不假装 0%（0% 会被读成"磁盘满了"）。 */
function patrol_disk(): array {
    $tot = @disk_total_space('/');
    $free = @disk_free_space('/');
    if ($tot !== false && $free !== false && $tot > 0) {
        return ['src' => 'live', 'total' => (float)$tot, 'free' => (float)$free,
            'used_pct' => round(($tot - $free) / $tot * 100, 1)];
    }
    $f = '/www/backup/yyb/disk_state.json';
    if (is_file($f)) {
        $j = json_decode((string)@file_get_contents($f), true);
        if (is_array($j) && isset($j['used_pct'])) return $j + ['src' => 'cron'];
    }
    return ['err' => '取不到（open_basedir 限制且无 cron 状态文件）'];
}

/* 一项检查的构造器：统一字段，免得各处拼出不一样的形状 */
function patrol_item(string $k, string $st, string $detail): array {
    return ['k' => $k, 'st' => $st, 'detail' => $detail];
}

/* 采集当前实况。$kind = daily|weekly。
 * 所有判断都调安全中心已有的函数（sec_backup_status / sec_offsite_status / audit_chain_check /
 * sec_exposure / sec_patch_status / sec_stats），不在本文件里另写一套阈值——两套阈值必然漂移。 */
function patrol_items(PDO $pdo, string $kind = 'daily'): array {
    $items = [];

    /* ① 备份是否生成 */
    $bk = sec_backup_status();
    $own = $bk[0] ?? [];
    if (empty($own['exists']) || empty($own['readable'])) {
        $items[] = patrol_item('备份生成', 'bad', '备份目录不可读（' . ($own['dir'] ?? '/www/backup/yyb') . '）');
    } elseif (empty($own['fresh'])) {
        $items[] = patrol_item('备份生成', 'bad', '最近一份备份已 ' . ($own['latest_ago_h'] ?? '?') . ' 小时（应小于 36）');
    } else {
        $items[] = patrol_item('备份生成', 'ok', '最近一份备份 ' . $own['latest_ago_h'] . ' 小时前（共 ' . $own['cnt'] . ' 份）');
    }

    /* ② 异地副本是否拉取 */
    $os = sec_offsite_status($pdo);
    if (empty($os['configured'])) {
        $items[] = patrol_item('异地副本', 'bad', '从未拉取（本机执行 scripts/backup_pull.sh）');
    } elseif (!empty($os['stale'])) {
        $items[] = patrol_item('异地副本', 'bad', '回执已 ' . ($os['age_h'] ?? '?') . ' 小时（超 48 小时按过期处理）');
    } elseif ($os['same_as_latest'] === false) {
        $items[] = patrol_item('异地副本', 'warn', '拉到的不是服务器当前那份备份（副本 ' . ($os['latest_file'] ?? '') . ' 已更新）');
    } elseif ($os['anchor_ok'] === false) {
        $items[] = patrol_item('异地副本', 'bad', '异地链锚与服务器同一行对不上（可能被整段重算）');
    } else {
        $items[] = patrol_item('异地副本', 'ok', '回执 ' . ($os['age_h'] ?? '?') . ' 小时前，与服务器当前备份一致');
    }

    /* ③ 审计链自检 */
    $ch = audit_chain_check($pdo);
    $sigBad = (int)($ch['sig_bad_cnt'] ?? 0);
    if (empty($ch['ok']) || $sigBad > 0) {
        $items[] = patrol_item('审计链自检', 'bad',
            '断链 ' . (int)($ch['broken_cnt'] ?? 0) . ' / 篡改 ' . (int)($ch['tampered_cnt'] ?? 0) . ' / 签名不符 ' . $sigBad
            . (empty($ch['sig_key']) ? '（密钥读不到）' : ''));
    } else {
        $items[] = patrol_item('审计链自检', 'ok', '链完整、签名全部对得上（' . (int)($ch['total'] ?? 0) . ' 行）');
    }

    /* ③-b 库外锚点：链尾被挪出库的那份签名文件。链自检查不出「连锚一起改」，
     * 库外锚点能查——只改库则锚比实际链尾靠后，只改文件则签名不符。
     * 状态分三种：一致 / 不一致（篡改迹象）/ 无法比对（保护降级，不是被改）。 */
    $an = audit_anchor_file_check($pdo);
    if ($an['ok'] === false) {
        $items[] = patrol_item('审计库外锚点', 'bad', $an['msg']);
    } elseif ($an['ok'] === null) {
        $items[] = patrol_item('审计库外锚点', 'warn', $an['msg']);
    } else {
        $items[] = patrol_item('审计库外锚点', 'ok', $an['msg']);
    }

    /* ④ 端口暴露面 */
    $exp = sec_exposure();
    if ((int)$exp['bad'] > 0) {
        $items[] = patrol_item('端口暴露面', 'bad', $exp['summary']);
    } else {
        $items[] = patrol_item('端口暴露面', 'ok', '监听 ' . (int)$exp['total'] . ' 个，无暴露不当项（采集于 ' . ($exp['at'] ?: '未采集') . '）');
    }

    /* ⑤ 补丁：先看"未打 CVE"，再看安全敏感组件待更新数。
     * 顺序不能反：待更新 145 个里绝大多数是功能更新，按总数报警等于天天报警、等于没报警；
     * 真正要人动手的是"装了但没打上的 CVE"（口径见 scripts/patch_scan.sh）。 */
    $pat = sec_patch_status();
    $cve = (int)($pat['cve_total'] ?? -1);
    if ($cve < 0) {
        $items[] = patrol_item('安全补丁', 'warn', '未采集 CVE 口径（采集脚本未升级）');
    } elseif ($cve > 0) {
        $names = array_map(function ($x) { return (string)($x['n'] ?? '') . '(' . (int)($x['cve'] ?? 0) . ')'; },
            array_slice((array)($pat['sec_pkgs'] ?? []), 0, 5));
        $items[] = patrol_item('安全补丁', 'bad', $cve . ' 个 CVE 未打，涉及 ' . (int)($pat['cve_pkgs'] ?? 0) . ' 个组件：' . implode('、', $names));
    } else {
        $items[] = patrol_item('安全补丁', 'ok', '无未打 CVE（全库待更新 ' . (int)($pat['total'] ?? 0) . ' 个功能更新）');
    }
    $core = (int)($pat['core_total'] ?? -1);
    if ($core < 0) {
        $items[] = patrol_item('补丁状态', 'warn', '核心组件未统计（采集脚本未升级）');
    } elseif ($core > 0) {
        $items[] = patrol_item('补丁状态', 'warn', '核心组件待更新 ' . $core . ' 个：' . implode('、', array_slice((array)($pat['core'] ?? []), 0, 5)));
    } else {
        $items[] = patrol_item('补丁状态', 'ok', '核心组件无需更新（全库 ' . (int)($pat['total'] ?? 0) . ' 个）');
    }
    /* ⑤-b 业务组件：dnf 管不到，只报版本；它们到期（PHP 8.2 安全支持 2026-12-31、MySQL 5.7 已停更）
     * 不会体现在任何 dnf 计数里，所以必须单列一行，否则巡检永远看不出这两颗定时炸弹 */
    $biz = (array)($pat['biz'] ?? []);
    if (!empty($biz['php'])) {
        $items[] = patrol_item('业务组件版本', 'ok', 'PHP ' . $biz['php'] . ' / nginx ' . ($biz['nginx'] ?? '?')
            . ' / MySQL ' . ($biz['mysql'] ?? '?') . '（源码编译，dnf 不含，走面板升级）');
    }

    /* ⑤-c 加密覆盖面：加密到底做了没有、有没有半拉子（密文里混着明文行），巡检必须能看出来。
     * 只看"仍明文行数"与"无盲索引行数"两个数——拿密文做 GROUP BY 或拿密文判空都会算错，
     * 口径见 lib/name.php / lib/phone.php。密钥读不到要单列 bad：那时新写入的字段根本不加密，
     * 而页面看着一切正常（明文本来就"能读"），这是最容易被漏掉的一种坏法。 */
    $cs = crypt_status($pdo);
    $plainAll = (int)$cs['plain'] + (int)$cs['clin_plain'] + (int)$cs['clin_json_plain']
              + (int)$cs['rx_plain'] + (int)$cs['phone_plain'] + (int)$cs['name_plain'] + (int)$cs['id_plain']
              + (int)$cs['free_plain'];
    $noIdx = 0;
    try {
        $noIdx = (int)$pdo->query("SELECT COUNT(*) FROM patients
            WHERE (phone<>'' AND (phone_h='' OR phone_h IS NULL))
               OR (name<>'' AND (name_h='' OR name_h IS NULL))
               OR (id_card<>'' AND (id_h='' OR id_h IS NULL))")->fetchColumn();
    } catch (Throwable $e) {}
    /* 密钥这一项必须按 web 进程（www）的视角判，不能按巡检自身的视角判：巡检以 root 跑，
     * root 读什么都成功，于是"密钥正常"永远成立——而真正做解密的是 php-fpm 的 www。
     * 本项踩过的形态：密钥目录被改成 0600（连 x 位都没有），www 连目录都穿不过去，
     * 全站姓名/手机号一起变成"［密文无法解密］"，接口不报错、加密统计数字照样全绿
     * （那些数字数的是库里的密文行数，跟当前进程读不读得到密钥无关）。 */
    $kp = crypt_key_perm_web();
    if ($kp['verdict'] !== 'ok') {
        $items[] = patrol_item('加密覆盖面', 'bad',
            '数据密钥 web 进程读不到（' . $kp['verdict'] . '）：' . $kp['hint']
            . '——' . $kp['path'] . '（目录 ' . $kp['dir_mode'] . ' / 文件 ' . $kp['file_mode'] . '，属 ' . $kp['file_owner'] . '）。'
            . '此时全站加密字段会显示"［密文无法解密］"，而接口与统计都不报错，只有页面看得出');
    } elseif ($plainAll > 0 || $noIdx > 0) {
        $items[] = patrol_item('加密覆盖面', 'warn',
            '仍明文 ' . $plainAll . ' 行（病历正文 ' . (int)$cs['plain'] . '、临床文本 ' . (int)$cs['clin_plain']
            . '、结构化列 ' . (int)$cs['clin_json_plain'] . '、处方 ' . (int)$cs['rx_plain'] . '、手机号 ' . (int)$cs['phone_plain']
            . '、姓名 ' . (int)$cs['name_plain'] . '、证件号 ' . (int)$cs['id_plain']
            . '、档案自由文本/代煎收件/随访与家属备注 ' . (int)$cs['free_plain'] . '）；无盲索引 ' . $noIdx . ' 份档案（跑 scripts/name_backfill.php）');
    } else {
        $items[] = patrol_item('加密覆盖面', 'ok',
            '病历/临床文本/结构化列/处方/手机号/姓名/证件号/档案自由文本/随访与家属备注全部密文入库，盲索引齐全（姓名 ' . (int)$cs['name_index']
            . ' 行、证件号 ' . (int)$cs['id_index'] . ' 行、号码 ' . (int)$cs['phone_index'] . ' 行）');
    }

    /* ⑥ 登录失败是否异常集中 */
    $st = sec_stats($pdo);
    $fail = (int)($st['today_fail'] ?? 0);
    $locked = count((array)($st['locked'] ?? []));
    $ipLock = (array)($st['ip_lock'] ?? []);
    if ($locked > 0 || !empty($ipLock['blocked'])) {
        $items[] = patrol_item('失败登录集中度', 'warn',
            '今日失败 ' . $fail . ' 次，锁定账号 ' . $locked . ' 个'
            . (!empty($ipLock['blocked']) ? '，来源 IP 被限速（' . (int)($ipLock['fails'] ?? 0) . ' 次失败）' : ''));
    } else {
        $items[] = patrol_item('失败登录集中度', 'ok', '今日失败 ' . $fail . ' 次，无锁定账号');
    }

    /* ⑦ 磁盘余量 */
    $d = patrol_disk();
    if (isset($d['err'])) {
        $items[] = patrol_item('磁盘余量', 'warn', $d['err']);
    } elseif ($d['used_pct'] >= 90) {
        $items[] = patrol_item('磁盘余量', 'bad', '已用 ' . $d['used_pct'] . '%（' . ($d['src'] === 'cron' ? 'cron 采集' : '实时') . '）');
    } elseif ($d['used_pct'] >= 80) {
        $items[] = patrol_item('磁盘余量', 'warn', '已用 ' . $d['used_pct'] . '%（' . ($d['src'] === 'cron' ? 'cron 采集' : '实时') . '）');
    } else {
        $items[] = patrol_item('磁盘余量', 'ok', '已用 ' . $d['used_pct'] . '%（' . ($d['src'] === 'cron' ? 'cron 采集' : '实时') . '）');
    }

    if ($kind === 'weekly') {
        /* ⑧ 账号清单：机器只能报数，"跟实际在岗人员是否一致"必须人判断 → manual */
        $nAct = 0; $nIdle = 0;
        try {
            $nAct = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE active=1')->fetchColumn();
            $nIdle = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE active=1 AND (last_login_at IS NULL OR last_login_at < (NOW() - INTERVAL 90 DAY))')->fetchColumn();
        } catch (Throwable $e) {}
        $items[] = patrol_item('账号清单核对', 'manual', '启用 ' . $nAct . ' 个账号，其中 90 天未登录 ' . $nIdle . ' 个——与实际在岗人员是否一致需人工核对');
        /* ⑨ 权限复核：同样只能提示 */
        $roles = [];
        try {
            foreach ($pdo->query('SELECT role, COUNT(*) c FROM users WHERE active=1 GROUP BY role')->fetchAll() as $r) {
                $roles[] = $r['role'] . '×' . $r['c'];
            }
        } catch (Throwable $e) {}
        $items[] = patrol_item('权限复核', 'manual', '当前角色分布：' . (implode('、', $roles) ?: '无') . '——是否仍与岗位职责匹配需人工确认');
    }

    $abn = 0; $manual = 0;
    foreach ($items as $it) {
        if ($it['st'] === 'bad' || $it['st'] === 'warn') $abn++;
        if ($it['st'] === 'manual') $manual++;
    }
    return ['kind' => $kind, 'items' => $items, 'abnormal' => $abn, 'manual' => $manual,
        'at' => date('Y-m-d H:i:s')];
}

/* 写一条台账：同一天同一类只有一条，重复采集更新它（不刷重复行，也不丢人的签收）。
 * 人的签收字段（conclusion/signed_*）在机器重复采集时保留——否则早上签收过，中午 cron 一跑就被清空，
 * 台账看起来像"没人签过"。 */
function patrol_save(PDO $pdo, string $kind, array $p, bool $auto = true, int $uid = 0, string $username = ''): array {
    $date = date('Y-m-d');
    $st = $pdo->prepare('SELECT id, conclusion, signed_uid, signed_at FROM sec_patrol WHERE patrol_date=? AND kind=?');
    $st->execute([$date, $kind]);
    $old = $st->fetch();
    $json = json_encode(['items' => $p['items'], 'abnormal' => $p['abnormal'], 'manual' => $p['manual'], 'at' => $p['at']], JSON_UNESCAPED_UNICODE);
    if ($old) {
        $pdo->prepare('UPDATE sec_patrol SET items_json=?, abnormal_cnt=?, auto=? WHERE id=?')
            ->execute([$json, (int)$p['abnormal'], $auto ? 1 : 0, (int)$old['id']]);
        return ['id' => (int)$old['id'], 'signed' => (int)$old['signed_uid'] > 0, 'created' => false];
    }
    $pdo->prepare('INSERT INTO sec_patrol (patrol_date, kind, items_json, abnormal_cnt, auto, created_at) VALUES (?,?,?,?,?,NOW())')
        ->execute([$date, $kind, $json, (int)$p['abnormal'], $auto ? 1 : 0]);
    return ['id' => (int)$pdo->lastInsertId(), 'signed' => false, 'created' => true];
}

/* 签收：写处置结论。有异常而结论为空 → 拒收（制度要求"异常项写明处置结论"）。 */
function patrol_sign(PDO $pdo, int $id, string $conclusion, int $uid, string $username): array {
    $conclusion = trim($conclusion);
    $st = $pdo->prepare('SELECT * FROM sec_patrol WHERE id=?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) throw new InvalidArgumentException('台账记录不存在');
    $abn = (int)$row['abnormal_cnt'];
    if ($abn > 0 && $conclusion === '') {
        throw new InvalidArgumentException("本次有 {$abn} 项异常，必须写明处置结论");
    }
    if ($conclusion === '') $conclusion = '各项正常，无需处置';
    $pdo->prepare('UPDATE sec_patrol SET conclusion=?, signed_uid=?, signed_username=?, signed_at=NOW() WHERE id=?')
        ->execute([$conclusion, $uid, $username, $id]);
    /* 签收动作本身进业务审计链：台账是记录，签收是行为，行为要留痕 */
    audit_log_insert($pdo, [
        'uid' => $uid, 'username' => $username, 'role' => 'security',
        'action' => 'sec_patrol_sign', 'target_type' => 'sec_patrol', 'target_id' => (string)$id,
        'summary' => $row['kind'] . '巡检签收（异常 ' . $abn . ' 项）：' . mb_substr($conclusion, 0, 120),
        'ip' => sec_client_ip(), 'created_at' => date('Y-m-d H:i:s'),
    ]);
    return ['id' => $id, 'abnormal' => $abn, 'conclusion' => $conclusion];
}

/* 台账列表（给页面用）：默认最近 60 天，按日期倒序。 */
function patrol_list(PDO $pdo, int $days = 60): array {
    /* items_json 必须带出来：页面要展开"当时到底哪几项异常"，只给一个结论框等于让人凭记忆写处置。
     * （第一版漏了这一列，页面上签收区只剩标题和一个按钮，逐项明细全空。） */
    $st = $pdo->prepare('SELECT id, patrol_date, kind, items_json, abnormal_cnt, conclusion, signed_username, signed_at, auto, created_at
        FROM sec_patrol WHERE patrol_date >= (CURDATE() - INTERVAL ? DAY) ORDER BY patrol_date DESC, kind DESC');
    $st->execute([$days]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['signed'] = $r['signed_at'] !== null;
        $r['abnormal_cnt'] = (int)$r['abnormal_cnt'];
    }
    unset($r);
    return $rows;
}

/* 台账完整性：今天有没有记录、签收了没有、最近 7 天有没有缺日。
 * 缺日不算"没巡检"，可能是系统刚上（如实报"缺 N 天"而不是判失败）。 */
function patrol_gaps(PDO $pdo, int $days = 7): array {
    $got = [];
    $st = $pdo->prepare('SELECT patrol_date FROM sec_patrol WHERE kind="daily" AND patrol_date >= (CURDATE() - INTERVAL ? DAY)');
    $st->execute([$days]);
    foreach ($st->fetchAll() as $r) $got[(string)$r['patrol_date']] = 1;
    $miss = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} day"));
        if (empty($got[$d])) $miss[] = $d;
    }
    return ['days' => $days, 'missing' => $miss, 'missing_cnt' => count($miss)];
}
