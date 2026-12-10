<?php
/* AI 结果缓存（共享库）
 *
 * 为什么搬进版本库：ai_cache_get/ai_cache_set 原先只写在线上 config.php（被 gitignore），
 * 仓库里只有 config.example.php，而 example 里根本没有这两个函数——照 example 部署一套新环境，
 * ai_dx 第一次调用就是 Call to undefined function。实现必须进 git，config.php 只留 require。
 *
 * 口径约定（本次改动）：
 *  - `_cached` 只在**真正命中缓存**时出现。原先 ai_cache_set 就写死 `_cached=true`，
 *    导致首次生成（真跑了 LLM）也标成 cached，客户端无法区分「新生成」与「复用」。
 *  - 命中时附 `_cache_age`（秒），医生能看出这条结论是几分钟前的。
 *  - 每次 get 都记一次 hit 或 miss：miss 次数≈实际 LLM 调用次数，命中率由此可算。
 *
 * 失败一律降级：目录不可写、文件损坏、JSON 异常都按「无缓存」处理，绝不阻塞 AI 主流程。 */

function ai_cache_dir(): string {
    $d = rtrim(sys_get_temp_dir(), '/') . '/yyb_aicache';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}
function ai_cache_ttl(): int { return 900; } /* 15 分钟：同参数重复生成在医生操作节奏内可复用 */

function ai_cache_path(string $key): string {
    return ai_cache_dir() . '/' . md5($key) . '.json';
}
/* 键前缀即业务动作（aidx/trt/org…），统计按它分组，便于看出是哪类生成在烧钱 */
function ai_cache_action(string $key): string {
    $p = explode('_', $key, 2);
    $a = preg_replace('/[^a-z0-9]/', '', strtolower($p[0]));
    return $a !== '' ? $a : 'other';
}

/* ---------- 命中/未命中统计 ----------
 * 用 flock 串行化读改写：并发接诊时多个请求同时记数，无锁会互相覆盖。
 * 结构：{"days":{"YYYY-MM-DD":{"aidx":{"hit":n,"miss":n}}}}，保留 14 天。 */
function ai_cache_stats_path(): string { return ai_cache_dir() . '/stats.json'; }
function ai_cache_stats_lock() {
    $f = fopen(ai_cache_dir() . '/stats.lock', 'c');
    return $f ?: null;
}
function ai_cache_note(string $key, string $kind): void {
    $lock = ai_cache_stats_lock();
    if (!$lock) return;
    try {
        if (!flock($lock, LOCK_EX)) return;
        $p = ai_cache_stats_path();
        $all = [];
        if (is_file($p)) { $j = json_decode((string)@file_get_contents($p), true); if (is_array($j)) $all = $j; }
        $day = date('Y-m-d');
        $act = ai_cache_action($key);
        if (!isset($all['days'][$day][$act])) $all['days'][$day][$act] = ['hit' => 0, 'miss' => 0];
        $all['days'][$day][$act][$kind] = (int)($all['days'][$day][$act][$kind] ?? 0) + 1;
        /* 只留 14 天，避免临时目录无限长胖 */
        if (count($all['days']) > 14) {
            ksort($all['days']);
            $all['days'] = array_slice($all['days'], -14, null, true);
        }
        @file_put_contents($p, json_encode($all, JSON_UNESCAPED_UNICODE), LOCK_EX);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function ai_cache_get(string $key): ?array {
    $f = ai_cache_path($key);
    if (!is_file($f)) { ai_cache_note($key, 'miss'); return null; }
    $age = time() - (int)@filemtime($f);
    if ($age > ai_cache_ttl()) { @unlink($f); ai_cache_note($key, 'miss'); return null; }
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j)) { @unlink($f); ai_cache_note($key, 'miss'); return null; }
    ai_cache_note($key, 'hit');
    $j['_cached'] = true;
    $j['_cache_age'] = max(0, $age);
    return $j;
}

function ai_cache_set(string $key, array $data): void {
    /* 落盘前摘掉运行时标记：这两个字段描述的是「这一次请求」，不该固化进缓存 */
    unset($data['_cached'], $data['_cache_age']);
    $f = ai_cache_path($key);
    $tmp = $f . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) === false) return;
    @rename($tmp, $f); /* 原子替换：并发读不会读到半截 JSON */
}

/* ---------- 统计读取 ---------- */
function ai_cache_stats(int $days = 7): array {
    $p = ai_cache_stats_path();
    $all = [];
    if (is_file($p)) { $j = json_decode((string)@file_get_contents($p), true); if (is_array($j)) $all = $j; }
    $from = date('Y-m-d', strtotime('-' . max(0, $days - 1) . ' days'));
    $byAction = []; $byDay = []; $hit = 0; $miss = 0;
    foreach (($all['days'] ?? []) as $day => $acts) {
        if ($day < $from) continue;
        $dh = 0; $dm = 0;
        foreach ((array)$acts as $act => $c) {
            $h = (int)($c['hit'] ?? 0); $m = (int)($c['miss'] ?? 0);
            $dh += $h; $dm += $m;
            if (!isset($byAction[$act])) $byAction[$act] = ['hit' => 0, 'miss' => 0];
            $byAction[$act]['hit'] += $h; $byAction[$act]['miss'] += $m;
        }
        $byDay[$day] = ['hit' => $dh, 'miss' => $dm];
        $hit += $dh; $miss += $dm;
    }
    ksort($byDay);
    ksort($byAction);
    /* 缓存条目现状：条数、最老一条的年龄（用于判断是否长期无人复用） */
    $entries = 0; $oldest = 0; $stale = 0;
    foreach ((array)glob(ai_cache_dir() . '/*.json') as $f) {
        if (basename($f) === 'stats.json') continue;
        $entries++;
        $age = time() - (int)@filemtime($f);
        if ($age > $oldest) $oldest = $age;
        if ($age > ai_cache_ttl()) $stale++;
    }
    $total = $hit + $miss;
    return [
        'ok' => true,
        'days' => max(1, $days),
        'from' => $from,
        'to' => date('Y-m-d'),
        'hit' => $hit, 'miss' => $miss, 'total' => $total,
        'hit_rate' => $total > 0 ? round($hit / $total * 100, 1) : 0.0,
        'by_action' => $byAction,
        'by_day' => $byDay,
        'entries' => $entries, 'stale_entries' => $stale, 'oldest_age' => $oldest,
        'ttl' => ai_cache_ttl(),
        'dir' => ai_cache_dir(),
        'writable' => is_writable(ai_cache_dir()),
    ];
}

function ai_cache_purge(): int {
    $n = 0;
    foreach ((array)glob(ai_cache_dir() . '/*.json') as $f) {
        if (basename($f) === 'stats.json') continue;
        if (@unlink($f)) $n++;
    }
    return $n;
}
