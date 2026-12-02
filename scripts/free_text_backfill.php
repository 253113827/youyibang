<?php
/* 患者档案自由文本 + 代煎收件信息：存量明文行迁移（→ 密文）。
 *
 * 为什么需要单独一支脚本：加密是"新写入开始生效"的口径，历史行仍是明文——只锁新数据
 * 等于护住一半。前面几批各有自己的回填脚本（crypt_backfill.php 病历正文、phone_backfill.php
 * 号码、name_backfill.php 姓名证件号），这一批的列清单在 lib/crypt.php 的 crypt_text_cols()
 * 里（patients 七列 + decoction_orders 五列）。
 *
 * 口径：
 *  - 只处理"有内容且不是密文"的行；已带 enc:v1: 前缀的跳过，复跑补 0 条（幂等）；
 *  - 只按主键逐行 UPDATE 单列，不整行重写——整行重写会把别的列（含已解密的号码/姓名）
 *    一起写回去，那些列本来就有自己的密文，一不留神就被写回明文；
 *  - 这些列没有任何 SQL 运算依赖（不参与 LIKE/ORDER BY/GROUP BY），迁移不影响任何查询，
 *    所以不需要配盲索引——这是这一批与号码/姓名那批最大的不同。
 *
 * 用法：
 *   php scripts/free_text_backfill.php            # dry-run（默认，只读）
 *   php scripts/free_text_backfill.php --apply    # 实际写入
 */
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/crypt.php';

if (PHP_SAPI !== 'cli') { echo "本脚本只能 CLI 运行\n"; exit(1); }

$apply = in_array('--apply', $argv, true);
$pdo = db();

if (!crypt_ready()) {
    echo "取不到数据密钥（" . crypt_key_path() . "）：先确认该文件可读\n";
    exit(1);
}
echo "数据密钥在位，指纹 " . crypt_key_fp() . "（" . crypt_key_path() . "）\n";

/* SQL 里串含 enc:v1:% 的百分号，用拼接而不是 sprintf（sprintf 会把 % 当格式符） */
$todo = [];
foreach (crypt_text_cols() as $t => $cols) {
    foreach ($cols as $c) {
        $rows = $pdo->query("SELECT id, `{$c}` AS v FROM `{$t}` WHERE `{$c}`<>'' AND `{$c}` NOT LIKE 'enc:v1:%' ORDER BY id")->fetchAll();
        if ($rows) $todo[$t . '.' . $c] = $rows;
        echo "{$t}.{$c}：待迁移 " . count($rows) . " 行\n";
    }
}

$total = 0;
foreach ($todo as $rows) $total += count($rows);
if ($total === 0) { echo "无需迁移。\n"; exit(0); }

if (!$apply) {
    $shown = 0;
    foreach ($todo as $k => $rows) {
        foreach (array_slice($rows, 0, 2) as $r) {
            echo sprintf("  [dry-run] %s id=%d 明文 %d 字 → 密文 %d 字节\n",
                $k, (int)$r['id'], mb_strlen((string)$r['v']), strlen(crypt_enc((string)$r['v'])));
            $shown++;
        }
        if ($shown >= 6) break;
    }
    echo "\n共 {$total} 行待迁移。确认无误后加 --apply 写入。\n";
    exit(0);
}

$n = 0;
$fail = 0;
foreach ($todo as $k => $rows) {
    [$t, $c] = explode('.', $k, 2);
    $st = $pdo->prepare("UPDATE `{$t}` SET `{$c}`=? WHERE id=?");
    $pdo->beginTransaction();
    try {
        foreach ($rows as $r) {
            $st->execute([crypt_enc((string)$r['v']), (int)$r['id']]);
            $n++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        $fail++;
        echo "{$k} 迁移失败，已回滚本列：" . $e->getMessage() . "\n";
    }
}
echo "已迁移 {$n} 行" . ($fail > 0 ? "，失败 {$fail} 列" : '') . "。\n";

/* 迁移后复核：还有没有明文行（密钥缺失时会降级成明文，那种情况必须报出来，
 * 不能让它悄悄停在"看起来迁完了"） */
$left = 0;
foreach (crypt_text_cols() as $t => $cols) {
    foreach ($cols as $c) {
        $left += (int)$pdo->query("SELECT COUNT(*) FROM `{$t}` WHERE `{$c}`<>'' AND `{$c}` NOT LIKE 'enc:v1:%'")->fetchColumn();
    }
}
echo "复核：仍为明文的行 {$left}\n";
exit($left === 0 ? 0 : 1);
