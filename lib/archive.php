<?php
/* 有医帮 - 建档号（病历号）生成单点
 * 为什么抽出来：同一个编号规则原先在三处各写一遍——实时建档（api.php）、表格导入（lib/importer.php）、
 * HIS 历史导入（scripts/import_his.php）。三份写法一旦有人改其中一份（补前缀、改位数、加校验位），
 * 同一天进来的患者就会出现两种格式的病历号：打印件、对账、医保上报都对不上，而且改完不报错。
 *
 * 规则（沿用既有格式，不重新发明）：OPD + 患者主键补零到 6 位。
 * 为什么用主键而不是流水号：主键唯一且不可变，重号不可能发生；流水号要额外维护计数表，
 * 导入失败回滚时计数不回滚就会漏号。位数补到 6 位是历史数据的实际格式（OPD000001…），
 * 超过 6 位自然变长（不截断），不会因为患者数破百万就把高位吃掉。
 *
 * 本库不依赖 api.php / config.php：纯函数 + 一个写入助手。 */

function archive_no(int $pid): string {
    return 'OPD' . str_pad((string)$pid, 6, '0', STR_PAD_LEFT);
}

/* 写入建档号。$extra 用于导入场景顺带写出生日期等字段（同一 UPDATE，避免多一次往返）；
 * 返回写入的编号，调用方要回给前端。 */
function archive_assign(PDO $pdo, int $pid, array $extra = []): string {
    if ($pid <= 0) throw new InvalidArgumentException('建档号需要有效的患者主键');
    $no = archive_no($pid);
    $sets = ['archive_no=?'];
    $args = [$no];
    foreach ($extra as $col => $v) {
        /* 列名白名单：导入侧传的是字段名，不接受调用方随手拼 SQL */
        if (!in_array($col, ['birthdate', 'birthdate_est'], true)) continue;
        $sets[] = $col . '=?';
        $args[] = $v;
    }
    $args[] = $pid;
    $pdo->prepare('UPDATE patients SET ' . implode(', ', $sets) . ' WHERE id=?')->execute($args);
    return $no;
}

/* 自检：空号、重号、与规则不符（说明有人绕过 archive_assign 手写过编号）。 */
function archive_check(PDO $pdo, int $limit = 20): array {
    $empty = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE archive_no IS NULL OR archive_no=''")->fetchColumn();
    $dup = (int)$pdo->query('SELECT COUNT(*) FROM (SELECT archive_no FROM patients GROUP BY archive_no HAVING COUNT(*)>1) t')->fetchColumn();
    /* 总数与明细分开查：带 LIMIT 的明细条数不能当总数用，否则 21 条不符也只报 20 条 */
    $oddCnt = (int)$pdo->query('SELECT COUNT(*) FROM patients WHERE archive_no<>CONCAT(\'OPD\', LPAD(id,6,\'0\'))')->fetchColumn();
    $st = $pdo->prepare('SELECT id, archive_no FROM patients WHERE archive_no<>CONCAT(\'OPD\', LPAD(id,6,\'0\')) ORDER BY id LIMIT ' . max(1, $limit));
    $st->execute();
    $odd = $st->fetchAll();
    return ['empty' => $empty, 'duplicate' => $dup, 'odd_cnt' => $oddCnt, 'odd_rows' => $odd,
        'ok' => $empty === 0 && $dup === 0 && $oddCnt === 0];
}
