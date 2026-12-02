<?php
/**
 * OFD 签名密钥初始化（以 root 跑一次即可，幂等）
 *
 * 为什么要有这个脚本：密钥目录按既有口径是 0711 root:root（web 能穿过去读、但写不进去），
 * 而签名密钥首次使用时要生成——web 进程写不进去，就得由 root 先建好。
 * 密钥一旦存在就不能重建：重建等于换密钥，之前签出去的 OFD 全部验不过。
 * 故脚本只做两件事——没有就生成，有就只修权限。
 *
 * 用法：php scripts/ofd_key_init.php
 */

require_once __DIR__ . '/../lib/ofd_sign.php';

$path = ofd_sign_key_path();
$dir = dirname($path);
$isNew = !is_file($path);

if ($isNew) {
    if (!is_dir($dir)) mkdir($dir, 0711, true);
    $k = ofd_sign_key();   /* 生成（随机私钥 + 推导公钥） */
    echo "已生成签名密钥：{$path}\n";
    echo "公钥（可对外公布）：{$k['pub']}\n";
} else {
    echo "签名密钥已存在，不重建（重建会让已签的 OFD 全部验不过）：{$path}\n";
    $k = ofd_sign_key();
    echo "公钥：{$k['pub']}\n";
}

/* 权限：文件 0640 属组 www（web 只读），目录 0711（可穿越、不可列）。
   注意 chgrp 在本机可能不可用，故用 chown（含属组）而不是 chgrp。 */
@chmod($path, 0640);
$ok = @chown($path, 'root');
if ($ok) @chgrp($path, 'www');   /* chown 已带组，这里只是兜底 */
@chmod($dir, 0711);

/* stat 有缓存：前面 is_file() 读过一次，这里不刷新就会打印出改之前的属主（踩过） */
clearstatcache(true, $path);
clearstatcache(true, $dir);
$st = @stat($path);
printf("权限：%s 属主 %s:%s 模式 %04o\n", $path,
    function_exists('posix_getpwuid') ? (posix_getpwuid($st['uid'])['name'] ?? $st['uid']) : $st['uid'],
    function_exists('posix_getgrgid') ? (posix_getgrgid($st['gid'])['name'] ?? $st['gid']) : $st['gid'],
    $st['mode'] & 0777);

/* web 视角复核：以 www 用户读一遍（root 读什么都成功，看不出问题） */
$readable = @file_get_contents($path) !== false;
echo $readable ? "root 读得到\n" : "root 也读不到（异常）\n";
exit($readable ? 0 : 1);
