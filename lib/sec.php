<?php
/* 有医帮 - 等保（网络安全等级保护 2.0 二级）技术层面补齐
 * 定位：系统原先有业务审计（audit_logs，谁改了病历/收了钱），但"安全事件"这一层是空的——
 * 谁在什么时候登录失败、从哪个 IP 试的、试几次被锁、口令多久没换、会话闲置多久该退，
 * 一概查不到也管不住。等保测评第一眼看的就是这几项（身份鉴别 + 安全审计 + 入侵防范）。
 *
 * 本库只做"技术要求的落地与自评"，不做制度文件；自评清单里每项都写清证据指向，
 * 满足就是满足、部分就是部分，不把"部分满足"写成"满足"糊弄测评。
 *
 * 口径：
 *  - 口令只存 hash（password_hash），历史口令也只存 hash，校验用 password_verify 比对；
 *  - 失败锁定按"窗口内失败次数"算，不按累计次数（否则一次误输攒着，半年后还会被锁）；
 *  - 登录审计记录失败也记录账号不存在的情况（username 照记、uid=0），否则猜账号的攻击看不见；
 *  - 审计留存期默认 180 天（等保二级要求≥6 个月），清理只删登录日志，业务审计不删。 */

require_once __DIR__ . '/perm.php';
/* 审计行签名状态要摆到安全中心，所以这里直接引审计库（audit.php 不反向依赖本文件，无环） */
require_once __DIR__ . '/audit.php';
/* 病历正文加密覆盖面同理（crypt.php 不反向依赖本文件，无环） */
require_once __DIR__ . '/crypt.php';

/* 安全基线默认值。库里没有对应键时用这里的默认，保证"没配也能跑"。 */
function sec_defaults(): array {
    return [
        'pw_min_len' => 8,       // 口令最小长度
        'pw_classes' => 3,       // 至少几类字符（大写/小写/数字/符号）
        'pw_expire_days' => 90,  // 口令有效期（0=不过期）
        'pw_history_n' => 5,     // 不得重复使用的历史口令条数（0=不校验）
        'login_fail_max' => 5,   // 窗口内失败几次锁定
        'login_lock_min' => 15,  // 锁定时长（分钟）
        'login_ip_fail_max' => 30, // 同一来源 IP 跨账号累计失败几次限速（0=关闭）
        'idle_timeout_min' => 30,// 会话闲置超时（分钟，0=不超时）
        'audit_keep_days' => 180,// 登录审计留存天数
    ];
}

/* 读配置（默认值兜底 + 类型收敛）。 */
function sec_cfg(PDO $pdo): array {
    $cfg = sec_defaults();
    try {
        $rows = $pdo->query('SELECT k, v FROM sec_config')->fetchAll();
    } catch (Throwable $e) {
        return $cfg;
    }
    foreach ($rows as $r) {
        $k = (string)$r['k'];
        if (array_key_exists($k, $cfg)) $cfg[$k] = (int)$r['v'];
    }
    return $cfg;
}

/* 保存配置：只接受已知键，值做范围收敛（避免把 pw_min_len 配成 0 导致空口令可过）。 */
function sec_cfg_save(PDO $pdo, array $in): array {
    $lim = [
        'pw_min_len' => [6, 32], 'pw_classes' => [1, 4], 'pw_expire_days' => [0, 365],
        'pw_history_n' => [0, 20], 'login_fail_max' => [1, 20], 'login_lock_min' => [1, 1440],
        'login_ip_fail_max' => [0, 500],
        'idle_timeout_min' => [0, 720], 'audit_keep_days' => [30, 3650],
    ];
    $done = [];
    $st = $pdo->prepare('INSERT INTO sec_config (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    foreach ($lim as $k => [$lo, $hi]) {
        if (!array_key_exists($k, $in)) continue;
        $v = (int)$in[$k];
        if ($v < $lo || $v > $hi) return ['ok' => false, 'error' => "「{$k}」需在 {$lo}~{$hi} 之间"];
        $st->execute([$k, (string)$v]);
        $done[$k] = $v;
    }
    if (!$done) return ['ok' => false, 'error' => '没有可保存的配置项'];
    return ['ok' => true, 'saved' => $done];
}

/* 口令字符类数：大写/小写/数字/符号。 */
function sec_pw_classes(string $pw): int {
    $n = 0;
    if (preg_match('/[A-Z]/', $pw)) $n++;
    if (preg_match('/[a-z]/', $pw)) $n++;
    if (preg_match('/[0-9]/', $pw)) $n++;
    if (preg_match('/[^A-Za-z0-9]/', $pw)) $n++;
    return $n;
}

/* 弱口令黑名单：不是等保强制项，但门诊实际最常出现的就是这几个。 */
function sec_weak_list(): array {
    return ['12345678', '123456789', '1234567890', 'password', 'password1', 'admin123', 'admin1234',
            'qwerty123', 'abc12345', 'a1234567', 'youyibang', 'youyibang2026', '88888888', '11111111'];
}

/* 口令策略校验。返回 [ok, error]。uid>0 时校验历史口令（不得重复使用）。 */
function sec_pw_check(PDO $pdo, string $pw, string $username, int $uid = 0): array {
    $cfg = sec_cfg($pdo);
    if (mb_strlen($pw) < $cfg['pw_min_len']) return ['ok' => false, 'error' => "口令至少 {$cfg['pw_min_len']} 位"];
    if (sec_pw_classes($pw) < $cfg['pw_classes']) return ['ok' => false, 'error' => "口令需包含大写、小写、数字、符号中至少 {$cfg['pw_classes']} 类"];
    if (in_array(strtolower($pw), sec_weak_list(), true)) return ['ok' => false, 'error' => '口令过于常见（如 12345678 / password），请换一个'];
    if ($username !== '' && mb_strlen($username) >= 3 && mb_stripos($pw, $username) !== false) {
        return ['ok' => false, 'error' => '口令不能包含账号名'];
    }
    if ($uid > 0 && $cfg['pw_history_n'] > 0) {
        $st = $pdo->prepare('SELECT pw_hash FROM pw_history WHERE uid=? ORDER BY id DESC LIMIT ' . (int)$cfg['pw_history_n']);
        $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) {
            if (password_verify($pw, (string)$r['pw_hash'])) return ['ok' => false, 'error' => "不能重复使用最近 {$cfg['pw_history_n']} 次用过的口令"];
        }
        /* 当前口令本身也算"历史"：改密时新旧相同应被挡（自助改密页已有此校验，这里兜底） */
        $cur = $pdo->prepare('SELECT password FROM users WHERE id=? LIMIT 1');
        $cur->execute([$uid]);
        $h = (string)($cur->fetchColumn() ?: '');
        if ($h !== '' && password_verify($pw, $h)) return ['ok' => false, 'error' => '新口令不能与当前口令相同'];
    }
    return ['ok' => true, 'error' => ''];
}

/* 记一条历史口令（只存 hash）。保留最近 20 条，避免无限增长。 */
function sec_pw_remember(PDO $pdo, int $uid, string $hash): void {
    if ($uid <= 0 || $hash === '') return;
    $pdo->prepare('INSERT INTO pw_history (uid, pw_hash) VALUES (?, ?)')->execute([$uid, $hash]);
    $pdo->prepare('DELETE FROM pw_history WHERE uid=? AND id NOT IN (SELECT id FROM (SELECT id FROM pw_history WHERE uid=? ORDER BY id DESC LIMIT 20) t)')
        ->execute([$uid, $uid]);
}

/* 口令是否过期（按 users.password_changed_at；没有该列时按 last_login_at 兜底不判过期）。 */
function sec_pw_expired(PDO $pdo, int $uid): array {
    $cfg = sec_cfg($pdo);
    if ($cfg['pw_expire_days'] <= 0) return ['expired' => false, 'days' => 0];
    try {
        $st = $pdo->prepare('SELECT password_changed_at FROM users WHERE id=? LIMIT 1');
        $st->execute([$uid]);
        $at = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return ['expired' => false, 'days' => 0];
    }
    if ($at === '') return ['expired' => false, 'days' => 0];
    $days = (int)floor((time() - strtotime($at)) / 86400);
    return ['expired' => $days >= $cfg['pw_expire_days'], 'days' => $days];
}

/* 来源 IP 单点：登录审计、安全事件、IP 维度限速三处都要用同一口径。
 * 原先这三处各自拼一遍（REMOTE_ADDR / X-Forwarded-For），写法一漂移，
 * 限速和审计就对不上——审计里记的 IP 与限速判的 IP 不是同一个，等于没限。 */
