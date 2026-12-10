<?php
/* 有医帮 - 业务事件回调（webhook）与开放 API 密钥
 * 定位：ABC 的「业务事件回调/开放 API」是给第三方系统（HIS/ERP/短信/CRM）用的：
 *   ① 本系统发生业务时把事件推给订阅方（webhook）；② 外部系统用密钥只读拉数据（openapi.php）。
 * 口径取舍：
 *  - 事件只推「业务结果」，不推中间态（例如只推 charge.paid，不推 charge.created）：
 *    订阅方关心的是"钱收到了、药发了、诊完了"，中间态会把对方系统刷爆；
 *  - 投递必须留痕（webhook_deliveries）：推失败没人知道等于没推，事后也没法补；
 *  - 密钥只存哈希：明文只在创建那一次返回，丢了只能重建（库被拖走也拿不到可用密钥）；
 *  - 回调是旁路：任何投递异常都不能影响业务主流程，调用方一律 try/catch 包住。
 * 本库不依赖 api.php 的 fail()：错误抛 InvalidArgumentException。 */

function webhook_events(): array {
    return [
        'patient.created' => '新建患者（建档）',
        'visit.finished' => '就诊完成',
        'charge.paid' => '收费成功',
        'charge.refunded' => '整单退费',
        'dispense.done' => '发药完成',
        'stock.changed' => '库存变动',
        'emr.committed' => '病历归档',
        'report.daily' => '经营日报（定时推送）',
        'mkt.batch' => '营销触达批次（整批推给短信/微信网关）',
        'appt.changed' => '预约/候诊状态变更（新建、叫号、过号、取消、就诊中）',
        'member.changed' => '会员余额/积分变动（开卡、充值、消费、兑换、调整、套餐）',
    ];
}

/* ---------- 订阅方 ---------- */
function wh_sub_list(PDO $pdo): array {
    $st = $pdo->query('SELECT s.*, (SELECT COUNT(*) FROM webhook_deliveries d WHERE d.sub_id=s.id) sent_cnt,
        (SELECT COUNT(*) FROM webhook_deliveries d WHERE d.sub_id=s.id AND d.status=\'ok\') ok_cnt
        FROM webhook_subs s ORDER BY s.id');
    return $st->fetchAll();
}
function wh_sub_save(PDO $pdo, array $d, int $uid, string $uname): array {
    $id = (int)($d['id'] ?? 0);
    $event = trim((string)($d['event'] ?? ''));
    if ($event !== '*' && !isset(webhook_events()[$event])) throw new InvalidArgumentException('事件不识别：' . $event);
    $url = trim((string)($d['url'] ?? ''));
    if (!preg_match('#^https?://#i', $url)) throw new InvalidArgumentException('回调地址必须是 http(s):// 开头');
    $secret = trim((string)($d['secret'] ?? ''));
    if ($secret === '') $secret = bin2hex(random_bytes(16));
    $row = ['event' => $event, 'url' => mb_substr($url, 0, 255), 'secret' => mb_substr($secret, 0, 64),
        'active' => (int)($d['active'] ?? 1) ? 1 : 0, 'note' => mb_substr(trim((string)($d['note'] ?? '')), 0, 120)];
    if ($id > 0) {
        $set = implode(',', array_map(fn($k) => "`$k`=?", array_keys($row)));
        $args = array_values($row); array_push($args, $uid, mb_substr($uname, 0, 50), $id);
        $pdo->prepare("UPDATE webhook_subs SET $set, uid=?, uname=?, updated_at=NOW() WHERE id=?")->execute($args);
    } else {
        $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($row)));
        $ph = implode(',', array_fill(0, count($row), '?'));
        $args = array_values($row); array_push($args, $uid, mb_substr($uname, 0, 50));
        $pdo->prepare("INSERT INTO webhook_subs ($cols, uid, uname) VALUES ($ph,?,?)")->execute($args);
        $id = (int)$pdo->lastInsertId();
    }
    $st = $pdo->prepare('SELECT * FROM webhook_subs WHERE id=?');
    $st->execute([$id]);
    return $st->fetch();
}
/* 删订阅连带删它的投递留痕：留痕是按订阅方算的，订阅没了留一堆无主记录，
 * 统计（按 deliveries 计数）与列表（按 subs 关联）就会对不上——两边必须同一口径。 */
function wh_sub_delete(PDO $pdo, int $id): void {
    $pdo->prepare('DELETE FROM webhook_deliveries WHERE sub_id=?')->execute([$id]);
    $pdo->prepare('DELETE FROM webhook_subs WHERE id=?')->execute([$id]);
}

