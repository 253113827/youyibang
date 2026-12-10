<?php
/* 安全管理制度 · 可打印排版页
 *
 * 为什么要有这一页：docs/security-policy.md 是制度原文，但 md 直接用浏览器打开是
 * 纯文本，打印出来没有章节编号、没有页眉页脚、没有盖章位——而等保测评要的是
 * 「机构盖章签发的纸质件」。这一页把它排成 A4 可打印版：封面、目录、章节编号、
 * 页脚页码、末尾签发盖章栏，浏览器 Ctrl+P 即可出 PDF。
 *
 * 零依赖：服务器上没有 wkhtmltopdf/pandoc/libreoffice/chromium，所以不用外部工具，
 * 只用 PHP 把 md 解析成 HTML + 一段 @page CSS。PDF 由浏览器打印产生，不在这里生成。
 *
 * 口径：制度原文是唯一来源（docs/security-policy.md），本页只做排版，不改一个字。
 * 改了 md 就重新打开本页打印——不在本页里另存一份制度文本（两份必然漂移）。
 */
require_once __DIR__ . '/config.php';
need_login();

$MD = __DIR__ . '/docs/security-policy.md';
if (!is_file($MD)) {
    http_response_code(500);
    echo '缺 docs/security-policy.md';
    exit;
}
$src = (string)file_get_contents($MD);

/* ---- 极简 markdown → HTML（够用即可，不做通用解析器） ---- */
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

/* 行内：**粗体**、`代码`、[文字](链接) —— 先转义再替换，避免注入 */
function inline(string $s): string {
    $s = h($s);
    $s = preg_replace('/\*\*(.+?)\*\*/s', '<b>$1</b>', $s);
    $s = preg_replace('/`([^`]+)`/s', '<code>$1</code>', $s);
    $s = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/s', '<a href="$2">$1</a>', $s);
    return $s;
}

$lines = preg_split('/\r\n|\r|\n/', $src);
$out = [];
$i = 0;
$n = count($lines);
$toc = [];
$inCode = false; $codeBuf = [];
$listOpen = '';      /* 'ul' | 'ol' | '' */
$tableBuf = [];

$closeList = function () use (&$out, &$listOpen) {
    if ($listOpen !== '') { $out[] = '</' . $listOpen . '>'; $listOpen = ''; }
};
$flushTable = function () use (&$out, &$tableBuf) {
    if (!$tableBuf) return;
    $rows = $tableBuf; $tableBuf = [];
    $html = '<table>';
    $first = true;
    foreach ($rows as $r) {
        /* 分隔行 |---|---| 跳过 */
        if (preg_match('/^\|[\s:\-|]+\|$/', $r)) continue;
        $cells = array_map('trim', explode('|', trim($r, '|')));
        if ($first) {
            $html .= '<thead><tr>';
            foreach ($cells as $c) $html .= '<th>' . inline($c) . '</th>';
            $html .= '</tr></thead><tbody>';
            $first = false;
        } else {
            $html .= '<tr>';
            foreach ($cells as $c) $html .= '<td>' . inline($c) . '</td>';
            $html .= '</tr>';
        }
    }
    $html .= '</tbody></table>';
    $out[] = $html;
};