function sec_client_ip(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (isset($_SERVER['HTTP_X_FORWARDED_FOR']) && $_SERVER['HTTP_X_FORWARDED_FOR'] !== '') {
        $ip = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return $ip;
}

/* 登录审计：记成功/失败。失败原因分因（密码错/账号不存在/已停用/被锁定），
 * 账号不存在也照记用户名——否则猜账号的扫描器在日志里什么都留不下。 */
function sec_login_record(PDO $pdo, string $username, bool $ok, string $reason, int $uid = 0, string $role = ''): void {
    try {
        $ip = sec_client_ip();
        $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
        $pdo->prepare('INSERT INTO login_logs (username, uid, role, ok, reason, ip, ua) VALUES (?,?,?,?,?,?,?)')
            ->execute([mb_substr($username, 0, 50), $uid, mb_substr($role, 0, 20), $ok ? 1 : 0, mb_substr($reason, 0, 60), $ip, $ua]);
    } catch (Throwable $e) {
        /* 审计写失败不能挡住登录本身 */
    }
}

/* 记一条安全事件到业务审计表（audit_logs）。会话闲置退出这类事件原先只写会话、
 * 审计里查不到——等保要求"审计记录覆盖重要安全事件"，超时退出属于会话结束事件，
 * 该有痕迹。动作名前缀 sec_ 便于在审计页筛出来。写失败不打断业务。 */
function sec_event(PDO $pdo, string $action, string $summary): void {
    try {
        $ip = sec_client_ip();
        $pdo->prepare('INSERT INTO audit_logs (uid, username, role, action, target_type, target_id, summary, ip)
            VALUES (?,?,?,?,?,?,?,?)')->execute([
            (int)($_SESSION['uid'] ?? 0), mb_substr((string)($_SESSION['uname'] ?? ''), 0, 50),
            mb_substr((string)($_SESSION['role'] ?? ''), 0, 20), mb_substr($action, 0, 40),
            'session', '', mb_substr($summary, 0, 255), $ip,
        ]);
    } catch (Throwable $e) {
        /* 审计写失败不能挡住退出流程 */
    }
}

/* 失败锁定判定：窗口（login_lock_min）内失败次数达到阈值即锁定。
 * 返回 [blocked, fails, left_sec]。left_sec=距解锁还有多少秒。 */
function sec_login_blocked(PDO $pdo, string $username): array {
    $cfg = sec_cfg($pdo);
    if ($cfg['login_fail_max'] <= 0) return ['blocked' => false, 'fails' => 0, 'left_sec' => 0];
    try {
        $st = $pdo->prepare('SELECT created_at FROM login_logs WHERE username=? AND ok=0 AND created_at >= (NOW() - INTERVAL ? MINUTE) ORDER BY id DESC LIMIT ' . (int)$cfg['login_fail_max']);
        $st->execute([mb_substr($username, 0, 50), $cfg['login_lock_min']]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return ['blocked' => false, 'fails' => 0, 'left_sec' => 0];
    }
    $fails = count($rows);
    if ($fails < $cfg['login_fail_max']) return ['blocked' => false, 'fails' => $fails, 'left_sec' => 0];
    /* 以窗口内最早那条（第 fail_max 条）为锁定起点，锁满 lock_min 分钟 */
    $first = strtotime((string)end($rows)['created_at']);
    $left = $cfg['login_lock_min'] * 60 - (time() - $first);
    if ($left <= 0) return ['blocked' => false, 'fails' => $fails, 'left_sec' => 0];
    return ['blocked' => true, 'fails' => $fails, 'left_sec' => $left];
}

/* 来源 IP 维度限速（等保「登录失败处理」的补口）。
 * 用户名维度锁定只管一个账号；同一来源换个账号名继续猜就不受任何约束——扫描器正是这么干的。
 * 口径：窗口内同一来源的失败次数（跨账号累计）达阈值即拒绝该来源的一切登录尝试，
 * 锁定起点取窗口内第 N 条失败的时间，锁满 login_lock_min 分钟；锁定期间的尝试不再计数
 * （否则每试一次就把窗口往后推，永远解不开）。0 = 关闭本维度。
 * 阈值刻意给得比用户名维度高（默认 30）：机构在 NAT 后面，全院共用同一个出口 IP，
 * 一个人手滑几次不该把所有人挡在外面。 */
function sec_login_ip_blocked(PDO $pdo): array {
    $cfg = sec_cfg($pdo);
    $max = (int)$cfg['login_ip_fail_max'];
    $ip = sec_client_ip();
    if ($max <= 0 || $ip === '') return ['blocked' => false, 'fails' => 0, 'left_sec' => 0, 'ip' => $ip];
    try {
        $st = $pdo->prepare('SELECT created_at FROM login_logs WHERE ip=? AND ok=0 AND created_at >= (NOW() - INTERVAL ? MINUTE) ORDER BY id DESC LIMIT ' . $max);
        $st->execute([$ip, (int)$cfg['login_lock_min']]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return ['blocked' => false, 'fails' => 0, 'left_sec' => 0, 'ip' => $ip];
    }
    $fails = count($rows);
    if ($fails < $max) return ['blocked' => false, 'fails' => $fails, 'left_sec' => 0, 'ip' => $ip];
    $first = strtotime((string)end($rows)['created_at']);
    $left = (int)$cfg['login_lock_min'] * 60 - (time() - $first);
    if ($left <= 0) return ['blocked' => false, 'fails' => $fails, 'left_sec' => 0, 'ip' => $ip];
    return ['blocked' => true, 'fails' => $fails, 'left_sec' => $left, 'ip' => $ip];
}

/* 会话闲置超时：每次请求刷新 last_touch；超过配置分钟数即判闲置。
 * 返回 [idle, mins]。由 config.php 的 session_revalidate() 调用（那边负责踢人）。 */
function sec_idle_check(PDO $pdo): array {
    $cfg = sec_cfg($pdo);
    if ($cfg['idle_timeout_min'] <= 0) return ['idle' => false, 'mins' => 0];
    $now = time();
    $last = (int)($_SESSION['last_touch'] ?? 0);
    $_SESSION['last_touch'] = $now;
    if ($last <= 0) return ['idle' => false, 'mins' => 0];
    $mins = (int)floor(($now - $last) / 60);
    return ['idle' => $mins >= $cfg['idle_timeout_min'], 'mins' => $mins];
}

/* 登录审计查询。$f: username/ok/ip/from/to/limit/offset。 */
function sec_login_list(PDO $pdo, array $f): array {
    $w = [];
    $a = [];
    if (($f['username'] ?? '') !== '') { $w[] = 'username LIKE ?'; $a[] = '%' . $f['username'] . '%'; }
    if (($f['ip'] ?? '') !== '') { $w[] = 'ip LIKE ?'; $a[] = '%' . $f['ip'] . '%'; }
    if (isset($f['ok']) && $f['ok'] !== '') { $w[] = 'ok=?'; $a[] = (int)$f['ok']; }
    if (($f['from'] ?? '') !== '') { $w[] = 'created_at >= ?'; $a[] = $f['from'] . ' 00:00:00'; }
    if (($f['to'] ?? '') !== '') { $w[] = 'created_at <= ?'; $a[] = $f['to'] . ' 23:59:59'; }
    $where = $w ? (' WHERE ' . implode(' AND ', $w)) : '';
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM login_logs' . $where);
    $cnt->execute($a);
    $total = (int)$cnt->fetchColumn();
    $lim = min(500, max(1, (int)($f['limit'] ?? 100)));
    $off = max(0, (int)($f['offset'] ?? 0));
    $st = $pdo->prepare('SELECT * FROM login_logs' . $where . ' ORDER BY id DESC LIMIT ' . $lim . ' OFFSET ' . $off);
    $st->execute($a);
    return ['total' => $total, 'rows' => $st->fetchAll()];
}

/* 安全概览：今日成功/失败、近 7 天失败趋势、锁定中账号、口令过期人数、审计存量与留存期。 */
function sec_stats(PDO $pdo): array {
    $cfg = sec_cfg($pdo);
    $q = function (string $sql, array $a = []) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($a);
        return $st->fetch();
    };
    $today = $q("SELECT SUM(ok=1) ok_cnt, SUM(ok=0) fail_cnt FROM login_logs WHERE DATE(created_at)=CURDATE()");
    $trend = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} day"));
        $r = $q('SELECT SUM(ok=1) o, SUM(ok=0) f FROM login_logs WHERE DATE(created_at)=?', [$d]);
        $trend[] = ['date' => $d, 'ok' => (int)($r['o'] ?? 0), 'fail' => (int)($r['f'] ?? 0)];
    }
    /* 锁定中：窗口内失败数达阈值的账号（按用户名聚合，取最近失败时间判断是否还在锁定期） */
    $locked = [];
    $rows = $pdo->query('SELECT username, COUNT(*) c, MAX(created_at) last_at FROM login_logs
        WHERE ok=0 AND created_at >= (NOW() - INTERVAL ' . (int)$cfg['login_lock_min'] . ' MINUTE) GROUP BY username')->fetchAll();
    foreach ($rows as $r) {
        if ((int)$r['c'] >= $cfg['login_fail_max']) {
            $left = $cfg['login_lock_min'] * 60 - (time() - strtotime((string)$r['last_at']));
            if ($left > 0) $locked[] = ['username' => $r['username'], 'fails' => (int)$r['c'], 'left_sec' => $left];
        }
    }
    $audit_cnt = (int)$q('SELECT COUNT(*) c FROM audit_logs')['c'];
    $login_cnt = (int)$q('SELECT COUNT(*) c FROM login_logs')['c'];
    $oldest = (string)($q('SELECT MIN(created_at) c FROM login_logs')['c'] ?? '');
    /* 口令过期人数：只算有 password_changed_at 的账号 */
    $expired = 0;
    try {
        $st = $pdo->prepare('SELECT COUNT(*) c FROM users WHERE active=1 AND password_changed_at IS NOT NULL AND password_changed_at < (NOW() - INTERVAL ? DAY)');
        $st->execute([$cfg['pw_expire_days']]);
        $expired = (int)$st->fetchColumn();
    } catch (Throwable $e) { $expired = 0; }
    return [
        'today_ok' => (int)($today['ok_cnt'] ?? 0), 'today_fail' => (int)($today['fail_cnt'] ?? 0),
        'trend' => $trend, 'locked' => $locked,
        'audit_cnt' => $audit_cnt, 'login_cnt' => $login_cnt, 'oldest_login' => $oldest,
        'pw_expired' => $expired, 'cfg' => $cfg,
        /* 当前来源的限速状态：被限速时页面上要看得见（否则被连坐的人只看到"密码错"，
         * 以为自己的账号出了问题，一直重试——越试越解不开）。 */
        'ip_lock' => sec_login_ip_blocked($pdo),
        /* 行签名覆盖情况：签名到底生效了没有、密钥有没有被换过——"装了签名"和"签名真在签"
         * 是两件事，不摆出来就没人知道。 */
        'audit_sig' => audit_sig_status($pdo),
        /* 库外锚点：审计链尾被挪出库（签名文件），改库的人多一层要对付的东西。
         * 状态分三种（一致/不一致/无法比对），别把"保护降级"和"被改了"混成一个红叉。 */
        'audit_anchor' => audit_anchor_file_check($pdo),
        /* 病历正文加密覆盖面：还剩多少明文行——不摆出来，"加密了"只是一句口号 */
        'crypt' => crypt_status($pdo),
    ];
}

