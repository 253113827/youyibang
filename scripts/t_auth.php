<?php
/* 有医帮 - 接口鉴权覆盖面行为验证（CLI）
 *
 * 验三件事：
 *   ① 现有 300+ 分支全部「有写操作就有角色闸或已声明例外」，漏鉴权为 0；
 *   ② 反向对照：喂一段没有鉴权的写分支，自检必须报出来——不验反向等于没验
 *      （自检本身也会骗人：永远返回 ok 的自检看起来最漂亮）；
 *   ③ 登录闸与自检必须同源：api.php 的公开清单读 api_public_acts()，不是自己再写一份。
 *
 * 用法：php scripts/t_auth.php   输出 OK / FAIL:原因
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth_matrix.php';

$badList = [];
function t_auth_chk(bool $cond, string $msg): void { global $badList; if (!$cond) $badList[] = $msg; }

/* ① 现有源码 */
$r = api_auth_scan();
t_auth_chk($r['total'] >= 300, '分支数异常（' . $r['total'] . '），源码解析可能失效');
t_auth_chk($r['ok'], '仍有漏鉴权的写分支：' . implode('、', array_keys($r['missing'])));

/* ② 反向对照：造三段假源码，期望各不相同 */
$fake = <<<'PHP'
case 'fake_write_noauth': {
    $pdo->prepare('UPDATE t SET a=1 WHERE id=?')->execute([1]);
}
case 'fake_write_auth': {
    require_perm('patient_edit');
    $pdo->prepare('UPDATE t SET a=1 WHERE id=?')->execute([1]);
}
case 'appt_book': {
    $pdo->prepare('INSERT INTO appointments (name) VALUES (?)')->execute(['x']);
}
case 'fake_read': {
    ok($pdo->query('SELECT 1')->fetchColumn());
}
PHP;
$f = api_auth_scan($fake);
t_auth_chk(isset($f['missing']['fake_write_noauth']), '反向对照失效：无鉴权写分支没被报出来');
t_auth_chk(!isset($f['missing']['fake_write_auth']), '误报：有 require_perm 的分支被当成漏鉴权');
t_auth_chk(!isset($f['missing']['appt_book']), '误报：公开接口被当成漏鉴权');
t_auth_chk(!isset($f['missing']['fake_read']), '误报：纯读分支被当成漏鉴权');
t_auth_chk(count($f['missing']) === 1, '假源码的漏鉴权条数应为 1，实际 ' . count($f['missing']));

/* ③ 同源：登录闸必须读同一份清单 */
$src = (string)file_get_contents(__DIR__ . '/../api.php');
t_auth_chk(strpos($src, '!in_array($act, api_public_acts(), true)') !== false, '登录闸没读 api_public_acts()（两处清单会漂移）');
t_auth_chk(strpos($src, "'patient_self_query', 'appt_book'") === false, 'api.php 里仍有一份写死的公开清单（应与库同源）');

if ($badList) { echo 'FAIL:' . implode('；', $badList) . "\n"; exit(1); }
echo "OK\n";
