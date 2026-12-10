<?php
/* 应用层安全响应头（唯一实现）。
 *
 * 为什么要单列一份：此前全站只有 nginx 加的一条 HSTS，PHP 侧一个安全头都没有——
 * 页面可以被任意站点用 iframe 嵌进去（点击劫持：患者在假冒页面里点"确认收费"），
 * 浏览器会按内容猜 MIME（把上传的病历图片当脚本执行），Referer 会把患者 ID
 * 顺着外链泄给第三方。这三件事都不报错，属于"看不见的漏"。
 *
 * 分工说明（与 nginx 的边界）：
 *   - HSTS 留在 nginx：它要覆盖静态文件与 30x 跳转，PHP 管不到那些响应；
 *   - 其余头放 PHP：随每个应用响应下发，页面/接口/打印页一视同仁。
 * 两处职责不重叠，不是同一件事写两份。
 *
 * CSP 口径：全站无外部 CDN（脚本/样式/字体/图片全是本地的），所以 default-src 'self'
 * 不牺牲任何功能。页面里大量内联 <script> 与 style 属性，故必须留 'unsafe-inline'——
 * 这不是偷懒，是这套代码的既有形态；要收紧到 nonce 得改几十个页面，收益不抵风险。
 * img-src/media-src 放 data: 与 blob:：舌象照片、语音回放走的是这两种来源。
 */
declare(strict_types=1);

function sec_headers(): void {
    /* CLI（脚本/定时任务）没有 HTTP 响应可发；已经输出过内容的响应也补不上了 */
    if (PHP_SAPI === 'cli' || headers_sent()) return;

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    /* 语音录入与舌象拍照要用摄像头/麦克风，按 self 放行，别把功能关掉 */
    header('Permissions-Policy: camera=(self), microphone=(self), geolocation=(self)');
    header("Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'unsafe-inline'; "
        . "style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob:; "
        . "font-src 'self' data:; "
        . "media-src 'self' blob:; "
        . "connect-src 'self'; "
        . "object-src 'none'; "
        . "base-uri 'self'; "
        . "form-action 'self'; "
        . "frame-ancestors 'self'");
}

/* 自检：返回本次响应实际发出的安全头，供 sec_headers_check 接口复核。
 * 判定标准是"该有的都有、且口径正确"——头被删掉、CSP 被放宽成 *、XFO 被改成 ALLOWALL
 * 都会让 ok 变 false。 */
function sec_headers_expect(): array {
    return [
        'x-content-type-options' => 'nosniff',
        'x-frame-options'        => 'SAMEORIGIN',
        'referrer-policy'        => 'same-origin',
        'content-security-policy' => "default-src 'self'",
    ];
}