/* 等保 2.0 二级技术要求自评清单。
 * 每项：分组/条款/结论（满足/部分满足/未满足）/证据/差距。结论按代码与线上实况给，
 * 不按"应该做了"给。 */
function sec_selfcheck(): array {
    /* 端口这一条的证据必须用实时盘点，不能写死——写死的端口清单迟早跟实际脱节，
     * 这正是本项发现的：实际还开着 8888/8443/2224，自评却只报 80/443/22。 */
    $exp = sec_exposure();
    $pat = sec_patch_status();
    /* 业务组件版本单独拼一段：这四个不在 dnf 体系内（宝塔源码编译），写进证据里是要让
     * 测评看到"补丁采集覆盖不到它们"，别把 dnf 的 145 个待更新当成"全部组件都在这套口径里"。 */
    $bizTxt = 'PHP ' . ((string)($pat['biz']['php'] ?? '') !== '' ? $pat['biz']['php'] : '?')
            . ' / nginx ' . ((string)($pat['biz']['nginx'] ?? '') !== '' ? $pat['biz']['nginx'] : '?')
            . ' / MySQL ' . ((string)($pat['biz']['mysql'] ?? '') !== '' ? $pat['biz']['mysql'] : '?')
            . ((string)($pat['biz']['panel'] ?? '') !== '' ? (' / 面板 ' . $pat['biz']['panel']) : '');
    $expList = [];
    foreach ($exp['ports'] as $p) {
        $expList[] = $p['port'] . '/' . $p['service'] . ($p['bind'] === '0.0.0.0' || $p['bind'] === '::' ? '(公网)' : '(本机)');
    }
    $expEv = '监听面来自 cron 采集（scripts/port_scan.sh 每 10 分钟跑 ss -lntp 写状态文件，含真实进程名；不在 PHP 里读 /proc——站点 open_basedir 白名单不含 /proc，而那份配置归宝塔面板管，面板保存设置时会重写）：'
        . '采集于 ' . ($exp['at'] !== '' ? $exp['at'] : '未采集') . '，共 ' . $exp['total'] . ' 个端口在听——'
        . implode('、', $expList)
        . '。判定口径写死在 sec_port_known()：必须公网的只有 80/443（站点）与 7000（frps 客户端接入），SSH 22 需保留，'
        . '数据库与内部服务应只绑本机，管理面（7500）按只绑本机判——绑了公网只给 warn 不给 bad，因为它是知情项不是错误项。';
    $expGap = ($exp['bad'] > 0 ? $exp['summary'] . '；' : '')
        . 'SSH 端口仍是 22（未改端口）、来源 IP 未限制（运营者家宽动态 IP，白名单会经常把自己挡在外面）；'
        . '已收敛的：frps 空转的 vhost 端口 8080/8443 已关（本机无 http/https 代理，实测两个端口各自 0 个代理）、'
        . 'frps 管理面 7500 由 0.0.0.0 改绑 127.0.0.1（口令是配置里的明文弱口令，不外露了）；'
        . '888 的 phpMyAdmin 与 8888 的宝塔面板仍是 panel 类——两者都不是错误项而是知情项：'
        . '888 的 nginx server 块里写着 allow 127.0.0.1 / allow ::1 / deny all，监听 0.0.0.0 只是形式，'
        . '公网直连实测 403（phpMyAdmin 只从面板里进）；'
        . '8888 已开面板 SSL（自签证书 /www/server/panel/ssl/certificate.pem，'
        . '实测 TLS 证书主体 CN=youyibang-panel、带浏览器 UA 访问 200，登录口令不再明文过网）；'
        . '面板另有安全入口 /tencentcloud 与登录限制（无 UA 的探测请求直接被 404 挡掉）；'
        . 'frps 的 auth.token 仍是配置里的明文弱口令（frp_tunnel_2024）——改它要三台客户端同步换，'
        . '属协调动作不在本机单方面可改的范围';
    return [
        ['g' => '身份鉴别', 'k' => '口令复杂度与定期更换', 'st' => '满足',
         'ev' => 'lib/sec.php sec_pw_check()：长度/字符类/弱口令/含账号名/历史重复五道校验；sec_config 可配长度、类数、有效期',
         'gap' => ''],
        ['g' => '身份鉴别', 'k' => '登录失败处理', 'st' => '满足',
         'ev' => 'login_logs 记录每次失败（含来源 IP）；用户名维度：sec_login_blocked() 窗口内失败达阈值即锁定该账号；来源维度：sec_login_ip_blocked() 同一 IP 跨账号累计失败达阈值即拒绝该来源的一切尝试（防"换账号猜"），阈值/时长可配，锁定期间的尝试不再计数（否则越试越解不开）',
         'gap' => '同源阈值需按机构出口 IP 情况调（NAT 后全院共用一个 IP，阈值给低了会连坐；默认 30 次/窗口）'],
        ['g' => '身份鉴别', 'k' => '鉴别信息传输保密', 'st' => '满足',
         'ev' => '强制 HTTP→HTTPS（实测 http:// 请求得 301 跳 https://，ACME 校验路径放行）+ 全站下发 HSTS（实测响应头 strict-transport-security: max-age=31536000; includeSubDomains，五个域名均已覆盖），证书 Let\'s Encrypt 单张覆盖 youyibang.com/www/a/m/api 五个域名（实测五个 SNI 均 Verify return code: 0），acme.sh 到期前自动续期并重载 nginx',
         'gap' => ''],
        ['g' => '访问控制', 'k' => '最小权限与权限分离', 'st' => '满足',
         'ev' => 'lib/perm.php 权限矩阵按角色分发；页面入口按 can() 过滤、接口按 require_perm 拒绝',
         'gap' => ''],
        ['g' => '访问控制', 'k' => '默认拒绝', 'st' => '满足',
         'ev' => '未授权接口返回 403（实测收费员写操作被拒）；无权限的导航入口不渲染',
         'gap' => ''],
        ['g' => '安全审计', 'k' => '覆盖重要安全事件', 'st' => '满足',
         'ev' => 'audit_logs 记业务变更 + login_logs 记登录成功/失败/锁定 + 会话闲置退出记 sec_idle_logout（含闲置分钟数）',
         'gap' => ''],
        ['g' => '安全审计', 'k' => '记录要素完整性', 'st' => '满足',
         'ev' => '登录审计含时间/用户名/角色/结果/原因/IP/UA；业务审计含操作人/前后值/差异/IP',
         'gap' => ''],
        ['g' => '安全审计', 'k' => '审计记录防篡改', 'st' => '部分满足',
         'ev' => '业务审计只增不改（全库只有一处写入实现 audit_log_insert；数据库层再加一道：audit_logs 内容列禁止 UPDATE，'
             . '触发器拒绝改 uid/username/role/action/target/visit_id/patient_id/summary/before/after/diff/ip/created_at，只放行链与签名维护列 prev_hash/row_hash/row_sig，'
             . '要改历史事实必须显式 SET @yyb_audit_allow=1——默认拒绝才是这道约束的意义）；'
             . '哈希链（行哈希 + 链尾锚）可查改内容/删中间行/截尾；行签名 HMAC-SHA256，密钥在库外文件（' . audit_key_path() . '，0640、站点根之外），改库的人重算哈希也签不出对得上的签名；'
             . '链尾另有**库外锚点**文件（' . audit_anchor_file_path() . '，站点根之外，HMAC 签名、与库内锚双向比对），'
             . '只改库则库外锚比实际链尾靠后报「尾部被截」，只改文件则签名不符——要瞒过去得同时改库内锚、库外锚与实际链尾三处且知道密钥；'
             . '签名覆盖、密钥指纹与库外锚点状态在安全中心 KPI 可见，换过密钥自检会报「换钥」而不是笼统报篡改',
         'gap' => '密钥与库外锚点都在同一台服务器上（root 两个都能读/改），防的是「改库的人」不防「拿到 root 的人」，那层只能靠异地副本回执的链锚行哈希比对与异地留档；'
             . '没有独立日志服务器做实时外发（等保三级建议，二级非必需），审计仍与业务库同机同盘；密钥丢了老行签不上（自检报未签名，不当篡改）'],
        ['g' => '安全审计', 'k' => '留存不少于 6 个月', 'st' => '满足',
         'ev' => 'audit_keep_days 默认 180；sec_purge() 按留存期清理登录日志，业务审计不删；清理已进 cron（每日 04:10，scripts/sec_purge.php，带 flock 防重入），清理动作本身写业务审计（cli/system 身份、走同一条哈希链）',
         'gap' => '业务审计不清理（哈希链不能删行，只能靠异地副本长期留档）；留存期到期的判断依赖 cron 真跑，跑挂了只能从日志/审计缺行看出来'],
        ['g' => '入侵防范', 'k' => '最小化服务与端口', 'st' => $exp['bad'] > 0 ? '部分满足' : '满足',
         'ev' => $expEv . ' SSH 已收敛到只认密钥：PasswordAuthentication no、PermitRootLogin prohibit-password、MaxAuthTries 3、LoginGraceTime 20（drop-in 10-youyibang.conf，实测密码登录被拒、密钥登录可用）',
         'gap' => $expGap],
        ['g' => '入侵防范', 'k' => '漏洞与补丁', 'st' => $pat['scanned'] && (int)($pat['cve_total'] ?? -1) === 0 ? '满足' : '部分满足',
         'ev' => 'PHP 8.2 / MySQL 5.7 现行版本；PDO 预处理防注入、输出统一转义；补丁状态由 cron 每日采集（采集时间 ' . ($pat['at'] !== '' ? $pat['at'] : '未采集') . '）：' . $pat['note']
             . '；**安全口径不取 dnf 的 --security**：本机仓库是 OpenCloudOS 9 镜像、repodata 里不带 updateinfo 公告元数据，`dnf check-update --security` 恒报「No security updates needed, but 216 updates available」——缺数据不等于没漏洞，照它判就是假干净。改用 RPM changelog 差集：可更新版本 changelog 里的 CVE 集合减去已装版本的，差值就是「装了但没打上的 CVE」（实测升级前差集出 62 个 CVE、分布在 41 个安全敏感组件：krb5 15、expat 8、openssh 4、openssl 3、systemd 3、python3 4、perl-CGI 7、glibc 2、util-linux 2、curl 1、sudo 1、libssh 1、sqlite 1…，每个号都能在 changelog 里逐条对上）。按此口径把 58 个安全敏感组件一次升到仓库最新（openssl 3.0.12-27→-28、glibc 2.38-49→-49.2、sudo 1.9.15p5-6→-7、expat 2.6.4-5→-11、krb5 1.21.2-8→-10、openssh 9.3p2-15→-16、systemd 255-20.ap.3→ap.10、python3 3.11.6-30→-31、util-linux 2.39.1-13→-15），升后未打 CVE 归零、全库待更新从 216 降到 ' . (int)($pat['total'] ?? 0) . ' 个（剩下的都是功能更新，含未打 CVE 的包 ' . ((int)($pat['cve_pkgs'] ?? -1) >= 0 ? (int)$pat['cve_pkgs'] : '?') . ' 个）；口径覆盖**全部**待更新包、不设安全敏感白名单——白名单是按包名前缀猜的，猜漏就是漏报，实测白名单外的 mysql-common/mysql-libs 各有 1 个、rsyslog 5 个、bind-libs 6 个未打 CVE，白名单会把它们全漏掉；**业务组件不在 dnf 体系内**：PHP/nginx/MySQL/面板是宝塔源码编译（' . $bizTxt . '，`rpm -q php nginx` 直接报未安装），dnf 计数永远不含它们，故单列 biz 字段采真实二进制版本，升级路径是面板/源码而不是 dnf——旧版脚本的「核心组件」清单写着 php/nginx/mysql 前缀，实际只匹配到 mysql-common/mysql-libs 两个客户端库，真正的服务端一个没覆盖',
         'gap' => '全库仍有 ' . (int)($pat['total'] ?? 0) . ' 个功能更新未装（不自动装：本机是 OpenCloudOS 9.6（滚动更新的发行版），dnf upgrade 可能连带动到 PHP/MySQL，装不装由人定）；安全口径只覆盖 changelog 里写明的 CVE，厂商没写进变更记录的漏洞看不到——没有联网 CVE 库比对、也没有漏洞扫描器（等保二级不强制，三级才要求）；业务组件补丁靠面板/源码，PHP 8.2 上游安全支持到 2026-12-31 为止、MySQL 5.7 上游 2023-10 已停更，这两项到期后只能升大版本（PHP 8.3/8.4、MySQL 8.0），属兼容性评估范围而非补丁范围；内核新版本已装但未重启，内核侧 CVE 修复要重启才生效（排维护窗口）'],
        ['g' => '数据完整性与保密性', 'k' => '传输加密', 'st' => '满足',
         'ev' => 'HTTPS 已启用并强制跳转（http 301 → https）+ HSTS max-age=31536000; includeSubDomains（实测响应头下发；m./api. 子域原先解析到服务器却落到宝塔默认页、无证书，已加进 vhost 与证书 SAN，实测 m. 进移动端工作台、api. 进开放接口、五个域名证书链均通过）',
         'gap' => 'HSTS 未带 preload（首次访问仍可能明文一次）；preload 提交后撤销要等数月，故先观察不急着加'],
        ['g' => '数据完整性与保密性', 'k' => '存储保密', 'st' => '部分满足',
         'ev' => '口令/患者凭证/开放 API 密钥只存 hash；手机号在患者端与微信端脱敏；病历正文（records/emr_records 的 content_md）与门诊病历自由文本六列（opd_records 的主诉/现病史/过敏史/体格检查/诊断/医嘱）AES-256-GCM 密文入库，密钥在库外文件（' . crypt_key_path() . '，0640、站点根之外）——拿到库或拿到备份的人都读不到正文，也看不出这个人得了什么病；加密后 SQL 不能再对这些列做运算，凡要用诊断判断的地方（病种统计、慢病人群）改成明文在 PHP 里算、结果落派生列（dx_chronic），口径不因加密而漂移；哈希链按明文算、校验时先解密再核，加密不影响链口径；**手机号主档（patients.phone / contact_phone）也已密文入库**：号码被 6 处 SQL 拿去做 LIKE 模糊检索，直接加密会让「输入 138 出所有 138 开头」失效，故另建盲索引——子串索引表 phone_idx（每个 3~11 位数字子串的 HMAC，密钥由数据密钥派生、域分离）支撑模糊检索，整号盲索引列 phone_h 支撑等值查重/微信登录/预约对档，取数层单点解密（35 处读点不漏一处），检索语义与加密前逐例对账一致（42/19/1/153 例全等）；**病历结构化列（望诊 inspection、检查 auxiliary_exam、治疗 treatments、四诊勾选 tcm_checklist、牙位图 dental_chart）也已密文入库**：这五列是「脸色、舌质、做了什么检查、哪颗牙坏了」，只锁正文不锁它们等于把诊断贴了一半在门上。加密的前提是先把四列原先的 json 类型换成 text——json 列会校验内容合法性，而密文 `enc:v1:…` 是裸串、不是合法 JSON，直接写会报 Invalid JSON text；也就是「加密不是改值，是换类型」，与手机号那次 varchar(20) 装不下密文是同一类坑。读侧解回的是**明文 JSON 串**而不是数组，三十几处 json_decode 消费点一行不用改（改形态就得逐处改，漏一处是「病历看着正常、望诊牙位全空」且不报错）；解不开时给一个**能解码**的占位对象而不是裸占位串，否则下游 `?: []` 会把「解不开」当成「没填」；**处方明细（prescriptions.items）也已密文入库**：\u201c开了什么药\u201d本身就泄露病情（抗抑郁药、抗病毒药、降糖药、避孕药），拿到库的人不用看病历、看一张处方就知道这个人大概怎么了。处方有二十余处读点（收费构造、发药单、煎药单、打印件、OFD 导出、患者端、模板套用、历史处方、修复脚本），逐个加解密的失败模式是\u201c漏一处就把密文流给用户\u201d，且处方漏了不报错、只表现为\u201c这张处方是空的\u201d或\u201c金额算成 0\u201d，故读侧同样放取数层单点（列名白名单含 items），覆盖按构造保证；解不开时给能解码的占位数组（不是裸串，否则下游 json_decode 失败会静默变空）；剂量与金额列保持明文——total 要参与 SUM 汇总，加密会让聚合失效，而金额本身不泄露病情；处方模板表 rx_templates.items 与卡项说明 member_packages.items 同名不同义、不加密，解密按密文前缀判断故不会误伤；**姓名与证件号（patients.name / id_card / 紧急联系人 contact_name）也已密文入库**：这是最后一块——病历、处方、号码都锁上之后，库里最明摆着的患者标识就是姓名和身份证号（姓名+诊断=这个人得了什么病，身份证号里还有出生日期、性别、户籍地）。难点不在加密，在**加密之后那批 SQL 全失效而且不报错**：`name LIKE 片段` 一条都命中不了、`GROUP BY id_card`（重复建档检测）因 AES-GCM 每次 IV 不同而把同一个人拆成 N 个、`id_card` 判空恒真（密文永远非空）、`ORDER BY name` 变成随机序、`WHERE name=值`（三要素比对）永不命中。所以同样是三样东西一起给：密文本体（列宽 varchar(50)/varchar(20) 换成 varchar(255)——同一类“加密不是改值而是换长度”的第六例，紧急联系人姓名是写迁移脚本时才发现的第七例）、整值盲索引列 name_h/id_h（撑等值查档、重复分组、判空、三要素比对）、子串盲索引表 name_idx/id_idx（姓名记 1~6 字全部子串、单字也记——中文检索常只输一个姓；证件号记 4~18 位数字子串，4 位以下走退化路径全表解密过滤，千份档案量级代价几毫秒）。检索语义与加密前逐例对账一致（全名/单字/中间片段/简拼/证件号前后缀二十余例全等）；重复建档扫描改按 name_h/id_h 分组后，同名多人 5 组、同号多人 2 组照旧看得见（同号多人正是并档的入口）；“按姓名排序”因拼音库只有简拼，改按 py_abbr 排；取数层白名单加了 name/id_card 以及 join 出来的别名 patient_name（二十余处 `p.name AS patient_name`——别名让列名不再是 name，漏了就是密文直接流到页面上，而且不报错）；**预约/叫号表（appointments.name / phone / id_card）也已密文入库**：这张表一直按「当日工作单、加密会拖垮当日排队的等值比对」留明文，实测它并没有当日清理——48 条预约最早一条在三周前，姓名与号码长期在库；病历、处方、姓名、号码都锁上之后，它成了唯一还敞着的一摞副本，拿到库的人翻一眼就知道「谁约过号、电话多少、身份证多少」。等值比对确实是它的命门（这张表没有患者主键，同人同日去重、查历史预约、患者端「我的预约」、预约转接诊对档全靠这三列），但**等值不需要子串索引**——预约侧没有模糊检索，故只配整值盲索引列 name_h/phone_h/id_h（撑等值比对），不建 name_idx/phone_idx 那样的子串表；加密前同样须换列宽（原 varchar(50)/varchar(20) 装不下密文，同一类「加密不是改值而是换长度」的第八例）；加密后这四处比对会**静默失效**（不报错、返回 0 行，表现为「这个人没预约过」、「同一个人当天能约 N 次」），故逐处改走盲索引，写入侧密文与索引同一条 INSERT 写入；索引是确定性哈希，同名两人 name_h 完全相同，去重必须 name_h 与 phone_h 两列一起比，只看一列会把同名不同人当成重复预约；读侧仍零改动（取数层白名单已含 name/phone/id_card），检索语义实测：同人同日再约被拒、同人换号可约、批量导入重复行跳过、患者端我的预约命中、错号 0 命中）；**营销名单（mkt_targets 的姓名 / 号码 / 按模板渲染后的正文）也已密文入库**：它是「发出去的副本」，959 行、三列，拿到库的人不用解任何密文就能读懂「这些人是谁、电话多少、发给他什么话」。三列必须一起锁——正文里的 {姓名} 占位符渲染出来就是真名，只锁姓名列不锁正文等于没锁（加密了列、没加密那句话）。该表的判重键是活动+患者（唯一键 uk_camp_pid），没有一处 SQL 拿这三列做等值或 LIKE 检索，检索全在患者主档那边做，故只加密本体、不建盲索引；跳过行（无号码无法发送）同样加密，因为「没号码」不改变「他是谁」。加密前须换长度/换类型（name/phone 到 varchar(255)、content 到 text，600 字正文的密文 base64 后约 840 字符，varchar(600) 装不下）。读侧零改动，只把 content 加进取数层白名单（messages.content 是 AI 对话明文、不带前缀，走同一白名单是空操作）；实测名单详情、CSV 导出（交服务商的出口）、站内信三处均解回明文，新建活动写入后库内三列全为密文）',
         'gap' => '加密范围是病历正文、门诊病历自由文本六列、病历结构化五列、处方明细、手机号、姓名与证件号、预约/叫号表登记信息（姓名/电话/证件号副本）、营销名单（姓名/号码/正文）、患者档案自由文本与代煎收件信息（十二列）、随访记录/随访原因/家属备注/会员流水备注（四列）——患者维度的敏感文本已无明文列。仍明文的只有三类：早期演示模块 cases 表的 patient_name/chief_complaint（3 行，与正式病历不是同一套，已不在主流程）、导入失败原因 import_rows.reason（系统文案，不含患者姓名）、审计摘要 audit_logs.summary（设计上要能被人读、被外部核对）。另外两处结构性遗留：预约表没有患者主键，靠姓名+电话匹配档案，同名同号不同人会被当成同一个人（历史数据模型如此，加密没有改变它）；密钥与库同机，防「拿到库的人」不防 root。盲索引只泄露「哪些患者共用同一段字符或同一段号码」，不泄露原文'],
        ['g' => '数据备份恢复', 'k' => '数据备份与恢复', 'st' => '满足',
         'ev' => 'scripts/backup_db.sh 每日全量 dump（--single-transaction、含存储过程与触发器）+ gzip + 完整性校验 + sha256 + 留存 14 天；恢复演练（--restore-drill，安全中心一键可跑）：优先建临时库原样导入（独立实例起库，2026-12-01 已补齐 CREATE/DROP 与 yyb_drill_ 库级权限并实测走通，建出备份声明的 77 张表、patients/visits/opd_records/charge_orders/users/emr_records/prescriptions/drug_dict 均恢复出数据后 DROP 清场），无建库权限时回落 drill_ 前缀改名导回同库；比对基准取"备份文件自己声明的结构"而非当前生产库；安全中心显示最近备份时间/大小/是否新鲜；异地副本由 scripts/backup_pull.sh 从运营者电脑主动拉取（服务器在公网、本机在家宽 NAT 后，推不进来只能拉），拉回后按哈希校验、留存 7 天，并把回执（时间/文件/哈希/主机）写回服务器；安全中心据此分三项显示"拉过没有、是不是当前这份、是不是过期"，实测回执与服务器最近备份哈希一致',
         'gap' => '异地副本依赖运营者电脑开机（机器没开就拉不了，超过 48 小时会报过期）；演练库与生产同实例，验的是"这份备份能重建出完整结构与数据"，不是"另一台机器能恢复"（磁盘故障/实例崩溃这类事故证明不了）'],
        ['g' => '个人信息保护', 'k' => '最小化收集与展示', 'st' => '满足',
         'ev' => '患者端只给诊断/处方/医嘱不显示金额；手机号脱敏；微信端凭证只授权读自己',
         'gap' => ''],
        ['g' => '安全管理制度', 'k' => '制度与记录', 'st' => '部分满足',
         'ev' => 'docs/security-policy.md 为可交付的安全管理制度（六章：总纲/人员/建设/运维/个人信息保护/检查考核，含账号口令锁定、审计与异地链锚、备份与恢复演练、事件分级处置、应急预案、介质与供应商），每条制度都写明系统内对应机制并附「制度—机制—举证位置」对照表，测评时可逐项举证；制度可打印件由 policy_print.php 排成 A4（封面/目录/章节编号/页脚页码/签发盖章栏），浏览器 Ctrl+P 即出 PDF，安全中心「制度打印件」可直接打印或下载打印快照；另有交接文档、接口文档、架构文档、验收记录；变更走 git 提交留痕；**巡检记录**落在系统里：制度 4.1 要求的每日/每周巡检由 cron 每日 06:00（周一 06:10 加周检）自动采集实况（备份是否生成、异地副本是否拉取、审计链自检、端口暴露面、补丁核心组件、失败登录集中度、磁盘余量，周检另加账号清单与权限复核），逐项落成台账；异常项不写处置结论签不上（制度要求「异常项写明处置结论」，允许空结论等于把这条架空），签收动作本身进业务审计链——台账里既有机器看到的实况也有人写下的处置结论，测评时能逐日举证',
         'gap' => '制度需机构盖章签发并留存签收/培训/检查记录（系统只能提供依据，组织动作在机构侧）；PDF 已可出（排版页 + 打印快照），但签名与盖章得机构自己动手；巡检台账能自动采集、能强制写处置结论，但「人到底看了没有」仍要靠签收——不签就是未签收状态，系统不替人签'],
    ];
}

