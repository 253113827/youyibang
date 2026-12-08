<?php
/* 有医帮 · 函数依赖闭包自检（CLI，verify.sh 第 64 组调用）
 *
 * 为什么要有这个脚本：
 *   PHP 的"缺 require"不报编译错，只在**真正执行到那一行**时炸成
 *   `Call to undefined function xxx()`。也就是说一个页面可能三个月没人走到那条分支，
 *   缺陷就静静躺着；等用户第一次用它（比如第一次上传表格），得到的是一句白屏英文报错。
 *   2026-12 的数据导入就是这样：upload.php 页面在、import.php 接口在、引擎也在，
 *   唯独 lib/importer.php 少一行 require name.php，上传直接炸在 name_h()。
 *
 * 做法（按构造覆盖，不靠人记）：
 *   1) 扫全仓 php 文件的**PHP 段**（页面里大段 JS 里也有同名函数，混进来全是误报），
 *      建"函数名 → 定义文件"表；只认本仓定义的函数，扩展函数不参与；
 *   2) 对每个文件，解析它自己（含 require 链）能引到的文件集合——传递闭包，
 *      A require B、B require C 时 A 能用 C 的函数，只查一层会大量误报；
 *   3) 找出"本文件调用了、但引不到定义、也不是本文件自己定义"的函数 → 缺依赖。
 *
 * 三条降噪规则，都必须写清理由（否则等于把缺陷放过）：
 *   · config.php 在仓库里只有 config.example.php（真文件含库密码，不进 git）——
 *     按同一份定义算，否则每个页面都会报"缺 db()"；
 *   · 反向引用：定义文件反过来 require 本文件时不算缺——典型是 api.php 定义
 *     rx_rule_hits() 而 lib/rxcheck.php 调用它，lib 被入口引用，天然成环；
 *   · 白名单 deps_allow() 只放真正由运行时提供、静态查不到的函数，逐条写理由。
 *
 * 用法：php scripts/t_deps.php [--verbose]
 * 退出码：0 全部齐全；1 有文件缺依赖（列出文件、缺的函数、定义在哪、该补哪行）。
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
/* 根目录可被环境变量指定：verify.sh 用它跑反向对照——喂一对「有调用、无 require」的假文件，
 * 自检必须报缺；补上 require 后必须报齐。只验「齐」不验「能报缺」，等于没验。 */
$ROOT = getenv('T_DEPS_ROOT') ?: dirname(__DIR__);

/* 白名单：允许在"引不到定义"的文件里出现的函数，理由逐条写明。
 * 空表示当前没有任何豁免——宁可报出来，也不要默默放过。 */
function deps_allow(): array
{
    return [];
}

/* 只留 PHP 段：页面里 <script> 的 JS 函数（esc/money/load/api…）与 PHP 全局函数同名，
 * 不剥掉的话每个页面都会报一堆假缺失。 */
function deps_php_only(string $s): string
{
    $out = '';
    $n = preg_match_all('/<\?php(.*?)(?:\?>|$)/s', $s, $m);
    if ($n) foreach ($m[1] as $seg) $out .= $seg . "\n";
    return $out;
}

/* 去注释：文件头大段说明里到处写着函数名，留着会把"提到"当成"调用"。 */
function deps_no_comment(string $s): string
{
    $s = preg_replace('#/\*.*?\*/#s', ' ', $s);
    $s = preg_replace('#(?<!:)//[^\n]*#', ' ', (string)$s);
    $s = preg_replace('/#[^\n]*/', ' ', (string)$s);
    return (string)$s;
}

/* 去字符串与 heredoc：只在**找调用点**时用。
 * 自检脚本常把一段假源码装进 heredoc（scripts/t_auth.php 里就有 require_perm()/ok()），
 * 那是"被检查的文本"，不是"本文件的调用"，留着必然误报。 */
function deps_no_str(string $s): string
{
    $s = preg_replace('/<<<[\'"]?(\w+)[\'"]?\n.*?\n\1;/s', ' ', $s);
    $s = preg_replace('/\'(?:\\\\.|[^\'\\\\])*\'/s', "''", (string)$s);
    $s = preg_replace('/"(?:\\\\.|[^"\\\\])*"/s', '""', (string)$s);
    return (string)$s;
}

function deps_files(string $root): array
{
    /* 只扫本仓的三个位置：根目录页面、lib/、scripts/。
     * 不做递归——线上根目录还挂着 _bak_20261111/ 与 youyibang/ 两个整站副本，
     * 递归进来会把**旧副本里的同名函数**当成定义（fee.php 有新旧两份时，
     * 定义表指到旧那份，于是每个页面都被判成缺依赖）。范围写死才是确定的。 */
    $out = [];
    foreach (glob($root . '/*.php') ?: [] as $p) $out[] = basename($p);
    foreach (['lib', 'scripts'] as $dir) {
        foreach (glob($root . '/' . $dir . '/*.php') ?: [] as $p) $out[] = $dir . '/' . basename($p);
    }
    sort($out);
    return $out;
}

