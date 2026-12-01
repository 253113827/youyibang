<?php
/* 有医帮 - 处方明细（prescriptions.items）库内加密（存储保密性的第四段）
 *
 * 为什么轮到它：病历正文、病历六列自由文本、病历结构化五列、手机号都加密了，剩下最明摆着的
 * 患者数据是处方明细——"开了什么药"本身就泄露病情（抗抑郁药、抗病毒药、降糖药、避孕药），
 * 拿到库的人不用看病历，看一张处方就知道这个人大概怎么了。处方明细是"这一次给这个人开了
 * 什么"，和病历是同一件事的两面。
 *
 * 口径（写进 docs/architecture.md 第四十八章）：
 *   1) 加密范围只有 `prescriptions.items` 一列。剂量列 doses、金额列 total 保持明文——
 *      total 要参与 SUM 汇总（工作汇总、日报、收费统计），加密会让 SQL 聚合失效，
 *      而金额本身不泄露病情；doses 是整数，同理。
 *   2) 处方模板表 `rx_templates.items` **不加密**：那是医生自己的常用方，不是患者数据。
 *      `member_packages.items` 是卡项说明文本，也不是患者数据。三张表同名列不同义，
 *      所以解密按"带 enc:v1: 前缀才解"判断，明文原样返回——同名不同义的列不会被误伤。
 *   3) 读侧放在取数层单点（lib/fetch_decrypt.php）：`items` 有二十余处读点（收费构造、
 *      发药单、煎药单、打印件、OFD 导出、患者端、模板套用、历史处方、修复脚本……），
 *      逐个加解密的失败模式是"漏一处就把密文流给用户"——漏了不报错，只表现为
 *      "这张处方是空的"或"金额算成 0"。放取数层，覆盖按构造保证。
 *   4) 写侧必须显式加密：取数层"顺手"解密，谁把取出的明文直接写回去，库里就留一条明文。
 *      处方只有一个写点（save_opd 的 INSERT），过 rx_items_enc()。
 *
 * 与结构化列（第四十七章）同一类前提：`items` 建表是 MySQL `json` 类型，`json` 列校验内容
 * 合法性，而密文 `enc:v1:…` 是裸串、不是合法 JSON，直接写会报 Invalid JSON text。
 * 所以加密的前提是先把列类型换成 text（迁移脚本做）。加密不是改值，是换类型。
 */

require_once __DIR__ . '/crypt.php';

/* 解不开时的占位：必须是**能解码的 JSON 数组**，不能是裸占位串。
 * 裸串会让下游 json_decode 失败、`?: []` 把"解不开"当成"这张处方没药"——静默变空。
 * 给一条看得见的假药行（金额 0），收费不会多算，打印件上能看出"这里解不开"。 */
function rx_items_fallback(): string {
    return '[{"name":"［密文无法解密］","qty":0,"price":0}]';
}

/* 写侧：合法 JSON 数组规范化后加密；空值/非法 JSON 给 NULL（不写坏列，与原先"没开药"一致）。
 * 已加密的原样返回，保证回填脚本反复跑幂等。 */
function rx_items_enc(?string $raw): ?string {
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    if (crypt_is_enc($raw)) return $raw;
    $dec = json_decode($raw, true);
    if (!is_array($dec)) return null;
    $norm = json_encode($dec, JSON_UNESCAPED_UNICODE);
    if ($norm === false) return null;
    return crypt_enc($norm);
}

/* 读侧：解密 → 明文 JSON 串（不是数组）。下游二十余处都是 `json_decode($r['items'], true)`
 * 消费，返回串它们一行都不用改；返回数组则每处都要改，漏一处就是"处方静默变空"。
 * 解不开给 rx_items_fallback()，理由见上。 */
function rx_items_dec(?string $stored): ?string {
    if ($stored === null) return null;
    $stored = (string)$stored;
    if ($stored === '') return $stored;
    if (!crypt_is_enc($stored)) return $stored; /* 存量明文与模板表明文照旧 */
    $p = crypt_dec($stored);
    if ($p === null) return rx_items_fallback();
    return $p;
}

/* SQL 侧判「这张处方确实有药」的片段。
 *
 * 为什么需要它：加密前代码里写的是 `JSON_LENGTH(rx.items)>0`。items 换成密文列之后，
 * 密文 `enc:v1:…` 不是合法 JSON，JSON_LENGTH() 对它返回 NULL，于是 `IS NOT NULL AND
 * JSON_LENGTH(...)>0` 整体变 NULL——**有药的处方被判成没药**。这种坏法不报错：
 * 代煎候选单直接空白，开代煎单接口回「该就诊没有饮片处方」，用户以为是数据丢了。
 * SQL 里解不了密，只能按"密文必然非空"来判断：写侧空处方给 NULL，所以密文非空
 * 就等于有药；存量明文要把空数组 '[]' 显式排掉。
 * 判「有药」的地方一律引这个函数，不要再手写 JSON_LENGTH。 */
function rx_items_has_sql(string $col = 'items'): string {
    return "{$col} IS NOT NULL AND {$col} <> '' AND {$col} <> '[]'";
}

/* 覆盖面统计（给安全中心 KPI 用）：按前缀计数，不解密——只想知道覆盖面，不想为此扫全表解密。 */
function rx_status(PDO $pdo): array {
    $enc = 0; $plain = 0;
    try {
        $enc = (int)$pdo->query("SELECT COUNT(*) FROM prescriptions WHERE items LIKE 'enc:v1:%'")->fetchColumn();
        $plain = (int)$pdo->query("SELECT COUNT(*) FROM prescriptions WHERE items IS NOT NULL AND items<>'' AND items NOT LIKE 'enc:v1:%'")->fetchColumn();
    } catch (Throwable $e) {}
    return ['encrypted' => $enc, 'plain' => $plain];
}