/* 恢复演练（安全中心按钮用）：调 scripts/backup_db.sh --restore-drill。
 * 两条路：能建库时建临时库原样导入（独立实例起库），无建库权限时回落"改名 drill_ 前缀导回
 * 同库 → 比对 → 清场"。比对基准是备份文件自身声明的结构，不是当前生产库——备份是几小时前
 * 的快照，拿现在的生产库去比会把正常演练判成 FAIL。输出逐行回给页面，不做美化。
 *
 * 走独立库要两条权限，缺一不可：CREATE,DROP ON *.*（建库删库）+ 库级 ALL PRIVILEGES ON
 * `yyb\_drill\_%`.*（建库之后往里建表——只有全局 CREATE 时导入会在第 46 行报 ERROR 1044）。
 * 授法记在 docs/architecture.md 第二十三章第五节：root 口令拿不到，用 --init-file 起一次库授完即可。 */
function sec_restore_drill(): array {
    $script = dirname(__DIR__) . '/scripts/backup_db.sh';
    if (!is_file($script)) return ['ok' => false, 'error' => '备份脚本不存在', 'lines' => []];
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    $cmd = 'bash ' . escapeshellarg($script) . ' --restore-drill 2>&1';
    $out = '';
    if (function_exists('exec') && !in_array('exec', $disabled, true)) {
        $lines = [];
        @exec($cmd, $lines);
        $out = implode("\n", $lines);
    } elseif (function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)) {
        $out = (string)@shell_exec($cmd);
    } else {
        return ['ok' => false, 'error' => 'exec 与 shell_exec 都被禁用，无法在页面内跑演练', 'lines' => []];
    }
    $ok = strpos($out, '恢复演练通过') !== false;
    $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), fn($l) => $l !== ''));
    // 只截尾部会把「模式」和「表数一致」这两行（最该看的）切掉：18 行输出截 16 行正好丢头两行。
    // 留 24 行，足够覆盖当前两条路径的输出，页面不至于让人只看到参考行。
    return ['ok' => $ok, 'lines' => array_slice($lines, -24), 'error' => $ok ? '' : '演练未通过，见下方输出'];
}