/* ---------- 事件触发与投递 ---------- */
/* 事件产生：为每个匹配的订阅建一条待投递记录，然后尝试立即投递一次。
 * 立即投递只是"顺手试一下"，失败留给 drain（cron/页面重试），绝不因为对方挂了拖住业务。 */
function webhook_emit(PDO $pdo, string $event, array $data): int {
    if (!isset(webhook_events()[$event])) return 0;
    $st = $pdo->prepare("SELECT id FROM webhook_subs WHERE active=1 AND (event=? OR event='*')");
    $st->execute([$event]);
    $ids = $st->fetchAll();
    if (!$ids) return 0;
    $payload = json_encode(['event' => $event, 'at' => date('Y-m-d H:i:s'), 'data' => $data], JSON_UNESCAPED_UNICODE);
    $ins = $pdo->prepare("INSERT INTO webhook_deliveries (sub_id, event, payload, status, attempts) VALUES (?,?,?,'pending',0)");
    $made = [];
    foreach ($ids as $r) {
        $ins->execute([(int)$r['id'], $event, $payload]);
        $made[] = (int)$pdo->lastInsertId();
    }
    foreach ($made as $did) { try { wh_deliver($pdo, $did); } catch (Throwable $e) { /* 旁路失败不影响业务 */ } }
    return count($made);
}

/* 业务路径统一走这个入口：回调是旁路，任何投递异常都不能影响业务主流程。
 * 此前四个调用点各自抄一句 try{...}catch(Throwable){}——同一句保证抄了四遍，
 * 新增调用点漏写一次，投递异常就会抛进业务。把「不许抛」收进单点，调用方一行即可。 */
function webhook_emit_safe(PDO $pdo, string $event, array $data): int {
    try { return webhook_emit($pdo, $event, $data); } catch (Throwable $e) { return 0; }
}

/* 单条投递：HMAC-SHA256 签名（订阅方用同一 secret 验签，防止伪造回调），超时 5 秒。
 * 失败按 attempts 指数退避（1,2,4,8,16 分钟），5 次后置 failed 不再重试——无脑重试会把对方打挂。 */
