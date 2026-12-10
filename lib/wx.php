<?php
/* 有医帮 - 微诊所微信端（患者自助门户）
 * 定位：ABC 的「微诊所」是让患者在微信里自助——查自己的就诊记录、处方、消息、预约。
 * 本项目原先只有网页版 patient_query.php：患者每次都要手动输姓名+电话+身份证三要素，
 * 输错一个就查不到，实际用起来没人愿意反复填。微信端的核心不是"再做一个网页"，
 * 而是"不用反复填三要素"——诊所在患者档案里生成一条带签名的链接，患者点一次/存一次，
 * 之后直接进自己的记录。
 *
 * 安全取舍：
 *  - 库里只存 token 的 sha256，明文只在生成时返回一次（和 api_keys 同一套思路）；
 *  - token 是 24 字节随机（48 hex），不含患者 id，猜不出来；
 *  - 有效期可配（默认 180 天，上限 365），过期即失效；撤销即时生效；
 *  - 每次使用记 last_used_at/use_cnt，诊所能看到"这条链接最近用过没有"；
 *  - token 只授权"读自己的记录"，不授权改任何东西。 */

/* 「我的预约」要按姓名+电话等值匹配预约表，而预约表这两列是密文，匹配必须走盲索引。
 * 显式声明依赖：api.php 里 name.php/phone.php 排在 wx.php 之后，靠函数提升能跑，
 * 但单独引用 wx.php（CLI 自测、别的入口）就会撞 undefined function。 */
require_once __DIR__ . '/name.php';
require_once __DIR__ . '/phone.php';
require_once __DIR__ . '/patient_view.php'; /* 微诊所列表/详情复用患者端同一套视图函数（脱敏姓名、就诊摘要、消息摘要）。
                                           * 另写一份就会出现「后台看到三个字、患者端看到两个字」。 */

function wx_token_days_max(): int { return 365; }

/* 生成一条患者端链接凭证。返回明文（只此一次）+ 有效期。 */
function wx_token_new(PDO $pdo, int $pid, string $label, int $uid, string $uname, int $days = 180): array {
    if ($pid <= 0) throw new InvalidArgumentException('患者不存在');
    $st = $pdo->prepare('SELECT id, name FROM patients WHERE id=? AND is_deleted=0');
    $st->execute([$pid]);
    if (!$st->fetch()) throw new InvalidArgumentException('患者不存在或已删除');
    $days = max(1, min(wx_token_days_max(), $days));
    $plain = bin2hex(random_bytes(24));
    $hash = hash('sha256', $plain);
    $exp = date('Y-m-d H:i:s', strtotime('+' . $days . ' day'));
    $pdo->prepare('INSERT INTO wx_tokens (token_hash, patient_id, label, expires_at, uid, uname) VALUES (?,?,?,?,?,?)')
        ->execute([$hash, $pid, mb_substr($label, 0, 60), $exp, $uid, mb_substr($uname, 0, 50)]);
    return ['id' => (int)$pdo->lastInsertId(), 'token' => $plain, 'expires_at' => $exp, 'days' => $days];
}

/* 校验明文 token。失效原因分开报（过期/撤销/不存在），患者端能给出不同提示。 */
function wx_token_check(PDO $pdo, string $plain): array {
    $plain = trim($plain);
    if ($plain === '') throw new InvalidArgumentException('缺少访问凭证，请重新打开诊所发来的链接');
    $hash = hash('sha256', $plain);
    $st = $pdo->prepare('SELECT * FROM wx_tokens WHERE token_hash=?');
    $st->execute([$hash]);
    $row = $st->fetch();
    if (!$row) throw new InvalidArgumentException('访问凭证无效，请重新打开诊所发来的链接');
    if ((int)$row['revoked'] === 1) throw new InvalidArgumentException('该链接已被诊所停用，请索取新的链接');
    if (strtotime((string)$row['expires_at']) < time()) throw new InvalidArgumentException('该链接已过期，请向诊所索取新的链接');
    $pdo->prepare('UPDATE wx_tokens SET last_used_at=NOW(), use_cnt=use_cnt+1 WHERE id=?')->execute([(int)$row['id']]);
    return $row;
}

function wx_token_list(PDO $pdo, int $pid): array {
    $st = $pdo->prepare('SELECT id, label, expires_at, revoked, last_used_at, use_cnt, uname, created_at FROM wx_tokens WHERE patient_id=? ORDER BY id DESC');
    $st->execute([$pid]);
    return $st->fetchAll();
}