/* 按留存期清理登录日志（业务审计不动）。返回删除条数。 */
function sec_purge(PDO $pdo): int {
    $cfg = sec_cfg($pdo);
    $st = $pdo->prepare('DELETE FROM login_logs WHERE created_at < (NOW() - INTERVAL ? DAY)');
    $st->execute([$cfg['audit_keep_days']]);
    return (int)$st->rowCount();
}

/* 自评统计：按结论汇总（满足/部分满足/未满足）。 */
function sec_check_summary(array $items): array {
    $s = ['满足' => 0, '部分满足' => 0, '未满足' => 0];
    foreach ($items as $it) { if (isset($s[$it['st']])) $s[$it['st']]++; }
    $total = count($items);
    /* 评分口径：满足 1 分、部分满足 0.5 分，按满分 100 折算（不四舍五入到整数骗高分） */
    $score = $total > 0 ? (int)round((($s['满足'] + $s['部分满足'] * 0.5) / $total) * 100) : 0;
    return ['count' => $s, 'total' => $total, 'score' => $score];
}

/* 备份状态：查最近备份（本项目的 scripts/backup_db.sh 落到 /www/backup/yyb，权限 755
 * 让 PHP 可读；宝塔的 /www/backup/database 是 700，PHP 读不到，只能作次要参考）。
 * 每份备份附带 sha256 与"是否校验过"，页面上要能看出"备份存在"和"备份可用"是两件事。 */
