<?php
/* 有医帮 - 引用完整性（孤儿行）
 *
 * 干什么：找「指向已不存在父行」的引用——预约挂着已删的就诊、病历挂着已删的就诊、
 * 核销记录挂着已合并的档案。这类行不报错、不崩，症状是三种：
 *   ① 判据看不见：`visit_id IS NULL` 找「没关联就诊的预约」，而挂空引用不是 NULL，
 *      于是既不算悬空也修不上，永远停在中间状态（线上 appt 74「李测试」就是这样）；
 *   ② 内容看不见：病历按 visit_id 查，就诊删了以后内容还在库里、谁也翻不到；
 *   ③ 统计看不见：按父行 JOIN 的报表把孤儿行直接漏掉，数字偏少而无处对账。
 *
 * 口径：
 *   - 引用完整性必须由库结构驱动（information_schema），不能靠人记清单。人记的清单每加一张
 *     表就漏一次，漏了还不报错——「改挂清单」与「孤儿扫描」都按 schema 取全集。
 *   - 白名单必须写理由。不写理由的白名单会变成遮羞布，下一次真孤儿也被它挡住。
 *   - 能归的归（按患者+日期找同日就诊），归不了的报数；删除只在「内容无处可归」的表上做，
 *     且要留痕——病历删了就是删了，不能悄悄做。
 */

/* 库里所有带某列的表。运行时取，不写死——加一张表不用改这里。 */
function ref_tables_with(PDO $pdo, string $col): array {
    $st = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME=? ORDER BY TABLE_NAME");
    $st->execute([$col]);
    return $st->fetchAll(PDO::FETCH_COLUMN, 0) ?: [];
}

/* 挂空引用属设计的表：每条都要写清理由。 */
function ref_orphan_whitelist(): array {
    return [
        'audit_logs'  => '审计留原引用：患者/就诊被删后审计不该跟着消失，挂空是设计（不是缺陷）',
        'name_idx'    => '检索索引由 name_index_sync 维护，不按 patient_id 改挂',
        'phone_idx'   => '检索索引由 phone_index_sync 维护',
        'id_idx'      => '检索索引由 id_index_sync 维护',
        'import_rows' => '重复行只留痕不落库（dup/invalid 行本来就不带引用）',
        'rx_check_logs' => '开方审核留痕：就诊删了留痕照留（合规证据不该跟着消失，删了就说不清当时审过没）',
    ];
}

/* order_id 的父表不是唯一的：同一个列名在不同表里指向不同的单据表。
 * 不做这张映射就会把「核销记录挂空」当成「收费单挂空」，报一堆假孤儿。 */
function ref_order_parents(): array {
    return [
        'charge_items'         => 'charge_orders',
        'decoction_logs'       => 'decoction_orders',
        'dispense_items'       => 'dispense_orders',
        'member_pkg_uses'      => 'member_package_orders',
        'therapy_appointments' => 'therapy_orders',
        'therapy_logs'         => 'therapy_orders',
    ];
}

/* 引用列 → 父表。patient_id/visit_id/card_id 是单一父表，order_id 走映射。 */
function ref_parent_map(PDO $pdo): array {
    $m = [];
    foreach (['patient_id' => 'patients', 'visit_id' => 'visits', 'card_id' => 'member_cards'] as $col => $parent) {
        foreach (ref_tables_with($pdo, $col) as $t) $m[$t][$col] = $parent;
    }
    foreach (ref_order_parents() as $t => $parent) {
        $m[$t]['order_id'] = $parent;
    }
    return $m;
}

/* 某表有没有某列。抽样与清理都不能假设每张表都有 `id`——opd_records 的主键是 visit_id，
 * 照 `x.id` 写会直接报 Unknown column。 */
function ref_has_col(PDO $pdo, string $tbl, string $col): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $st->execute([$tbl, $col]);
    return (int)$st->fetchColumn() > 0;
}

/* 孤儿行扫描：按引用列逐表统计 + 抽样。返回
 *   { cnt: 业务孤儿总数, tables: {表: {列: 条数}}, samples: {表.列: [id...]}, whitelisted: {...} }
 * 白名单里的表单独列出来（报数但不计入 cnt）——挡住不等于看不见。 */
