<?php
/* 有医帮 - 接口鉴权口径与覆盖面自检
 *
 * 干什么：api.php 是一个 300+ 分支的入口。每个分支要不要权限、要哪个权限，原先全靠写代码的人
 * 记得加 require_perm。漏一个不报错——接口照常工作，只是「本来该拦住的人也能改」。这类缺口
 * 没有任何运行时症状，只能靠覆盖面检查发现。
 *
 * 口径：
 *   - 登录闸（need_login）不等于角色闸。除公开接口外所有人登录后都能进，角色闸才决定谁能写。
 *   - 公开接口必须来自同一份清单：api.php 的登录闸与这里的自检都读 api_public_acts()，
 *     两处各写一份清单必然漂移（一处加了、另一处没加，自检就会把公开接口报成漏鉴权）。
 *   - 例外必须写理由：公开（靠三要素/签名/令牌自证）、自证（验证当前密码）、按 uid 限定
 *     （只读写自己那行）、协作类（多角色都要做，权限在别处管）。不写理由的例外会变成遮羞布。
 *   - 自检只判「有没有声明」，不判「声明得对不对」——后者靠人看理由。
 */

/* 公开接口：不需要登录即可调用。api.php 的登录闸与自检共用这一份。 */
function api_public_acts(): array {
    return ['patient_self_query', 'appt_book', 'appt_mine', 'appt_now', 'appt_doctors',
            'appt_slots_view', 'appt_queue_board', 'wx_login', 'wx_my'];
}

/* 免角色闸的例外（不含公开接口——那类自动豁免）。每条必须写理由。 */
function api_auth_exempt(): array {
    return [
        'user_change_pw'              => '自证：改自己的密码，必须验证当前密码（会话被劫持也换不掉）',
        'tpl_get'                     => '按 uid 限定：模板查询带 doctor_id=当前用户，读不到别人的',
        'save_rx_template'            => '按 uid 限定：只往自己名下写模板',
        'visit_start'                 => '接诊开单：任何登录角色可开（收费员代开、助理开单是既有流程），排队与调序另受 queue_manage 管',
        'appt_walkin'                 => '现场接诊：同上，把预约转成就诊是柜台日常动作',
        'save_recording_transcript'   => '归属校验：录音所属就诊必须是本人接诊或 admin（见接口内 check）',
    ];
}

/* 从 api.php 源码切出每个 case 的代码块。$src 为空时读 api.php（可传入假源码用于自测）。 */
function api_source_cases(?string $src = null): array {
    if ($src === null) $src = (string)file_get_contents(__DIR__ . '/../api.php');
    $hits = [];
    if (!preg_match_all("/case '([a-z0-9_]+)':/", $src, $m, PREG_OFFSET_CAPTURE)) return [];
    $n = count($m[0]);
    for ($i = 0; $i < $n; $i++) {
        $name = $m[1][$i][0];
        $start = $m[0][$i][1];
        $end = ($i + 1 < $n) ? $m[0][$i + 1][1] : strlen($src);
        $hits[$name] = substr($src, $start, $end - $start);
    }
    return $hits;
}

/* 覆盖面自检：返回 {total, exempt:{case:理由}, missing:{case:写操作说明}, ok}
 *
 * 「漏鉴权」的判定是：块内有写操作（INSERT/UPDATE/DELETE），且块内没有任何鉴权痕迹
 * （require_perm / check_owner / check_visit / current_user），且不在公开清单与例外声明里。 */
function api_auth_scan(?string $src = null): array {
    $cases = api_source_cases($src);
    $pub = api_public_acts();
    $ex = api_auth_exempt();
    $out = ['total' => count($cases), 'exempt' => [], 'missing' => [], 'ok' => true];
    foreach ($cases as $name => $code) {
        if (in_array($name, $pub, true)) { $out['exempt'][$name] = '公开接口（登录闸白名单）'; continue; }
        if (isset($ex[$name])) { $out['exempt'][$name] = $ex[$name]; continue; }
        $writes = [];
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $kw) {
            if (preg_match('/\b' . $kw . '\b/', $code)) $writes[] = $kw;
        }
        if (!$writes) continue; /* 纯读接口不要求角色闸（数据范围由查询条件限） */
        $hasAuth = preg_match('/require_perm\(|check_owner\(|check_visit\(|current_user\(\)/', $code) === 1;
        if (!$hasAuth) $out['missing'][$name] = implode('/', $writes);
    }
    $out['ok'] = !$out['missing'];
    return $out;
}
