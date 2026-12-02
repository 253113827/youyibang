<?php
/**
 * OFD-H 病历版式文档生成
 *
 * 依据：GB/T 48666-2026《电子病历版式文档技术要求》（行业简称 OFD-H，2027-04-01 实施）
 *       底层格式 GB/T 33190-2016《电子文件存储与交换格式 版式文档》（OFD）
 *
 * 本实现范围：
 *   - 单文档 OFD 容器（zip），包内目录结构与文件命名按规范组织
 *   - 病历版式内容（人读）：标题、患者信息、主诉、现病史、体格检查、诊断、处方、牙位、签名区
 *   - 机读信息：结构化病历数据以 XML 附件形式随包分发（Attachments/emr_data.xml）
 *   - 文档类型标识 OFD-H（DocInfo/CustomDatas 标注，DocType 保持 OFD 以保证阅读器兼容）
 *   - 国密签名：内容文件 SM3 摘要 + SM2 签名，随包带 Signatures.xml 索引与
 *     Signatures/Signature_0.xml（口径见 lib/ofd_sign.php）
 *
 * 未实现（预留）：
 *   - 字体嵌入：当前引用系统字体（SimSun/SimHei），未做 TTF 子集嵌入
 *   - 签章（印章图形）：只做了签名，没有把印章图片盖进版面（Seal 位未占）
 *   - 线性化与数据压缩组织方式未做特殊处理（走普通 zip deflate）
 */