for ($i = 0; $i < $n; $i++) {
    $ln = $lines[$i];

    /* 代码块 ``` */
    if (preg_match('/^```/', $ln)) {
        if (!$inCode) {
            $closeList(); $flushTable();
            $inCode = true; $codeBuf = [];
        } else {
            $inCode = false;
            $out[] = '<pre><code>' . h(implode("\n", $codeBuf)) . '</code></pre>';
        }
        continue;
    }
    if ($inCode) { $codeBuf[] = $ln; continue; }

    /* 表格行 */
    if (preg_match('/^\s*\|/', $ln)) { $closeList(); $tableBuf[] = trim($ln); continue; }
    $flushTable();

    /* 标题 */
    if (preg_match('/^(#{1,4})\s+(.*)$/', $ln, $m)) {
        $closeList();
        $lv = strlen($m[1]);
        $txt = $m[2];
        if ($lv === 1) {
            $out[] = '<h1>' . inline($txt) . '</h1>';
        } elseif ($lv === 2) {
            $id = 'c' . count($toc);
            $toc[] = ['id' => $id, 't' => $txt];
            $out[] = '<h2 id="' . $id . '">' . inline($txt) . '</h2>';
        } else {
            $out[] = '<h' . $lv . '>' . inline($txt) . '</h' . $lv . '>';
        }
        continue;
    }

    /* 列表 */
    if (preg_match('/^\s*(\d+)\.\s+(.*)$/', $ln, $m)) {
        if ($listOpen !== 'ol') { $closeList(); $out[] = '<ol>'; $listOpen = 'ol'; }
        $out[] = '<li>' . inline($m[2]) . '</li>';
        continue;
    }
    if (preg_match('/^\s*[-*]\s+(.*)$/', $ln, $m)) {
        if ($listOpen !== 'ul') { $closeList(); $out[] = '<ul>'; $listOpen = 'ul'; }
        $out[] = '<li>' . inline($m[1]) . '</li>';
        continue;
    }

    /* 空行 */
    if (trim($ln) === '') { $closeList(); continue; }

    /* 分隔线 --- / *** / ___：原文用它分段，排成一条横线（不排成"--"这种残留） */
    if (preg_match('/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/', $ln)) { $closeList(); $flushTable(); $out[] = '<hr>'; continue; }

    /* 引用 */
    if (preg_match('/^>\s*(.*)$/', $ln, $m)) { $closeList(); $out[] = '<blockquote>' . inline($m[1]) . '</blockquote>'; continue; }

    /* 段落（连续非空行合并） */
    $buf = [$ln];
    while ($i + 1 < $n) {
        $nx = $lines[$i + 1];
        if (trim($nx) === '' || preg_match('/^(#{1,4})\s|^\s*\||^\s*(\d+)\.\s|^\s*[-*]\s|^>|^```/', $nx)) break;
        $buf[] = $nx; $i++;
    }
    $closeList();
    $out[] = '<p>' . inline(implode(' ', $buf)) . '</p>';
}
$closeList(); $flushTable();
if ($inCode && $codeBuf) $out[] = '<pre><code>' . h(implode("\n", $codeBuf)) . '</code></pre>';

/* 章标题去掉"一、二、"里的编号重复：md 里已经是"一、安全管理制度（总纲）"，
 * 目录直接用它，不再另编一套号（两套编号必然对不上）。 */
$org = '福俭堂国医馆';
$today = date('Y-m-d');
/* 打印快照：仓库里留一份 PDF，是"某天打印出来的那一版"——机构直接拿去盖章用。
 * 它是快照不是原文：md 改了要重打，两者不一致时以 md 为准（这里不拿 PDF 当依据）。 */
$snap = __DIR__ . '/docs/security-policy.pdf';
/* 页码映射：只有"与当前 md 同哈希"时才用。md 改了而没重跑脚本 → 页码空着，
 * 让人知道该重打，而不是拿旧页码糊弄。 */
