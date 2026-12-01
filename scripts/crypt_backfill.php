<?php
/* 病历正文加密迁移（存量明文行 → 密文）。
 *
 * 为什么需要：加密是从"新写入开始"生效的，历史行仍是明文——只加密新数据等于护住一半。
 * 这个脚本把 records/emr_records 的 content_md 一次性迁成密文。
 *
 * 口径：哈希链不动。链的 content_hash 是按**明文**算的（emr.php 一直是这个口径），
 * 加密只改存储形态，不改明文，所以哈希照样对得上——校验时先解密再算哈希即可。
 * 也就是说：迁移不会让历史链失效，也不会留下"迁移痕迹"要额外解释。
 *
 * 幂等：已带 enc:v1: 前缀的行跳过（crypt_enc 本身也幂等），复跑补 0 条。
 *
 * 用法：
 *   php scripts/crypt_backfill.php            # dry-run（默认，只读）
 *   php scripts/crypt_backfill.php --apply    # 实际写入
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

/* 只处理"有内容且不是密文"的行。SQL 用拼接而不是 sprintf：串里有 `enc:v1:%` 的百分号，
 * sprintf 会把它当成格式符（实测报 ArgumentCountError）。 */
$tables = ['records', 'emr_records'];
$todo = [];
foreach ($tables as $t) {
    $rows = $pdo->query('SELECT id, content_md FROM ' . $t . " WHERE content_md<>'' AND content_md NOT LIKE 'enc:v1:%' ORDER BY id")->fetchAll();
    $todo[$t] = $rows;
    echo "{$t}：待迁移 " . count($rows) . " 行\n";
}

$total = array_sum(array_map('count', $todo));
if ($total === 0) { echo "无需迁移。\n"; exit(0); }

if (!$apply) {
    foreach ($todo as $t => $rows) {
        foreach (array_slice($rows, 0, 3) as $r) {
            echo sprintf("  [dry-run] %s id=%d 明文 %d 字 → 密文 %d 字节\n",
                $t, (int)$r['id'], mb_strlen((string)$r['content_md']), strlen(crypt_enc((string)$r['content_md'])));
        }
    }
    echo "\n确认无误后加 --apply 写入。\n";
    exit(0);
}

$n = 0;
foreach ($todo as $t => $rows) {
    $st = $pdo->prepare("UPDATE {$t} SET content_md=? WHERE id=?");
    $pdo->beginTransaction();
    try {
        foreach ($rows as $r) {
            $st->execute([crypt_enc((string)$r['content_md']), (int)$r['id']]);
            $n++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        echo "迁移失败，已回滚：{$e->getMessage()}\n";
        exit(1);
    }
}
echo "已迁移 {$n} 行。\n";

/* 迁移后立刻核对：覆盖面 + 链仍然完整（加密不该影响链口径） */
$s = crypt_status($pdo);
echo "覆盖面：已加密 {$s['encrypted']} / 仍明文 {$s['plain']}\n";
require_once __DIR__ . '/../lib/emr.php';
$v = emr_verify_chain($pdo);
echo sprintf("病历链校验：valid=%s 断点=%d 解不开=%d %s\n",
    $v['valid'] ? 'true' : 'false', $v['broken_at'], $v['undecryptable'], $v['reason']);
if (!$v['valid'] || $s['plain'] > 0) exit(1);