function sec_backup_status(): array {
    $dirs = ['/www/backup/yyb' => '本系统每日备份', '/www/backup/database' => '面板备份'];
    $out = [];
    foreach ($dirs as $d => $label) {
        $files = [];
        $exists = is_dir($d);
        $readable = $exists && is_readable($d);
        if ($readable) {
            foreach (scandir($d) ?: [] as $f) {
                if ($f === '.' || $f === '..') continue;
                $p = $d . '/' . $f;
                if (is_file($p) && preg_match('/\.sql\.gz$/', $f)) {
                    $files[] = ['name' => $f, 'size' => filesize($p), 'mtime' => filemtime($p)];
                } elseif (is_dir($p)) {
                    /* 宝塔的库备份是「日期目录/库名.zip」两层结构 */
                    foreach (scandir($p) ?: [] as $g) {
                        if ($g === '.' || $g === '..') continue;
                        $q = $p . '/' . $g;
                        if (is_file($q)) $files[] = ['name' => $f . '/' . $g, 'size' => filesize($q), 'mtime' => filemtime($q)];
                    }
                }
            }
        }
        usort($files, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
        $latest = $files[0] ?? null;
        $out[] = [
            'dir' => $d, 'label' => $label, 'exists' => $exists, 'readable' => $readable,
            'files' => array_slice($files, 0, 5), 'cnt' => count($files),
            'latest_ago_h' => $latest ? round((time() - $latest['mtime']) / 3600, 1) : null,
            'fresh' => $latest ? (time() - $latest['mtime']) < 36 * 3600 : false,
        ];
    }
    return $out;
}

/* 异地副本回执：本机（运营者电脑）每天拉一份备份走，拉完写回执到 /www/backup/yyb/offsite_receipt.json。
 * 为什么是"拉"：服务器在公网、本机在家宽 NAT 后面，服务器推不进来，只能本机去拉。
 *
 * 回执是**本机自述**，不是服务器自证——所以这里做两件事：
 *  ① 拿回执里的 sha256 与服务器最近备份的 sha256 比，对不上说明拉的是旧文件（或服务器已经出新备份）；
 *  ② 看时间戳，超过 48 小时没拉就报"过期"（机器没开机、脚本挂了都会表现为过期）。
 * 不做的事：不假装"异地副本存在"——回执不存在就是没拉过，如实报未配置/未拉取。 */
function sec_offsite_status(?PDO $pdo = null, int $warnRows = 500): array {
    $f = '/www/backup/yyb/offsite_receipt.json';
    $out = ['configured' => is_file($f), 'receipt' => null, 'age_h' => null,
        'stale' => false, 'same_as_latest' => null, 'anchor_ok' => null, 'msg' => ''];
    if (!$out['configured']) {
        $out['msg'] = '未拉取过（本机执行 scripts/backup_pull.sh 后这里会显示）';
        return $out;
    }
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j) || empty($j['ts'])) {
        $out['msg'] = '回执文件存在但读不出来（格式坏了）';
        return $out;
    }
    $out['receipt'] = $j;
    /* 副本是否加密：回执里 encrypted 是本机自述，但它至少能证明"本机那份不是明文"。
     * 没这个字段的老回执一律按"明文"报——不猜，宁可显示得难看一点。 */
    $out['encrypted'] = !empty($j['encrypted']);
    $out['cipher'] = (string)($j['cipher'] ?? '');
    $out['enc_sha256'] = (string)($j['enc_sha256'] ?? '');
    $ts = strtotime((string)$j['ts']);
    if ($ts) {
        $out['age_h'] = round((time() - $ts) / 3600, 1);
        $out['stale'] = (time() - $ts) > 48 * 3600;
    }
    /* 与服务器最近备份比对：同一份才算"拉到了当前数据"，否则只是拉到了旧的 */
    $latest = null; $sha = null;
    foreach (glob('/www/backup/yyb/youyibang_*.sql.gz') ?: [] as $p) {
        if ($latest === null || filemtime($p) > filemtime($latest)) $latest = $p;
    }
    if ($latest) {
        $sf = $latest . '.sha256';
        if (is_file($sf)) {
            $sha = trim((string)strtok((string)@file_get_contents($sf), " \t"));
        }
        $out['latest_file'] = basename($latest);
        $out['latest_sha'] = $sha;
        if ($sha !== null && !empty($j['sha256'])) $out['same_as_latest'] = ($sha === (string)$j['sha256']);
    }
    /* 链锚比对：异地留了「那一刻第 N 行的哈希」，拿它跟库里第 N 行比。
     * 对不上 = 这段历史被重算过（连锚一起改、整段重算都能抓到，因为异地那份不在库里）；
     * 找不到那一行 = 行被删了。两者都比"链自洽"更有说服力——链自洽只能证明"没人改过链"，
     * 证明不了"没人把链整段重算"。 */
    $aid = (int)($j['anchor_id'] ?? 0);
    $ah = trim((string)($j['anchor_hash'] ?? ''));
    if ($aid > 0 && $ah !== '' && $pdo) {
        $st = $pdo->prepare('SELECT row_hash FROM audit_logs WHERE id=?');
        $st->execute([$aid]);
        $cur = $st->fetchColumn();
        $out['anchor_id'] = $aid;
        if ($cur === false) {
            $out['anchor_ok'] = false;
            $out['anchor_msg'] = '异地记的第 ' . $aid . ' 行在库里找不到（行被删了）';
        } elseif ((string)$cur !== $ah) {
            $out['anchor_ok'] = false;
            $out['anchor_msg'] = '第 ' . $aid . ' 行的哈希与异地记的不一致（这段历史被重算过）';
        } else {
            $out['anchor_ok'] = true;
            $out['anchor_msg'] = '第 ' . $aid . ' 行哈希与异地留存一致';
        }
    } else {
        $out['anchor_msg'] = '回执里没有链锚（备份早于链尾锚上线，或锚表为空）';
    }
    /* 覆盖度：锚记的是「上一次拉取那一刻的链尾」，之后新写入的审计行没有异地参照。
     * 这个缺口由拉取频率决定，不报出来等于假装「整段历史都有异地参照」。所以把
     * 「覆盖到第几行、之后还有多少行没覆盖」直接显示——让人知道边界在哪，而不是以为全覆盖。 */
    if ($pdo) {
        try {
            $tail = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM audit_logs')->fetchColumn();
            $out['tail_id'] = $tail;
            if ($aid > 0) {
                $out['cover_id'] = $aid;
                $out['uncovered'] = max(0, $tail - $aid);
                /* 阈值做成参数（默认 500）：500 行按当前业务量约合 1~2 天，超了说明拉取断了。
                 * 做成参数是为了能验到告警分支——库里审计只有 148 行，自然跑不到 500，
                 * 用 sec_offsite_status($pdo, 0) 就能把「有缺口」那条路径跑出来，不用造数据。 */
                $out['cover_warn'] = ($out['uncovered'] > $warnRows);
                $out['cover_msg'] = '异地参照覆盖到第 ' . $aid . ' 行，之后 ' . $out['uncovered']
                    . ' 行尚无异地参照' . ($out['cover_warn'] ? '（超过 ' . $warnRows . ' 行，拉取可能断了）' : '');
            } else {
                $out['cover_msg'] = '无链锚，整段审计都没有异地参照';
            }
        } catch (Throwable $e) {
            $out['cover_msg'] = '覆盖度算不出来（审计表读不到）';
        }
    }
    if ($out['stale']) {
        $out['msg'] = '异地副本已过期（最近一次拉取 ' . $out['age_h'] . ' 小时前，超过 48 小时）';
    } elseif ($out['same_as_latest'] === false) {
        $out['msg'] = '异地副本是旧的（拉的是 ' . (string)$j['file'] . '，服务器已有更新的 ' . ($out['latest_file'] ?? '') . '）';
    } else {
        $out['msg'] = '异地副本在位（' . (string)$j['ts'] . '，' . (string)$j['file'] . '，' . (int)$j['size'] . 'B）';
    }
    return $out;
}

