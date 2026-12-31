<?php
/* 有医帮 - 全局配置 */
declare(strict_types=1);

session_start();
date_default_timezone_set('Asia/Shanghai');
require_once __DIR__ . '/lib/clock.php'; /* 时钟源单一口径（见 lib/clock.php） */
require_once __DIR__ . '/lib/sec_headers.php'; /* 应用层安全响应头（见 lib/sec_headers.php） */
require_once __DIR__ . '/lib/fetch_decrypt.php'; /* 取数层手机号解密（见 lib/fetch_decrypt.php） */
sec_headers(); /* 每个响应都下发：防点击劫持/MIME 嗅探/Referer 泄漏 */
mb_internal_encoding('UTF-8');

// MySQL（PDO 预处理防注入）
define('DB_HOST', 'localhost');
define('DB_NAME', 'youyibang');
define('DB_USER', 'youyibang');
define('DB_PASS', '<你的数据库密码>');

// 医生登录账号
define('ADMIN_USER', 'admin');
define('ADMIN_PASS', 'youyibang2026');

// EMR 哈希链初始种子（全表首条 emr_records 的 prev_hash）
define('EMR_SEED', 'youyibang-emr-genesis-2026');

/* 模型服务实况（2026-11-27）：网关只提供 DeepSeek-V4.1-Flash-1017-TensorFold-Zig；
   旧名 glm-5.3-flash 仅作别名兼容。端点须为「服务器可达」的地址——局域网网关只有
   私有 IPv6(ULA)，云端无法直连，故生产走 SSH 反向隧道（见 bin/yyb_llm_tunnel.sh）。 */
$LLM_ENDPOINTS = [
    ['base' => 'http://127.0.0.1:18771/v1', 'key' => '<你的API-Key>', 'model' => 'DeepSeek-V4.1-Flash-1017-TensorFold-Zig'],
    ['base' => 'http://beiheng.heiyu.space:1314/v1', 'key' => '<你的API-Key>', 'model' => 'DeepSeek-V4.1-Flash-1017-TensorFold-Zig'],
];

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             /* 取数层解密单点：手机号在库里是密文，读出来必须是明文。放在这里而不是逐个读点加解密，
                是因为手机号有 35 处读点——漏一处就把 enc:v1:... 流给用户，而且不报错。 */
             PDO::ATTR_STATEMENT_CLASS => ['YybDecryptStatement']]
        );
        /* 时钟源单一口径：把会话时区钉成 +08:00，让 SQL 的 NOW()/CURRENT_TIMESTAMP 与 PHP 的
           Asia/Shanghai 同源。不钉的话 MySQL 取的是服务器 OS 时区，换机器/装系统选了 UTC 就会出现
           「一半时间记 +08、一半记 UTC」的 8 小时错位，跨天取数、日结、超时判断全按错的那半算。 */
        clock_pin($pdo);
    }
    return $pdo;
}

function need_login(): void {
    if (empty($_SESSION['login'])) {
        if (is_api()) { http_response_code(401); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['error' => '未登录']); exit; }
        header('Location: login.php'); exit;
    }
    session_revalidate();
}
function is_api(): bool { return str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'api.php'); }

/* 会话复核：停用账号、变更角色必须即时生效。
 * 会话里存的是登录瞬间的角色快照，若不回源核对，被停用的账号在 cookie 有效期内
 * 仍能继续操作、被降级的管理员仍持管理员权限——账号管理页上的「停用/降级」就成了
 * 只管下一次登录的空话。这里按 uid 回查 users 表，active=0 直接踢下线，角色以库为准。
 * 内置管理员（ADMIN_USER 常量账号）不在 users 表，跳过复核；库异常不打断业务。 */
/* 被踢下线的原因要能带到登录页。会话销毁后下一次请求的会话是空的，
 * need_login() 会在进入复核前直接跳 login.php，off 参数根本带不上——
 * 于是用一次性 cookie 记原因（120 秒），登录页读完即清。 */
