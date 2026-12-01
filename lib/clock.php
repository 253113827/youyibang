<?php
/* 有医帮 - 时钟源单一口径
 * 问题：同一张表里既有 PHP 写的 `date('Y-m-d H:i:s')`，也有 SQL 写的 `NOW()`。
 * 两边时钟源不同——PHP 固定 Asia/Shanghai，MySQL 取的是服务器 OS 时区（SYSTEM）。
 * 只要服务器 OS 时区不是 +08（换机器、装系统时选了 UTC、云厂商镜像默认 UTC 都常见），
 * 同一笔业务就会一半记 +08 一半记 UTC，差 8 小时：日结跨天、报表区间取数、会话闲置超时
 * 全部按错的那一半算，而且不会报错——只有拿两列时间对着看才发现。
 *
 * 修法：连接建立后把会话时区钉死为 +08:00，让 NOW() 与 PHP 同源。
 * 表里全是 datetime（不是 timestamp），钉会话时区不会回溯改写历史值的解释方式，无迁移风险。
 * 本文件提供口径常量与自检；连接处（config.php 的 db()）负责实际执行。 */

function clock_tz(): string { return '+08:00'; }          /* SQL 会话时区（与 PHP Asia/Shanghai 同源） */
function clock_php_tz(): string { return 'Asia/Shanghai'; }

/* 连接后钉时区。db() 里调用；失败不阻断业务（只影响 NOW() 的偏移，不影响读写），
 * 但要能被自检看见——所以失败时把原因记进静态变量，clock_check() 会带出来。 */
function clock_pin(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo->exec("SET time_zone = '" . clock_tz() . "'");
        $ok = true;
    } catch (Throwable $e) {
        $ok = false;
        $GLOBALS['__clock_pin_err'] = $e->getMessage();
    }
    return $ok;
}

/* 自检：PHP 与 SQL 的当前时间差（秒）。0 才算同源；非 0 说明连接没钉住时区，
 * 或有人绕过了 db() 自己 new PDO。返回结构里带两边原值，便于直接看出差在哪。 */
function clock_check(?PDO $pdo = null): array {
    $php = date('Y-m-d H:i:s');
    $sql = '';
    $err = '';
    try {
        if ($pdo === null && function_exists('db')) $pdo = db();
        if ($pdo === null) throw new RuntimeException('没有可用的数据库连接');
        $sql = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        /* 把会话时区也带出来：只看 skew=0 不足以证明"钉住了"，因为服务器 OS 时区恰好是 +08 时
           不钉也一样是 0。要能看出钉的动作真的生效，得看会话时区是不是 +08:00。 */
        $tz = (string)$pdo->query('SELECT @@session.time_zone')->fetchColumn();
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    $skew = null;
    if ($sql !== '') $skew = strtotime($sql) - strtotime($php);
    return ['php_tz' => date_default_timezone_get(), 'php_now' => $php,
        'sql_now' => $sql, 'sql_session_tz' => $tz ?? '',
        'skew_seconds' => $skew,
        'pinned' => clock_pin($pdo ?? db()), 'error' => $err,
        'ok' => $skew === 0 && ($tz ?? '') === clock_tz()];
}