function wh_deliver(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT d.*, s.url, s.secret FROM webhook_deliveries d JOIN webhook_subs s ON s.id=d.sub_id WHERE d.id=?');
    $st->execute([$id]);
    $d = $st->fetch();
    if (!$d) throw new InvalidArgumentException('投递记录不存在');
    if ($d['status'] === 'ok') return ['ok' => true, 'msg' => '已投递过'];
    $body = (string)$d['payload'];
    $sig = hash_hmac('sha256', $body, (string)$d['secret']);
    $ch = curl_init((string)$d['url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-YYB-Event: ' . $d['event'],
            'X-YYB-Delivery: ' . $id, 'X-YYB-Signature: sha256=' . $sig],
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $attempts = (int)$d['attempts'] + 1;
    if ($code >= 200 && $code < 300) {
        $pdo->prepare("UPDATE webhook_deliveries SET status='ok', http_code=?, resp=?, attempts=?, delivered_at=NOW(), next_retry_at=NULL WHERE id=?")
            ->execute([$code, mb_substr((string)$resp, 0, 500), $attempts, $id]);
        return ['ok' => true, 'http_code' => $code];
    }
    $failedFinal = $attempts >= 5;
    $backoff = $failedFinal ? null : date('Y-m-d H:i:s', time() + 60 * (2 ** ($attempts - 1)));
    $pdo->prepare('UPDATE webhook_deliveries SET status=?, http_code=?, resp=?, attempts=?, next_retry_at=? WHERE id=?')
        ->execute([$failedFinal ? 'failed' : 'retry', $code, mb_substr((string)($err ?: $resp), 0, 500), $attempts, $backoff, $id]);
    return ['ok' => false, 'http_code' => $code, 'msg' => $err ?: ('HTTP ' . $code), 'final' => $failedFinal];
}

/* 待投递队列排空：cron 或页面「重试」调用 */
function wh_drain(PDO $pdo, int $limit = 20): array {
    $limit = max(1, min(100, $limit));
    $st = $pdo->query("SELECT id FROM webhook_deliveries WHERE status IN ('pending','retry')
        AND (next_retry_at IS NULL OR next_retry_at<=NOW()) ORDER BY id LIMIT $limit");
    $ok = 0; $bad = 0;
    foreach ($st->fetchAll() as $r) {
        $did = (int)$r['id'];
        try {
            $res = wh_deliver($pdo, $did);
            $res['ok'] ? $ok++ : $bad++;
        } catch (Throwable $e) {
            /* 订阅被删后残留的投递（无主记录）：不能让它把整轮重试炸掉，就地置失败并留原因 */
            $pdo->prepare("UPDATE webhook_deliveries SET status='failed', resp=?, next_retry_at=NULL WHERE id=?")
                ->execute([mb_substr('订阅已删除，无法投递：' . $e->getMessage(), 0, 500), $did]);
            $bad++;
        }
    }
    return ['ok' => $ok, 'bad' => $bad];
}

function wh_logs(PDO $pdo, int $limit = 100): array {
    $limit = max(1, min(300, $limit));
    $st = $pdo->query("SELECT d.id, d.event, d.status, d.http_code, d.attempts, d.created_at, d.delivered_at,
        d.next_retry_at, d.resp, s.url FROM webhook_deliveries d JOIN webhook_subs s ON s.id=d.sub_id
        ORDER BY d.id DESC LIMIT $limit");
    return $st->fetchAll();
}
function wh_stats(PDO $pdo): array {
    $r = $pdo->query("SELECT COUNT(*) cnt, IFNULL(SUM(status='ok'),0) ok_cnt, IFNULL(SUM(status='failed'),0) fail_cnt,
        IFNULL(SUM(status IN ('pending','retry')),0) pend_cnt FROM webhook_deliveries")->fetch() ?: [];
    foreach (['cnt', 'ok_cnt', 'fail_cnt', 'pend_cnt'] as $k) $r[$k] = (int)($r[$k] ?? 0);
    $r['sub_cnt'] = (int)$pdo->query('SELECT COUNT(*) FROM webhook_subs')->fetchColumn();
    $r['active_sub'] = (int)$pdo->query('SELECT COUNT(*) FROM webhook_subs WHERE active=1')->fetchColumn();
    $r['key_cnt'] = (int)$pdo->query('SELECT COUNT(*) FROM api_keys WHERE active=1')->fetchColumn();
    return $r;
}

/* ---------- 开放 API 密钥 ---------- */
/* 密钥格式 yyb_<prefix>_<secret>：prefix 为 'k'+6hex（共 7 位），secret 为 40hex。
   库里只存 prefix 与 sha256(secret)，明文只在创建时返回一次（丢了只能吊销重发）。 */
function api_key_create(PDO $pdo, string $name, array $scopes, int $uid, string $uname): array {
    $name = trim($name);
    if ($name === '') throw new InvalidArgumentException('密钥名称不能为空');
    $valid = ['patients', 'visits', 'drugs', 'stock', 'charges', 'stats'];
    foreach ($scopes as $s) if (!in_array($s, $valid, true)) throw new InvalidArgumentException('范围不识别：' . $s);
    if (!$scopes) throw new InvalidArgumentException('至少给一个访问范围');
    $prefix = 'k' . bin2hex(random_bytes(3));
    $secret = bin2hex(random_bytes(20));
    $pdo->prepare('INSERT INTO api_keys (name, prefix, secret_hash, scopes, active, uid, uname) VALUES (?,?,?,?,1,?,?)')
        ->execute([mb_substr($name, 0, 60), $prefix, hash('sha256', $secret), implode(',', $scopes), $uid, mb_substr($uname, 0, 50)]);
    return ['id' => (int)$pdo->lastInsertId(), 'key' => 'yyb_' . $prefix . '_' . $secret, 'prefix' => $prefix,
        'scopes' => $scopes, 'name' => $name];
}
function api_key_list(PDO $pdo): array {
    $st = $pdo->query('SELECT id, name, prefix, scopes, active, call_cnt, last_used_at, uname, created_at FROM api_keys ORDER BY id DESC');
    return $st->fetchAll();
}
function api_key_revoke(PDO $pdo, int $id): void {
    $pdo->prepare('UPDATE api_keys SET active=0 WHERE id=?')->execute([$id]);
}
/* 验签：返回密钥行（含 scopes 数组），失败抛异常。调用方按 scope 判权。 */
function api_key_verify(PDO $pdo, string $key): array {
    if (!preg_match('/^yyb_(k[0-9a-f]{6})_([0-9a-f]{40})$/', $key, $m)) throw new InvalidArgumentException('密钥格式不正确');
    $st = $pdo->prepare('SELECT * FROM api_keys WHERE prefix=? AND active=1 LIMIT 1');
    $st->execute([$m[1]]);
    $k = $st->fetch();
    if (!$k) throw new InvalidArgumentException('密钥不存在或已吊销');
    if (!hash_equals((string)$k['secret_hash'], hash('sha256', $m[2]))) throw new InvalidArgumentException('密钥不匹配');
    $pdo->prepare('UPDATE api_keys SET call_cnt=call_cnt+1, last_used_at=NOW() WHERE id=?')->execute([(int)$k['id']]);
    $k['scopes_arr'] = array_filter(array_map('trim', explode(',', (string)$k['scopes'])));
    return $k;
}