/* 立即备份（安全中心按钮用）：调 scripts/backup_db.sh，返回退出码与输出尾行。
 * 为什么用 exec 而不是 shell_exec：宝塔默认的 disable_functions 里禁了 shell_exec/popen/
 * proc_open/system/passthru，但没禁 exec——所以先试 exec，再回退 shell_exec；
 * 两个都不可用时明确报"无法调用"，不假装成功。 */
function sec_backup_now(): array {
    $script = dirname(__DIR__) . '/scripts/backup_db.sh';
    if (!is_file($script)) return ['ok' => false, 'error' => '备份脚本不存在'];
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    $cmd = 'bash ' . escapeshellarg($script) . ' 2>&1';
    $out = '';
    if (function_exists('exec') && !in_array('exec', $disabled, true)) {
        $lines = [];
        @exec($cmd, $lines);
        $out = implode("\n", $lines);
    } elseif (function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)) {
        $out = (string)@shell_exec($cmd);
    } else {
        return ['ok' => false, 'error' => 'exec 与 shell_exec 都被禁用，无法在页面内触发备份（cron 备份不受影响）'];
    }
    $tail = trim($out);
    $last = $tail === '' ? '' : (string)substr($tail, -200);
    /* 脚本成功时不打印内容（只写日志），所以用"最近备份文件是否刚更新"来判定 */
    $st = sec_backup_status();
    $latest = $st[0]['files'][0] ?? null;
    $fresh = $latest && (time() - $latest['mtime']) < 120;
    return ['ok' => $fresh, 'output' => $last, 'latest' => $latest, 'error' => $fresh ? '' : '备份未生成，请查看 /var/log/yyb_backup.log'];
}

/* ============ 端口暴露面 ============
 * 数据源是 cron 采集的 port_state.json（scripts/port_scan.sh 每 10 分钟写一次），不是 PHP 现读现算。
 * 为什么不在 PHP 里读 /proc/net/tcp：站点 open_basedir 白名单是
 * /www/wwwroot/youyibang.com/:/tmp/:/www/backup/，不含 /proc——而那份配置归宝塔面板管，
 * 面板保存站点设置时会重写它，手工把 /proc 加进去迟早被冲掉，不能当长期方案。
 * 为什么不在 PHP 里跑 ss：www 用户下 ss -p 看不到进程名（进程信息要 root），等于白跑。
 * cron 以 root 采集，能拿到"哪个进程占着这个端口"，页面就不用猜。 */
function sec_port_state(): array {
    $f = '/www/backup/yyb/port_state.json';
    if (!is_file($f)) return ['scanned' => false, 'at' => '', 'ports' => [], 'stale' => true];
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j)) return ['scanned' => false, 'at' => '', 'ports' => [], 'stale' => true];
    $at = (string)($j['at'] ?? '');
    /* 30 分钟没更新按过期处理：端口变了页面还报旧状态比不报更糟 */
    $stale = $at === '' || (time() - strtotime($at)) > 1800;
    return ['scanned' => true, 'at' => $at, 'ports' => (array)($j['ports'] ?? []), 'stale' => $stale];
}

function sec_port_known(): array {
    /* 期望暴露范围：public=必须公网可达 / local=只应本机 / panel=公网可达但需知情
     * 这份清单是按线上实际监听面逐项认出来的，不是照教科书抄的：888 是宝塔的 phpMyAdmin，
     * 7000 是 frps 客户端接入端口，7500 是 frps 管理面（弱口令，2026-12-02 起只绑本机），
     * 2222/2223/2224/8015/19170 是 frps 的 tcp 穿透（三个 SSH 隧道 + jetson 服务 + splash），
     * 18770~18792 是 SSH 会话进程（sshd: root）开的临时端口——会话断开就消失，不算常驻服务。
     *
     * 2026-12-02 收敛掉的两项（清单里不再列，因为已经不在听了）：
     * - 8080/8443：frps 的 vhostHTTPPort/vhostHTTPSPort。frps 只在有 http/https 类型代理时
     *   才用这两个端口，而本机全部 5 个代理都是 tcp（实测 /api/proxy/http 与 /https 各 0 个），
     *   两个端口纯空转、对公网白开着。已在 frps.toml 里注释掉。
     * - 7500 从 panel 改 local：管理面口令是明文配置里的弱口令（frp_admin_2024），
     *   外露等于把 frps 的代理清单与流量统计白送人。改绑 127.0.0.1 后要看 dashboard
     *   走 ssh 隧道（ssh -L 7500:127.0.0.1:7500），安全中心页面本来也能看端口实况。
     *
     * 888 与 8888 为什么留在 panel 而不是 local：两个端口都绑 0.0.0.0，按"只绑本机"的
     * 口径会判 bad，但它们其实各自有限制层——888 的 server 块里有 allow 127.0.0.1/::1 +
     * deny all（公网实测 403），8888 已开面板 SSL + 安全入口 + 无 UA 探测直接 404。
     * 所以判 panel（知情项，warn 不 bad）比判 local（误报 bad）更诚实：监听面是公网的，
     * 限制在应用层而不是 bind 层，口径不能只看 bind。 */
    return [
        80    => ['nginx HTTP', 'public'],
        443   => ['nginx HTTPS', 'public'],
        22    => ['SSH', 'public'],
        888   => ['宝塔 phpMyAdmin', 'panel'],
        8888  => ['宝塔面板（HTTPS）', 'panel'],
        7000  => ['frps 客户端接入', 'public'],
        7500  => ['frps 管理面', 'local'],
        8015  => ['frps 穿透', 'panel'],
        2222  => ['frps 穿透', 'panel'],
        2223  => ['frps 穿透', 'panel'],
        2224  => ['frps 穿透', 'panel'],
        19170 => ['frps 穿透', 'panel'],
        18770 => ['SSH 会话端口', 'public'],
        18771 => ['SSH 会话端口', 'public'],
        18781 => ['SSH 会话端口', 'public'],
        18783 => ['SSH 会话端口', 'public'],
        18792 => ['SSH 会话端口', 'public'],
        3306  => ['MySQL', 'local'],
        21    => ['FTP', 'local'],
        25    => ['本地邮件', 'local'],
        3210  => ['node 内部服务', 'local'],
        18765 => ['python 内部服务', 'local'],
        2375  => ['docker API', 'local'],
        6379  => ['Redis', 'local'],
        11211 => ['memcached', 'local'],
    ];
}

/* 返回每个监听端口的暴露判定与汇总。判定口径写死在代码里，不让人凭记忆猜。 */
function sec_exposure(): array {
    $known = sec_port_known();
    $st = sec_port_state();
    $ports = [];
    $bad = 0; $warn = 0; $okCnt = 0;
    foreach ($st['ports'] as $r) {
        $port = (int)($r['port'] ?? 0);
        if ($port <= 0) continue;
        $bind = (string)($r['bind'] ?? '?');
        $proc = (string)($r['proc'] ?? '-');
        $all = ($bind === '0.0.0.0' || $bind === '::' || $bind === '*');
        /* 服务名优先用采集到的进程名（真实占用者），认不出来再用清单里的说明 */
        $svc = ($proc !== '' && $proc !== '-') ? $proc : ($known[$port][0] ?? '未知服务');
        $expect = $known[$port][1] ?? 'unknown';
        $verdict = 'ok'; $note = '';
        if ($expect === 'public') {
            if ($all) { $note = '公网可达（应有）'; }
            else { $verdict = 'warn'; $note = '只绑本机，外部访问不到'; }
        } elseif ($expect === 'local') {
            if ($all) { $verdict = 'bad'; $note = '应只绑本机，却对公网开放'; }
            else { $note = '只绑本机（正确）'; }
        } elseif ($expect === 'panel') {
            if ($all) { $verdict = 'warn'; $note = '公网可达（管理面，需知情）'; }
            else { $note = '只绑本机'; }
        } else {
            if ($all) { $verdict = 'warn'; $note = '未知服务对公网开放，需确认'; }
            else { $note = '未知服务（内网）'; }
        }
        if ($verdict === 'bad') $bad++; elseif ($verdict === 'warn') $warn++; else $okCnt++;
        $ports[] = ['port' => $port, 'bind' => $bind, 'proc' => $proc, 'service' => $svc,
                    'expect' => $expect, 'verdict' => $verdict, 'note' => $note];
    }
    $public = 0;
    foreach ($ports as $p) if ($p['bind'] === '0.0.0.0' || $p['bind'] === '::') $public++;
    return ['ports' => $ports, 'bad' => $bad, 'warn' => $warn, 'ok' => $okCnt,
            'public' => $public, 'total' => count($ports),
            'scanned' => $st['scanned'], 'at' => $st['at'], 'stale' => $st['stale'],
            'summary' => !$st['scanned'] ? '端口状态未采集（cron scripts/port_scan.sh）'
                : ($st['stale'] ? '端口状态已过期（超过 30 分钟未采集）'
                : ($bad > 0 ? $bad . ' 个端口暴露不当（应只本机却对公网开放）'
                : ($warn > 0 ? '无暴露不当，' . $warn . ' 个需知情' : '监听面收敛正常')))];
}