function kick_reason(int $code): void {
    @setcookie('yyb_off', (string)$code, ['expires' => time() + 120, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
}
function session_revalidate(): void {
    $uname = (string)($_SESSION['uname'] ?? '');
    if ($uname !== '' && defined('ADMIN_USER') && $uname === (string)ADMIN_USER) return;
    $uid = (int)($_SESSION['uid'] ?? 0);
    if ($uid <= 0) return;
    try {
        $st = db()->prepare('SELECT username, role, active, session_ver FROM users WHERE id=? LIMIT 1');
        $st->execute([$uid]);
        $row = $st->fetch();
    } catch (Throwable $e) {
        return;
    }
    if (!$row || (int)$row['active'] !== 1) {
        kick_reason(1);
        $_SESSION = [];
        session_destroy();
        if (is_api()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => '账号已停用，请重新登录'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: login.php?off=1'); exit;
    }
    /* 会话版本号：改密/重置密码/强制下线会让库里的 session_ver 递增，
     * 其他设备上拿着旧 cookie 的会话在这里被判过期——否则改完密码，旧会话照样能用到
     * 自己过期，等于密码改了没生效。off=2 与停用（off=1）分开，登录页才能说清原因。 */
    if ((int)($row['session_ver'] ?? 0) !== (int)($_SESSION['sver'] ?? 0)) {
        kick_reason(2);
        $_SESSION = [];
        session_destroy();
        if (is_api()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => '账号密码已变更，请重新登录'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: login.php?off=2'); exit;
    }
    $_SESSION['role'] = (string)$row['role'];
    $_SESSION['uname'] = (string)$row['username'];
    /* 会话闲置超时（等保：会话超时退出）。超过配置分钟数没有请求即踢下线，
     * 与"停用/改密"分开（off=3），登录页才能说清是被超时退出的。
     * 内置管理员不受限（没有 users 行，配置读不到也无所谓）；配置读失败不打断业务。 */
    try {
        require_once __DIR__ . '/lib/sec.php';
        $idle = sec_idle_check(db());
    } catch (Throwable $e) {
        $idle = ['idle' => false, 'mins' => 0];
    }
    if ($idle['idle']) {
        /* 超时退出要留痕（等保：审计覆盖重要安全事件）。此时会话还在，
         * 先记一条 sec_idle_logout 再销毁，否则审计里只剩"人走了"，看不出为什么走。 */
        try {
            if (function_exists('sec_event')) sec_event(db(), 'sec_idle_logout', '会话闲置 ' . $idle['mins'] . ' 分钟，已退出');
        } catch (Throwable $e) {}
        kick_reason(3);
        $_SESSION = [];
        session_destroy();
        if (is_api()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => '长时间未操作，请重新登录'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: login.php?off=3'); exit;
    }
}

/* AI 结果缓存与命中率统计（实现在 lib/aicache.php，随版本库走）。
 * 必须引：ai_dx/ai_treatment/ai_dx_org 都直接调用 ai_cache_get/ai_cache_set，
 * 缺这段就是 undefined function，AI 功能整条链路 500。 */
require_once __DIR__ . '/lib/aicache.php';

/* 端点清单：优先读 ai_endpoints 表（AI 配置页可视化维护，sort 小者先行）；
 * 表为空或查询失败（如未建表）回退到 config 里的 $LLM_ENDPOINTS，保证升级零停机 */
function llm_endpoints(): array {
    static $rows = null;
    if ($rows !== null) return $rows;
    try {
        $rows = db()->query('SELECT base, api_key AS "key", model FROM ai_endpoints WHERE enabled=1 ORDER BY sort, id')->fetchAll();
    } catch (Throwable $e) { $rows = []; }
    if (!$rows) { global $LLM_ENDPOINTS; $rows = $LLM_ENDPOINTS; }
    return $rows;
}

/* 调用大模型（非流式），自动故障切换；失败返回 null */
function llm_chat(array $messages, float $timeout = 120): ?string {
    foreach (llm_endpoints() as $ep) {
        $ch = curl_init(rtrim($ep['base'], '/') . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int)$timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $ep['key'],
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $ep['model'],
                'messages' => $messages,
                'stream' => false,
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) continue;
        $j = json_decode($res, true);
        if (isset($j['choices'][0]['message']['content']) && $j['choices'][0]['message']['content'] !== '') {
            return $j['choices'][0]['message']['content'];
        }
    }
    error_log('LLM fail: ' . ($err ?? 'no endpoint reachable'));
    return null;
}

/* 简易 Markdown 渲染（标题/加粗/列表/段落，安全转义） */
function md_render(string $md): string {
    $md = htmlspecialchars($md, ENT_QUOTES, 'UTF-8');
    $lines = preg_split('/\r\n|\r|\n/', $md);
    $html = ''; $inList = false;
    foreach ($lines as $line) {
        $line = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $line);
        if (preg_match('/^#{1,4}\s+(.*)$/', $line, $m)) {
            if ($inList) { $html .= '</ul>'; $inList = false; }
            $html .= '<h3>' . $m[1] . '</h3>';
        } elseif (preg_match('/^\s*[-*]\s+(.*)$/', $line, $m)) {
            if (!$inList) { $html .= '<ul>'; $inList = true; }
            $html .= '<li>' . $m[1] . '</li>';
        } elseif (trim($line) === '') {
            if ($inList) { $html .= '</ul>'; $inList = false; }
        } else {
            if ($inList) { $html .= '</ul>'; $inList = false; }
            $html .= '<p>' . $line . '</p>';
        }
    }
    if ($inList) $html .= '</ul>';
    return $html;
}

// ASR 语音转写端点（OpenAI 兼容 /v1/audio/transcriptions，按顺序故障切换）
// 用于「云端分片转写」：浏览器录音每 4s 分片上传，实时出字；
// 解决 Chrome 内置语音识别（依赖 Google 服务）在国内网络静默失败的问题
$ASR_ENDPOINTS = [
    ['base' => 'http://127.0.0.1:8765/v1', 'key' => 'local', 'model' => 'whisper-1'], // 本机 faster-whisper（可选）
    // ['base' => 'http://your-asr-server/v1', 'key' => 'your-key', 'model' => 'whisper-1'],
];