$mapFile = __DIR__ . '/docs/security-policy.pages.json';
$pmap = [];
if (is_file($mapFile)) {
    $m = json_decode((string)file_get_contents($mapFile), true);
    if (is_array($m) && (string)($m['md_sha256'] ?? '') === hash('sha256', $src) && !empty($m['pages'])) {
        $pmap = (array)$m['pages'];
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>安全管理制度 · <?= h($org) ?></title>
<style>
/* A4 打印排版。页码用 CSS 计数器在浏览器打印时生成——服务器没有 PDF 工具，
 * PDF 由浏览器"打印/另存为 PDF"产生，所以这里只管把纸面排版做对。 */
@page {
    size: A4;
    margin: 18mm 16mm 20mm 16mm;
}
* { box-sizing: border-box; }
body {
    margin: 0 auto; padding: 0;
    font-family: "Songti SC", "SimSun", "Noto Serif CJK SC", serif;
    font-size: 10.5pt; line-height: 1.75; color: #111;
    background: #fff; max-width: 190mm;
}
.sheet { padding: 0 4mm; }
/* 屏上就用打印页宽（A4 210mm 减去左右各 16mm 页边 = 178mm），否则量算出来的
 * 页数与真打印对不上——量算的前提是"屏上看到的换行位置就是纸上的换行位置"。 */
.sheet { width: 178mm; margin: 0 auto; padding: 0; }
h1 { font-family: "Heiti SC", "SimHei", sans-serif; font-size: 20pt; text-align: center; margin: 0 0 6mm; }
h2 {
    font-family: "Heiti SC", "SimHei", sans-serif; font-size: 14pt; margin: 10mm 0 3mm;
    padding-bottom: 1.5mm; border-bottom: 0.6pt solid #333;
    page-break-after: avoid;
}
h3 { font-family: "Heiti SC", "SimHei", sans-serif; font-size: 11.5pt; margin: 5mm 0 2mm; page-break-after: avoid; }
h4 { font-size: 11pt; margin: 4mm 0 1.5mm; }
p { margin: 0 0 2.5mm; text-align: justify; }
ul, ol { margin: 0 0 2.5mm; padding-left: 7mm; }
li { margin-bottom: 1.2mm; }
table { width: 100%; border-collapse: collapse; margin: 2mm 0 4mm; font-size: 9pt; page-break-inside: avoid; }
th, td { border: 0.5pt solid #666; padding: 1.2mm 1.8mm; text-align: left; vertical-align: top; }
th { background: #f0f0f0; font-family: "Heiti SC", "SimHei", sans-serif; }
code { font-family: ui-monospace, Menlo, monospace; font-size: 9pt; background: #f4f4f4; padding: 0 0.6mm; }
pre { background: #f6f6f6; border: 0.5pt solid #ccc; padding: 2mm 2.5mm; overflow: visible;
      page-break-inside: avoid; margin: 2mm 0 3mm; }
pre code { background: none; font-size: 8.5pt; line-height: 1.5; white-space: pre-wrap; word-break: break-all; }
blockquote { margin: 2mm 0 2mm 4mm; padding-left: 3mm; border-left: 2pt solid #999; color: #444; }
hr { border: none; border-top: 0.6pt solid #999; margin: 4mm 0; }
a { color: #111; text-decoration: none; }

/* 封面 */
.cover { text-align: center; padding: 40mm 0 0; page-break-after: always; }
.cover .t1 { font-family: "Heiti SC", "SimHei", sans-serif; font-size: 30pt; letter-spacing: 4pt; margin-bottom: 6mm; }
.cover .t2 { font-size: 13pt; color: #444; margin-bottom: 22mm; }
.cover .meta { font-size: 11pt; line-height: 2.2; }
.cover .meta b { font-weight: normal; display: inline-block; width: 22mm; text-align: right; margin-right: 3mm; color: #666; }

/* 目录。页码不是 CSS 生成的：Chrome 至今不支持 target-counter()（实测写了也不出数），
 * 所以页码来自"打印件回读"（scripts/policy_pages.py：先打印一遍读实际页，再回填终稿）。
 * 只认与当前 md 同哈希的映射：md 一改，映射作废，宁可不出页码也不出过期页码。 */
.toc { page-break-after: always; }
.toc h2 { border: none; text-align: center; font-size: 16pt; margin-bottom: 6mm; }
.toc ol { list-style: none; padding-left: 0; font-size: 11pt; line-height: 2.1; }
.toc li { display: flex; align-items: baseline; border-bottom: 0.4pt dotted #bbb; }
.toc li .tt { flex: 0 1 auto; }
.toc li .tp { flex: 0 0 auto; margin-left: auto; padding-left: 4mm; font-variant-numeric: tabular-nums; }

/* 签发盖章栏 */
.sign { margin-top: 14mm; page-break-inside: avoid; }
.sign table { width: 100%; font-size: 11pt; }
.sign td { padding: 5mm 3mm; }
.sign .lbl { width: 26mm; background: #f7f7f7; font-family: "Heiti SC", "SimHei", sans-serif; }
.sign .blank { color: #888; }

/* 屏幕上的工具条（打印时隐藏） */
.bar {
    position: sticky; top: 0; z-index: 9; background: #f7f9fb; border-bottom: 1px solid #dde;
    padding: 8px 12px; display: flex; gap: 10px; align-items: center; font-family: sans-serif; font-size: 12px;
}
.bar button { padding: 4px 12px; border: 1px solid #bbb; background: #fff; border-radius: 4px; cursor: pointer; font-size: 12px; }
.bar span { color: #666; }
@media print {
    .bar { display: none; }
    .sheet { padding: 0; }
    body { max-width: none; }
    /* 页码：CSS 计数器，Chrome 打印时输出到页脚 */
    @page { @bottom-center { content: "第 " counter(page) " 页 / 共 " counter(pages) " 页"; } }
}
</style>
</head>
<body>
<div class="bar">
    <button onclick="window.print()">打印 / 另存为 PDF</button>
    <?php if (is_file($snap)): ?>
    <a href="docs/security-policy.pdf?v=<?= h(date('Ymd', (int)filemtime($snap))) ?>" target="_blank">下载打印快照（<?= h(date('Y-m-d', (int)filemtime($snap))) ?> 打印）</a>
    <?php endif; ?>
    <span>制度原文：docs/security-policy.md（本页只排版，不改内容）　版本日期 <?= h($today) ?></span>
    <?php if ($pmap): ?>
    <span>目录页码：已按打印件回读核对</span>
    <?php else: ?>
    <span style="color:#b45309">目录页码：未生成（改过 md 后跑一次 scripts/policy_pages.py 再打印）</span>
    <?php endif; ?>
</div>

<div class="sheet">
    <div class="cover">
        <div class="t1">安全管理制度</div>
        <div class="t2">（等保 2.0 二级技术要求配套）</div>
        <div class="meta">
            <div><b>机构</b><?= h($org) ?></div>
            <div><b>系统</b>有医帮门诊系统</div>
            <div><b>版本</b>V1.0</div>
            <div><b>日期</b><?= h($today) ?></div>
        </div>
    </div>

    <div class="toc">
        <h2>目　录</h2>
        <ol>
            <?php foreach ($toc as $t): ?>
            <li><span class="tt"><?= h($t['t']) ?></span><span class="tp"><?= isset($pmap[$t['id']]) ? (int)$pmap[$t['id']] : '' ?></span></li>
            <?php endforeach; ?>
        </ol>
    </div>

    <?php foreach ($out as $html) echo $html, "\n"; ?>

    <div class="sign">
        <h2>签发与盖章</h2>
        <p>本制度经机构负责人审定，自签发之日起施行；修订时重新签发并留存旧版。</p>
        <table>
            <tr><td class="lbl">编制</td><td class="blank">签名：　　　　　　　　日期：</td><td class="lbl">审定</td><td class="blank">签名：　　　　　　　　日期：</td></tr>
            <tr><td class="lbl">签发</td><td class="blank">签名：　　　　　　　　日期：</td><td class="lbl">版本</td><td class="blank">V1.0</td></tr>
            <tr><td class="lbl">机构盖章</td><td colspan="3" style="height:26mm" class="blank">（此处加盖机构公章）</td></tr>
        </table>
    </div>
</div>

</body>
</html>