function deps_defs(array $files, string $root): array
{
    /* 一个函数名可能被多个文件定义（历史遗留的同名副本）。这里保留全部定义文件：
     * 只要其中**任何一个**在调用方的 require 链里，这个调用就能跑通。 */
    $defs = [];
    foreach ($files as $f) {
        $s = deps_no_comment(deps_php_only((string)file_get_contents($root . '/' . $f)));
        if (preg_match_all('/^function\s+([A-Za-z_]\w*)\s*\(/m', $s, $m)) {
            foreach ($m[1] as $fn) $defs[$fn][] = $f;
        }
    }
    /* config.php 与 config.example.php 是同一份定义（真文件含库密码，不进 git） */
    if (isset($defs['db']) && in_array('config.example.php', $defs['db'], true)) {
        foreach ($defs as $fn => $files2) {
            if (in_array('config.example.php', $files2, true) && !in_array('config.php', $files2, true)) {
                $defs[$fn][] = 'config.php';
            }
        }
    }
    return $defs;
}

function deps_norm(string $base, string $rel, bool $anchored): string
{
    if (!$anchored) {
        /* 字面路径（不拼 __DIR__）是绝对/站点根写法，按仓库根归一。
         * 关键点：归一后**不能再拼当前文件目录**——否则 /www/.../config.php 会被拼成 scripts/config.php。 */
        $pos = strpos($rel, '/youyibang.com/');
        if ($pos !== false) return substr($rel, $pos + strlen('/youyibang.com/'));
        return ltrim($rel, '/');
    }
    $parts = [];
    foreach (explode('/', dirname($base) . '/' . ltrim($rel, '/')) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { array_pop($parts); continue; }
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function deps_closure(string $file, string $root, array &$seen = []): array
{
    if (isset($seen[$file])) return $seen;
    $seen[$file] = true;
    $path = $root . '/' . $file;
    if (!is_file($path)) {
        /* config.php 不在仓库时按 example 的引用算 */
        if ($file === 'config.php') return deps_closure('config.example.php', $root, $seen);
        return $seen;
    }
    $s = deps_no_comment(deps_php_only((string)file_get_contents($path)));
    /* 两种写法分开认：__DIR__ 拼接（相对当前文件目录）与字面绝对路径（站点根）。 */
    if (preg_match_all('/require(?:_once)?\s+(__DIR__\s*\.\s*)?[\'"]([^\'"]+)[\'"]/', $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $one) {
            deps_closure(deps_norm($file, $one[2], $one[1] !== ''), $root, $seen);
        }
    }
    return $seen;
}

$root = $ROOT;
$files = deps_files($root);
$defs = deps_defs($files, $root);
$allow = deps_allow();
$verbose = in_array('--verbose', $argv, true);
$bad = [];
$checked = 0;

foreach ($files as $f) {
    $raw = deps_no_str(deps_no_comment(deps_php_only((string)file_get_contents($root . '/' . $f))));
    /* 调用点：排除 $fn( 、->f( 、::f( ；只取本仓定义过的函数名 */
    if (!preg_match_all('/(?<![\w$>:\]])([A-Za-z_]\w*)\s*\(/', $raw, $m)) continue;
    $own = [];
    if (preg_match_all('/^function\s+([A-Za-z_]\w*)\s*\(/m', $raw, $mo)) $own = array_flip($mo[1]);
    $used = [];
    foreach ($m[1] as $fn) {
        if (isset($own[$fn]) || !isset($defs[$fn]) || isset($allow[$fn])) continue;
        $used[$fn] = true;
    }
    if (!$used) continue;
    $checked++;
    $cl = deps_closure($f, $root);
    $miss = [];
    foreach (array_keys($used) as $fn) {
        $hit = false;
        foreach ($defs[$fn] as $df) {
            if (isset($cl[$df])) { $hit = true; break; }
            /* 反向引用：定义文件反过来引本文件（入口定义、lib 调用），不算缺 */
            if (isset(deps_closure($df, $root)[$f])) { $hit = true; break; }
        }
        if (!$hit) $miss[$fn] = implode(' 或 ', $defs[$fn]);
    }
    if ($miss) $bad[$f] = $miss;
    elseif ($verbose) echo "  OK  $f\n";
}

if (!$bad) {
    echo "OK  函数依赖齐全：$checked 个调用文件全部能在自身 require 链里找到定义\n";
    exit(0);
}
echo "FAIL 缺依赖的文件 " . count($bad) . " 个：\n";
foreach ($bad as $f => $miss) {
    $need = array_values(array_unique(array_values($miss)));
    echo "  $f\n";
    foreach ($miss as $fn => $where) echo "     - $fn() 定义在 $where\n";
    echo "     → 需补 " . implode(' ', array_map(function ($w) { return "require_once __DIR__ . '/$w';"; }, $need)) . "\n";
}
exit(1);