function wx_token_revoke(PDO $pdo, int $id, int $pid = 0): array {
    $sql = 'UPDATE wx_tokens SET revoked=1 WHERE id=?' . ($pid > 0 ? ' AND patient_id=?' : '');
    $args = $pid > 0 ? [$id, $pid] : [$id];
    /* rowCount 是 PDOStatement 的方法（不是 PDO 的方法）——写成 $pdo->rowCount() 会致命错误 */
    $st = $pdo->prepare($sql);
    $st->execute($args);
    if ($st->rowCount() === 0) throw new InvalidArgumentException('该链接不存在或已停用');
    return ['revoked' => 1];
}

/* 患者摘要：只给患者自己看得懂、且不敏感的字段。手机号中间四位打码。 */
function wx_patient_brief(PDO $pdo, int $pid): array {
    $st = $pdo->prepare('SELECT id, name, gender, birthdate, birthdate_est, phone, member_level, created_at FROM patients WHERE id=? AND is_deleted=0');
    $st->execute([$pid]);
    $p = $st->fetch();
    if (!$p) throw new InvalidArgumentException('患者不存在或已删除');
    $age = null;
    if (!empty($p['birthdate'])) {
        $bd = strtotime((string)$p['birthdate']);
        if ($bd) $age = (int)floor((time() - $bd) / 86400 / 365.25);
    }
    $phone = (string)$p['phone'];
    $phoneMask = mb_strlen($phone) >= 7 ? mb_substr($phone, 0, 3) . '****' . mb_substr($phone, -4) : $phone;
    $st = $pdo->prepare("SELECT COUNT(*) c, MAX(registered_at) last FROM visits WHERE patient_id=?");
    $st->execute([$pid]);
    $v = $st->fetch() ?: ['c' => 0, 'last' => null];
    return ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'gender' => (string)$p['gender'],
        'age' => $age, 'age_estimated' => (int)$p['birthdate_est'] === 1 && $age !== null,
        'phone_masked' => $phoneMask, 'member_level' => (string)$p['member_level'],
        'visit_cnt' => (int)$v['c'], 'last_visit' => $v['last'] ? substr((string)$v['last'], 0, 16) : ''];
}

/* 患者自己的预约（口径与 appt_mine 一致：姓名+电话匹配、不取已取消、近 7 天起）。
 * 匹配走盲索引：患者表读出来的是明文（取数层已解密），预约表存的是密文，
 * 拿明文去比密文永远不命中，患者端"我的预约"就会一直空着。 */
function wx_appts(PDO $pdo, int $pid): array {
    $st = $pdo->prepare('SELECT name, phone FROM patients WHERE id=?');
    $st->execute([$pid]);
    $p = $st->fetch();
    if (!$p) return [];
    $nf = name_fields((string)$p['name']); $pf = phone_fields((string)$p['phone']);
    $st = $pdo->prepare("SELECT id, visit_date, time_period, time_slot, queue_no, status, dept, doctor, called_at, finished_at
        FROM appointments WHERE name_h=? AND phone_h=? AND status != 'cancelled' AND visit_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
        ORDER BY visit_date DESC, id DESC LIMIT 20");
    $st->execute([$nf['name_h'], $pf['phone_h']]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['name_masked'] = queue_mask_name((string)$p['name']);
    unset($r);
    return $rows;
}

/* 微信端"我的"：凭证校验通过后一次给齐（患者端一屏就能看完，不用点来点去）。 */
function wx_my(PDO $pdo, string $plain, int $days = 365): array {
    $tk = wx_token_check($pdo, $plain);
    $pid = (int)$tk['patient_id'];
    $patient = wx_patient_brief($pdo, $pid);
    return [
        'patient' => $patient,
        'visits' => patient_visits_brief($pdo, [$pid], $days, 120, 60),
        'messages' => patient_inbox_brief($pdo, [$pid], 20, true),
        'appointments' => wx_appts($pdo, $pid),
        'token' => ['expires_at' => substr((string)$tk['expires_at'], 0, 10), 'label' => (string)$tk['label']],
    ];
}

function wx_stats(PDO $pdo): array {
    $q = function ($sql) use ($pdo) { return (int)($pdo->query($sql)->fetchColumn() ?: 0); };
    return [
        'token_cnt' => $q('SELECT COUNT(*) FROM wx_tokens'),
        'active_cnt' => $q('SELECT COUNT(*) FROM wx_tokens WHERE revoked=0 AND expires_at>NOW()'),
        'revoked_cnt' => $q('SELECT COUNT(*) FROM wx_tokens WHERE revoked=1'),
        'used_7d' => $q('SELECT COUNT(*) FROM wx_tokens WHERE last_used_at>=DATE_SUB(NOW(), INTERVAL 7 DAY)'),
        'patient_cnt' => $q('SELECT COUNT(DISTINCT patient_id) FROM wx_tokens WHERE revoked=0 AND expires_at>NOW()'),
    ];
}
