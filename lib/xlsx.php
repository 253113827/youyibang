<?php
/* 有医帮 · 轻量表格解析（不依赖 Composer / PhpSpreadsheet）
 * 支持 .xlsx（ZipArchive + SimpleXML）与 .csv（自动 BOM/GBK 处理）
 * 用法：XlsxReader::rows($path) 返回 [[列号=>值], ...]（含表头行）
 */

class XlsxReader
{
    /** @var string[] */
    private static $shared = [];

    public static function rows(string $path, int $maxRows = 50000): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'csv' || $ext === 'txt') return self::csv($path, $maxRows);
        return self::xlsx($path, $maxRows);
    }

    /* ---------------- CSV ---------------- */
    private static function csv(string $path, int $maxRows): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) throw new RuntimeException('无法读取文件');
        /* BOM */
        if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
        /* 非 UTF-8 时按 GBK/GB18030 转码 */
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $conv = @mb_convert_encoding($raw, 'UTF-8', 'GB18030');
            if ($conv !== false) $raw = $conv;
        }
        $tmp = tmpfile();
        fwrite($tmp, $raw);
        rewind($tmp);
        $out = [];
        $n = 0;
        while (($r = fgetcsv($tmp)) !== false) {
            if ($n++ >= $maxRows) break;
            $out[] = $r;
        }
        fclose($tmp);
        return $out;
    }

    /* ---------------- XLSX ---------------- */
    private static function xlsx(string $path, int $maxRows): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new RuntimeException('不是有效的 xlsx 文件');

        /* 共享字符串表 */
        self::$shared = [];
        $ss = $zip->getFromName('xl/sharedStrings.xml');
        if ($ss !== false && $ss !== '') {
            $xml = @simplexml_load_string($ss);
            if ($xml) {
                foreach ($xml->si as $si) {
                    $txt = '';
                    if (isset($si->t)) $txt = (string)$si->t;
                    elseif (isset($si->r)) { foreach ($si->r as $run) { if (isset($run->t)) $txt .= (string)$run->t; } }
                    self::$shared[] = $txt;
                }
            }
        }

        /* 定位第一个工作表 */
        $sheetPath = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) { $sheetPath = $name; break; }
        }
        if (!$sheetPath) { $zip->close(); throw new RuntimeException('xlsx 内未找到工作表'); }

        $xmlStr = $zip->getFromName($sheetPath);
        $zip->close();
        if ($xmlStr === false) throw new RuntimeException('工作表读取失败');

        $out = [];
        $n = 0;
        /* 大文件用 XMLReader 流式解析，避免一次性构建对象树 */
        $r = new XMLReader();
        if (!$r->XML($xmlStr)) throw new RuntimeException('工作表 XML 解析失败');
        while ($r->read()) {
            if ($r->nodeType !== XMLReader::ELEMENT || $r->name !== 'row') continue;
            if ($n++ >= $maxRows) break;
            $rowXml = $r->readOuterXML();
            $out[] = self::parseRow($rowXml);
        }
        $r->close();
        return $out;
    }

    /** 解析单个 <row> 片段为 [列序号=>值] */
    private static function parseRow(string $rowXml): array
    {
        $cells = [];
        $xml = @simplexml_load_string($rowXml);
        if (!$xml) return $cells;
        foreach ($xml->c as $c) {
            $ref = (string)$c['r'];
            $col = self::colIndex($ref);
            if ($col < 0) continue;
            $type = (string)$c['t'];
            $val = '';
            if ($type === 'inlineStr') {
                if (isset($c->is->t)) $val = (string)$c->is->t;
                elseif (isset($c->is->r)) { foreach ($c->is->r as $run) { if (isset($run->t)) $val .= (string)$run->t; } }
            } else {
                $v = isset($c->v) ? (string)$c->v : '';
                if ($type === 's') {
                    $idx = (int)$v;
                    $val = self::$shared[$idx] ?? '';
                } elseif ($type === 'b') {
                    $val = $v === '1' ? 'TRUE' : 'FALSE';
                } else {
                    $val = $v;
                }
            }
            $cells[$col] = $val;
        }
        return $cells;
    }

    /** A1 / AB12 → 0 基列号 */
    private static function colIndex(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)/', strtoupper($ref), $m)) return -1;
        $s = $m[1]; $n = 0;
        for ($i = 0; $i < strlen($s); $i++) $n = $n * 26 + (ord($s[$i]) - 64);
        return $n - 1;
    }

    /** Excel 日期序列号 → 'Y-m-d'（1900 日期系统） */
    public static function serialToDate($serial): ?string
    {
        $serial = (float)$serial;
        if ($serial <= 0 || $serial > 90000) return null;
        $days = (int)floor($serial);
        $unix = ($days - 25569) * 86400;
        return gmdate('Y-m-d', $unix);
    }
}
