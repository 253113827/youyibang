<?php
/* 有医帮 - JSON 响应封装单点（成功/失败）
 * 为什么抽出来：api.php 与 import.php 原先各写一份，而且**两份的形状不一样**——
 * api.php 的失败只回 {"error":"..."}，import.php 的失败回 {"ok":false,"error":"..."}。
 * 前端有的按 j.error 判、有的按 j.ok 判，同一套系统里"失败"长什么样取决于打的是哪个入口，
 * 写新页面时得先猜这个接口属于哪一类。这里统一成一种形状，两个入口都引这一份。
 *
 * 形状（统一后）：
 *   成功 {"ok":true, ...业务字段}
 *   失败 {"ok":false, "error":"原因"}  + HTTP 状态码
 * 兼容性说明：给失败响应补上 ok:false 是向后兼容的——按 j.ok 判的客户端本来就会得到假值
 * （字段不存在也是假值），按 j.error 判的客户端仍能读到原因；不会把"失败"读成"成功"。
 * 打印类接口（print_*）不走这里：它们直接输出 HTML，不返回 JSON。 */

function json_out(array $data): void {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* 失败：带 HTTP 状态码，形状固定含 ok:false + error */
function fail(string $msg, int $code = 400): void {
    if (!headers_sent()) http_response_code($code);
    json_out(['ok' => false, 'error' => $msg]);
}

/* 成功：业务字段原样展开，ok 缺省补 true。
 * 注意业务字段自带 ok 时保留业务值——自检类接口（fee_selfcheck / clock_check）的 ok 是
 * 「检查是否通过」，不是「接口是否成功」；强行覆盖成 true 会把"没通过"伪装成"通过"。
 * 这类接口因此有两个层次：HTTP 200 + ok:false 表示接口正常返回、但检查未通过。 */
function ok(array $data = []): void {
    json_out($data + ['ok' => true]);
}