function ref_orphan_scan(PDO $pdo, int $sample = 5): array {
    $wl = ref_orphan_whitelist();
    $out = ['cnt' => 0, 'tables' => [], 'samples' => [], 'whitelisted' => []];
    foreach (ref_parent_map($pdo) as $tbl => $cols) {
        foreach ($cols as $col => $parent) {
            $sql = "SELECT COUNT(*) FROM `{$tbl}` x LEFT JOIN `{$parent}` p ON p.id = x.`{$col}`
                WHERE x.`{$col}` > 0 AND p.id IS NULL";
            $n = (int)$pdo->query($sql)->fetchColumn();
            if ($n <= 0) continue;
            if (isset($wl[$tbl])) {
                $out['whitelisted'][$tbl] = ($out['whitelisted'][$tbl] ?? 0) + $n;
                continue;
            }
            $out['tables'][$tbl][$col] = $n;
            $out['cnt'] += $n;
            if ($sample > 0 && ref_has_col($pdo, $tbl, 'id')) {
                $ids = $pdo->query("SELECT x.id FROM `{$tbl}` x LEFT JOIN `{$parent}` p ON p.id = x.`{$col}`
                    WHERE x.`{$col}` > 0 AND p.id IS NULL ORDER BY x.id LIMIT {$sample}")
                    ->fetchAll(PDO::FETCH_COLUMN, 0);
                $out['samples'][$tbl . '.' . $col] = array_map('intval', $ids);
            } else {
                /* 没有 id 列的表（病历类以 visit_id 为键）只能给条数，样本按父引用列取 */
                $ids = $pdo->query("SELECT x.`{$col}` FROM `{$tbl}` x LEFT JOIN `{$parent}` p ON p.id = x.`{$col}`
                    WHERE x.`{$col}` > 0 AND p.id IS NULL ORDER BY x.`{$col}` LIMIT {$sample}")
                    ->fetchAll(PDO::FETCH_COLUMN, 0);
                $out['samples'][$tbl . '.' . $col] = array_map('intval', $ids);
            }
        }
    }
    return $out;
}

/* 无处可归的内容表：只有 visit_id 一条父链、没有 patient_id，就诊删掉后内容既归不回去
 * 也翻不出来。这几张才允许删——有钱在里面的表（收费/发药/处方）一律只报不删。 */
function ref_purgeable(): array {
    return [
        'opd_records'      => '门诊病历：主诉/诊断等正文，就诊删了就没有归属，留着等于藏在库里',
        'tongue_dx'        => '舌诊图判读：正文类，同上',
        'visit_images'     => '就诊附图：图本身在文件系统，挂空行指向已删就诊',
        'visit_recordings' => '就诊录音：同上',
    ];
}

/* 清理无归属内容。$dry=true 只报数。返回 {dry, tables:{表:条数}, total, purged}
 * 删除留痕：由调用方写审计（这里只动数据，不做审计，便于脚本里 --dry 反复跑）。 */
function ref_purge_unowned(PDO $pdo, bool $dry = true): array {
    $out = ['dry' => $dry, 'tables' => [], 'total' => 0];
    foreach (ref_purgeable() as $tbl => $why) {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM `{$tbl}` x LEFT JOIN visits v ON v.id = x.visit_id
            WHERE x.visit_id > 0 AND v.id IS NULL")->fetchColumn();
        if ($n <= 0) continue;
        $out['tables'][$tbl] = $n;
        $out['total'] += $n;
        if (!$dry) {
            $pdo->exec("DELETE x FROM `{$tbl}` x LEFT JOIN visits v ON v.id = x.visit_id
                WHERE x.visit_id > 0 AND v.id IS NULL");
        }
    }
    return $out;
}

/* 清挂空关联：指向已删就诊的 visit_id 置 NULL，让它回到「没关联」这个可判定状态。
 *
 * 为什么不是「修成某条就诊」：关联指向的行已经没了，那条关联是假的。假关联留着有两个坏处——
 * ① 判据看不见它（IS NULL 判据漏掉，修复通道也走不到）；② 读侧按 visit_id JOIN 取不到东西，
 * 页面显示成空。置 NULL 之后它就是一条正常的「没关联就诊」预约，该修的由 appt_fix 按凭据修，
 * 没凭据的照实报悬空——而不是永远卡在中间。
 *
 * 只动可空列（appointments.visit_id）；patient_id 这类 NOT NULL 列不动，靠改挂/清理解决。
 * $dry=true 只报数。返回 {dry, unlinked}。 */
function ref_unlink_ghost_visit(PDO $pdo, bool $dry = true): array {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM appointments a LEFT JOIN visits v ON v.id=a.visit_id
        WHERE a.visit_id > 0 AND v.id IS NULL")->fetchColumn();
    if (!$dry && $n > 0) {
        $pdo->exec("UPDATE appointments a LEFT JOIN visits v ON v.id=a.visit_id
            SET a.visit_id=NULL WHERE a.visit_id > 0 AND v.id IS NULL");
    }
    return ['dry' => $dry, 'unlinked' => $n];
}

/* 「挂空也算没关联」的 SQL 片段：给所有 `x.visit_id IS NULL` 型判据用。
 * 挂空引用既不是 NULL、也没有真关联——按 IS NULL 写判据会把它永久漏掉。 */
function ref_visit_unlinked_sql(string $alias = 'a'): string {
    return "({$alias}.visit_id IS NULL OR NOT EXISTS (SELECT 1 FROM visits rv WHERE rv.id = {$alias}.visit_id))";
}