/** XML 文本转义 */
function ofd_esc(string $s): string {
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** 生成 OFD.xml（主入口） */
function ofd_entry_xml(string $docId, string $creator, string $title): string {
    $now = date('Y-m-d');
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:OFD xmlns:ofd="http://www.ofdspec.org/2016" DocType="OFD" Version="1.0">'
        . '<ofd:DocBody>'
        . '<ofd:DocInfo>'
        . '<ofd:DocID>' . ofd_esc($docId) . '</ofd:DocID>'
        . '<ofd:Creator>' . ofd_esc($creator) . '</ofd:Creator>'
        . '<ofd:CreatorVersion>youyibang-1.0</ofd:CreatorVersion>'
        . '<ofd:CreationDate>' . $now . '</ofd:CreationDate>'
        . '<ofd:ModDate>' . $now . '</ofd:ModDate>'
        . '<ofd:CustomDatas>'
        /* OFD-H 类型标识：DocType 保持 OFD 以兼容既有阅读器，类型在自定义数据中声明 */
        . '<ofd:CustomData Name="DocType">OFD-H</ofd:CustomData>'
        . '<ofd:CustomData Name="DocTitle">' . ofd_esc($title) . '</ofd:CustomData>'
        . '<ofd:CustomData Name="Standard">GB/T 48666-2026</ofd:CustomData>'
        . '</ofd:CustomDatas>'
        . '</ofd:DocInfo>'
        . '<ofd:DocRoot>Doc_0/Document.xml</ofd:DocRoot>'
        . '</ofd:DocBody>'
        . '</ofd:OFD>';
}

/** 生成 Document.xml（文档结构 + 附件登记） */
function ofd_document_xml(int $pageCount): string {
    $pages = '';
    for ($i = 0; $i < $pageCount; $i++) {
        $pages .= '<ofd:Page ID="' . ($i + 1) . '" BaseLoc="Pages/Page_' . $i . '/Content.xml"/>';
    }
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:Document xmlns:ofd="http://www.ofdspec.org/2016">'
        . '<ofd:CommonData>'
        . '<ofd:PageArea><ofd:PhysicalBox>0 0 210 297</ofd:PhysicalBox></ofd:PageArea>'
        . '<ofd:PublicRes>PublicRes.xml</ofd:PublicRes>'
        . '<ofd:DocumentRes>DocumentRes.xml</ofd:DocumentRes>'
        . '</ofd:CommonData>'
        . '<ofd:Pages>' . $pages . '</ofd:Pages>'
        /* 机读信息：结构化病历数据作为附件，供机器解析（标准要求兼顾人读与机读） */
        . '<ofd:Attachments>'
        . '<ofd:Attachment ID="1" Name="emr_data.xml" FileLoc="Attachments/emr_data.xml"/>'
        . '</ofd:Attachments>'
        . '</ofd:Document>';
}

/** 生成 PublicRes.xml（字体资源；引用系统字体，未嵌入字形） */
function ofd_publicres_xml(): string {
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:Res xmlns:ofd="http://www.ofdspec.org/2016">'
        . '<ofd:Fonts>'
        . '<ofd:Font ID="1" FontName="SimSun" FamilyName="宋体" Charset="unicode"/>'
        . '<ofd:Font ID="2" FontName="SimHei" FamilyName="黑体" Charset="unicode"/>'
        . '</ofd:Fonts>'
        . '</ofd:Res>';
}

/** 生成 DocumentRes.xml（文档级资源，当前无图片，留空结构） */
function ofd_documentres_xml(): string {
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:Res xmlns:ofd="http://www.ofdspec.org/2016"/>';
}

/** 生成单页 Content.xml（页面内容流）；ID 须在文档内唯一，故按页号分段编号 */
function ofd_content_xml(array $lines, int $pageIndex = 0): string {
    $objs = '';
    $id = 0;
    $base = $pageIndex * 1000;
    foreach ($lines as $ln) {
        $id++;
        $text = (string)($ln['text'] ?? '');
        if ($text === '') continue;
        $size = (float)($ln['size'] ?? 4);
        $x = (float)($ln['x'] ?? 20);
        $y = (float)($ln['y'] ?? 20);
        $w = (float)($ln['w'] ?? 170);
        $h = $size * 1.5;
        $font = !empty($ln['bold']) ? 2 : 1;
        $objs .= '<ofd:TextObject ID="' . ($base + $id) . '" Boundary="' . $x . ' ' . $y . ' ' . $w . ' ' . $h . '"'
            . ' Font="' . $font . '" Size="' . $size . '">'
            . '<ofd:TextCode X="0" Y="' . ($size * 1.15) . '">' . ofd_esc($text) . '</ofd:TextCode>'
            . '</ofd:TextObject>';
    }
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:Page xmlns:ofd="http://www.ofdspec.org/2016">'
        . '<ofd:Area><ofd:PhysicalBox>0 0 210 297</ofd:PhysicalBox></ofd:Area>'
        . '<ofd:Content>' . $objs . '</ofd:Content>'
        . '</ofd:Page>';
}

/** 生成 Page.xml（页面区域定义） */
function ofd_page_xml(): string {
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ofd:Page xmlns:ofd="http://www.ofdspec.org/2016">'
        . '<ofd:Area><ofd:PhysicalBox>0 0 210 297</ofd:PhysicalBox></ofd:Area>'
        . '<ofd:Content>Content.xml</ofd:Content>'
        . '</ofd:Page>';
}

/** 机读信息附件：结构化病历数据 */
function ofd_emr_data_xml(array $data): string {
    $x = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<EmrData xmlns="urn:youyibang:emr:1.0" Standard="GB/T 48666-2026">';
    foreach ($data as $k => $v) {
        $x .= '<Field Name="' . ofd_esc((string)$k) . '">' . ofd_esc((string)$v) . '</Field>';
    }
    return $x . '</EmrData>';
}

/**
 * 把行序列按页容量切分（A4 210×297，上下边距 20，行高按字号浮动）
 * 返回 [[lines...], [lines...]]，每页行集自带绝对坐标
 */
function ofd_paginate(array $lines): array {
    $pages = [];
    $cur = [];
    $y = 20.0;
    $bottom = 277.0;
    foreach ($lines as $ln) {
        $size = (float)($ln['size'] ?? 4);
        /* 行距取 1.7 倍字号：低于 1.5 倍相邻文字对象会互相压叠，高于 2 倍版面松散 */
        $h = $size * 1.4 + 1.2;
        /* 换页前留出页脚空间 */
        if ($y + $h > $bottom - 10) {
            $pages[] = $cur; $cur = []; $y = 20.0;
        }
        $ln['y'] = $y;
        $cur[] = $ln;
        $y += $h;
    }
    if ($cur) $pages[] = $cur;
    if (!$pages) $pages = [[]];
    return $pages;
}

/**
 * 生成 OFD-H 文件
 * @param array $lines 版式行 [['text'=>..,'size'=>..,'bold'=>..], ...]
 * @param array $meta  文档元信息 ['doc_id','creator','title']
 * @param array $machine 机读字段 [名=>值]
 * @param string $outPath 输出 .ofd 路径
 * @return array ['ok'=>bool,'path'=>string,'pages'=>int,'error'=>string]
 */
function ofd_build(array $lines, array $meta, array $machine, string $outPath): array {
    if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => 'zip 扩展不可用'];
    require_once __DIR__ . '/ofd_sign.php';
    $pages = ofd_paginate($lines);
    /* 先把包内文件收进一个数组再签名：签名要覆盖这些文件的摘要，边写边签拿不到内容 */
    $files = [];
    $files['OFD.xml'] = ofd_entry_xml($meta['doc_id'] ?? '', $meta['creator'] ?? '', $meta['title'] ?? '');
    $files['Doc_0/Document.xml'] = ofd_document_xml(count($pages));
    $files['Doc_0/PublicRes.xml'] = ofd_publicres_xml();
    $files['Doc_0/DocumentRes.xml'] = ofd_documentres_xml();
    foreach ($pages as $i => $pl) {
        $files['Doc_0/Pages/Page_' . $i . '/Content.xml'] = ofd_content_xml($pl, $i);
        $files['Doc_0/Pages/Page_' . $i . '/Page.xml'] = ofd_page_xml();
    }
    $files['Doc_0/Attachments/emr_data.xml'] = ofd_emr_data_xml($machine);

    /* 国密签名（SM2-SM3）：内容文件摘要 + SM2 签名，签名失败整份导出失败——
       宁可让人看到"没签成"，也不要交出"看起来签了、其实没签"的文件 */
    $sig = ofd_sign_files($files, (string)($meta['doc_id'] ?? ''));
    if (!$sig['ok']) return ['ok' => false, 'error' => $sig['error']];
    $files['Signatures.xml'] = ofd_signatures_index_xml($sig);
    $files['Signatures/Signature_0.xml'] = ofd_signature_xml($sig);

    @unlink($outPath);
    $zip = new ZipArchive();
    if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'error' => '无法创建文件'];
    }
    foreach ($files as $name => $content) $zip->addFromString($name, $content);
    $ok = $zip->close();
    if (!$ok) return ['ok' => false, 'error' => '写入失败'];
    return ['ok' => true, 'path' => $outPath, 'pages' => count($pages),
            'signed' => true, 'sign_files' => count($sig['refs']), 'sign_at' => $sig['at'],
            'sign_pub' => $sig['pub'], 'error' => ''];
}

/** 按宽度切分文本：必须先按换行符分段，再逐段按字数切——TextCode 内的换行符
 *  在部分阅读器中不产生换行，整段塞进一个文字对象会挤压重叠 */
function ofd_wrap(string $text, float $size, float $width): array {
    $max = max(1, (int)floor($width / $size));
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $para) {
        $len = mb_strlen($para, 'UTF-8');
        if ($len === 0) { $out[] = ''; continue; }
        for ($i = 0; $i < $len; $i += $max) $out[] = mb_substr($para, $i, $max, 'UTF-8');
    }
    return $out ?: [''];
}