/* ============ 补丁状态 ============
 * web 模式下跑不了 dnf（exec 虽可用，但一条 check-update 要好几秒且要元数据），
 * 所以由 cron 每日采集写入状态文件，页面只读文件。读不到就报"未采集"，不假装 0 个待更新。
 *
 * 这项能不能说"满足"取决于三个字段，口径都在采集脚本里写明了，这里只说读侧怎么用：
 * - updateinfo：仓库有没有安全公告元数据。0 = 没有（本机仓库是 OpenCloudOS 9 镜像，
 *   repodata 里不带 updateinfo），此时 `dnf check-update --security` 恒报"无安全更新"——
 *   那是缺数据、不是真干净，**不能拿它的结论当判定**，必须按下面的 cve_total 判。
 * - cve_total：装了但没打上的 CVE 数（可更新版 changelog 的 CVE 集合减已装版的差集），
 *   cve_pkgs 是这些 CVE 分布在多少个包上。这才是"安全补丁到底打没打"的直接答案——
 *   待更新总数（total）不等于有漏洞（功能更新没有 CVE 修复），两者不能互相替代、也不能只看后者。
 * - biz：PHP/nginx/MySQL/面板的真实版本。这四个不在 dnf 体系内（宝塔源码编译，
 *   rpm 里查不到），dnf 计数永远不含它们，故单列；它们的补丁路径是面板/源码升级。
 */
function sec_patch_status(): array {
    $f = '/www/backup/yyb/patch_state.json';
    if (!is_file($f)) {
        return ['scanned' => false, 'at' => '', 'total' => 0, 'ok' => false,
                'note' => '未采集（cron scripts/patch_scan.sh 每日跑一次）'];
    }
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j)) {
        return ['scanned' => false, 'at' => '', 'total' => 0, 'ok' => false, 'note' => '状态文件损坏'];
    }
    $total = (int)($j['total'] ?? 0);
    $at = (string)($j['at'] ?? '');
    /* 核心组件数：老状态文件没有这个字段（采集脚本升级前写的），给 -1 表示"没统计"，
     * 不能默认 0——0 会被读成"核心组件没有待更新"，那是另一句话。同理给 CVE 字段 -1。 */
    $coreTotal = array_key_exists('core_total', $j) ? (int)$j['core_total'] : -1;
    $core = array_slice((array)($j['core'] ?? []), 0, 12);
    $ui = array_key_exists('updateinfo', $j) ? (int)$j['updateinfo'] : -1;
    $cveTotal = array_key_exists('cve_total', $j) ? (int)$j['cve_total'] : -1;
    $cvePkgs = array_key_exists('cve_pkgs', $j) ? (int)$j['cve_pkgs'] : 0;
    $stale = $at !== '' && (time() - strtotime($at)) > 86400 * 2;
    if ($stale) {
        $note = '采集结果已过期（超过 2 天未更新）';
    } elseif ($cveTotal < 0) {
        $note = '采集脚本未升级（只有待更新计数，没有 CVE 口径）';
    } elseif ($cveTotal > 0) {
        $note = '有 ' . $cveTotal . ' 个 CVE 未打（分布在 ' . $cvePkgs . ' 个待更新包上；全库待更新 ' . $total . ' 个包）';
    } else {
        $note = '安全补丁已打齐（未发现未打 CVE；全库待更新 ' . $total . ' 个功能更新）';
    }
    return ['scanned' => true, 'at' => $at, 'total' => $total,
            'ok' => $cveTotal === 0 && !$stale,
            'stale' => $stale,
            'samples' => array_slice((array)($j['samples'] ?? []), 0, 8),
            'os' => (string)($j['os'] ?? ''),
            'core_total' => $coreTotal, 'core' => $core,
            'updateinfo' => $ui,
            'cve_pkgs' => $cvePkgs, 'cve_total' => $cveTotal,
            'cve_samples' => array_slice((array)($j['cve_samples'] ?? []), 0, 10),
            'sec_pkgs' => array_slice((array)($j['sec_pkgs'] ?? []), 0, 12),
            'biz' => (array)($j['biz'] ?? []),
            'note' => $note];
}

/* 自评证据与实际覆盖面的一致性检查。
 *
 * 为什么要有这一道：自评清单是"手写的文字"，覆盖面是"库里的实况"，两者会脱节——
 * 第 60、62 章把十二列自由文本与四列随访/家属/会员备注都加密之后，"存储保密"这一条
 * 的证据里还写着"代煎收件信息仍明文、住址/职业/备注等其它自由文本仍明文"。这种脱节
 * 不报错、也不影响任何功能，只在测评时变成"证据与实况不符"，比漏报更难看。
 *
 * 口径：把"已经全密文"的批次逐一列出中文标签，要求自评证据（ev + gap）里出现该标签。
 * 新加密一批而文案没跟上，检查就报缺项——文案改一次，检查跟着绿，不需要人记。
 */
function sec_evidence_check(?string $textOverride = null): array {
    require_once __DIR__ . '/crypt.php';
    $pdo = db();
    $cs = crypt_status($pdo);
    /* 批次 => [中文标签, 覆盖面桶]：桶为 0 才算"全密文"，此时文案必须提到它 */
    $batches = [
        ['病历正文', (int)$cs['encrypted'], (int)$cs['plain']],
        ['门诊病历自由文本', (int)$cs['clin_encrypted'], (int)$cs['clin_plain']],
        ['病历结构化', (int)$cs['clin_json_encrypted'], (int)$cs['clin_json_plain']],
        ['处方明细', (int)$cs['rx_encrypted'], (int)$cs['rx_plain']],
        ['手机号', (int)$cs['phone_encrypted'], (int)$cs['phone_plain']],
        ['姓名', (int)$cs['name_encrypted'], (int)$cs['name_plain']],
        ['证件号', (int)$cs['id_encrypted'], (int)$cs['id_plain']],
        ['预约', (int)$cs['appt_encrypted'], (int)$cs['appt_plain']],
        ['营销名单', (int)$cs['mkt_encrypted'], (int)$cs['mkt_plain']],
        ['患者档案自由文本', (int)$cs['free_encrypted'], (int)$cs['free_plain']],
    ];
    /* 文案取自自评清单里"存储保密"那一条（证据 + 差距一起看：证据说做了什么、差距说还差什么） */
    $text = '';
    foreach (sec_selfcheck() as $r) {
        if (($r['k'] ?? '') === '存储保密') { $text = (string)($r['ev'] ?? '') . (string)($r['gap'] ?? ''); break; }
    }
    /* 允许外部传一份文案进来：反证用——把标签从文案里删掉，检查必须立刻报缺项，
     * 否则"绿"只说明文案碰巧对，不说明检查真的在看 */
    if ($textOverride !== null) $text = $textOverride;
    /* 自由文本那批按表拆开看：一张表全密文就该在文案里点名，否则"哪张表锁了、哪张没锁"
     * 从文案上读不出来，测评时问一句就答不上 */
    foreach (crypt_text_cols() as $t => $cols) {
        $e = 0; $pl = 0;
        try {
            foreach ($cols as $c) {
                $e += (int)$pdo->query("SELECT COUNT(*) FROM {$t} WHERE {$c} LIKE 'enc:v1:%'")->fetchColumn();
                $pl += (int)$pdo->query("SELECT COUNT(*) FROM {$t} WHERE {$c} IS NOT NULL AND {$c}<>'' AND {$c} NOT LIKE 'enc:v1:%'")->fetchColumn();
            }
        } catch (Throwable $ex) { continue; }
        $lab = ['patients' => '患者档案自由文本', 'decoction_orders' => '代煎收件',
                'followup_logs' => '随访记录', 'followup_tasks' => '随访原因',
                'patient_family' => '家属备注', 'member_logs' => '会员流水备注'][$t] ?? $t;
        $batches[] = [$lab, $e, $pl];
    }
    $missing = [];
    foreach ($batches as [$label, $enc, $plain]) {
        if ($plain > 0 || $enc === 0) continue;       /* 还有明文的不算"已全覆盖"，不要求提 */
        if (mb_strpos($text, $label) === false) $missing[] = $label;
    }
    /* 同一标签可能既在桶里又在表里（患者档案自由文本两处都有），去重后再报，
     * 否则"缺项"里同一个名字出现两遍，看着像两条毛病 */
    $missing = array_values(array_unique($missing));
    return ['ok' => !$missing, 'missing' => $missing,
            'checked' => count($batches), 'covered' => count($batches) - count($missing)];
}
