<?php
/* 有医帮 - 代煎与快递：口径唯一来源
 *
 * 为什么要有这个文件：代煎涉及「状态机 / 代煎费 / 快递校验 / 留痕」四件事，
 * 任何一处各写一套就会出现「页面显示可发货、接口却拒绝」这类对不上的问题。
 * 因此状态链、流转规则、计费、日志、候选单口径全部只在此定义，
 * decoction.php 与 api.php 只能引用，不得另写。
 *
 * 状态链（药房实际操作顺序）：
 *   pending 待煎 → soaking 浸泡 → decocting 煎制 → packing 包装 → ready 待取/待发
 *   → shipped 已发货 → done 已完成
 * 规则：
 *   - 只能沿链路向前走一步，不允许跳级（跳级会让留痕断链、客户问「煎到哪一步」答不上）；
 *   - ready 之后分两路：快递单必须填快递公司与单号才可 shipped；自取单直接 done；
 *   - shipped / done / cancelled 为终态，不可再流转；
 *   - 任意非终态都可 cancelled（客户退方、改方），作废需写原因。
 */

require_once __DIR__ . '/rx_crypt.php';

function deco_status_map(): array {
    return [
        'pending'   => '待煎',
        'soaking'   => '浸泡',
        'decocting' => '煎制',
        'packing'   => '包装',
        'ready'     => '待取/待发',
        'shipped'   => '已发货',
        'done'      => '已完成',
        'cancelled' => '已作废',
    ];
}

/* 允许的下一步。键=当前状态，值=可去的状态（含 cancelled 的通用出口由 deco_next_statuses 补） */
function deco_flow(): array {
    return [
        'pending'   => ['soaking'],
        'soaking'   => ['decocting'],
        'decocting' => ['packing'],
        'packing'   => ['ready'],
        'ready'     => ['shipped', 'done'],
        'shipped'   => ['done'],
        'done'      => [],
        'cancelled' => [],
    ];
}

function deco_terminal(): array { return ['done', 'cancelled']; }

/* 某状态下页面/接口允许展示的按钮：终态无按钮；非终态一律附带作废出口 */
function deco_next_statuses(string $from): array {
    $next = deco_flow()[$from] ?? [];
    if (!in_array($from, deco_terminal(), true)) $next[] = 'cancelled';
    return $next;
}

/* 流转合法性：非法流转抛异常，由调用方转成 400 文案，避免静默改坏状态 */
function deco_check_transition(string $from, string $to): void {
    if (!isset(deco_status_map()[$from])) throw new InvalidArgumentException("未知的当前状态：{$from}");
    if (!isset(deco_status_map()[$to])) throw new InvalidArgumentException("未知的目标状态：{$to}");
    if ($from === $to) throw new InvalidArgumentException('状态未变化');
    if (!in_array($to, deco_next_statuses($from), true)) {
        throw new InvalidArgumentException(
            '不能从「' . deco_status_map()[$from] . '」直接到「' . deco_status_map()[$to] . '」，'
            . '下一步只能是：' . implode('、', array_map(fn($s) => deco_status_map()[$s], deco_next_statuses($from)))
        );
    }
}

/* 代煎单价（元/付）。放 appt_settings 里统一维护，与预约时段参数同一张 kv 表，
 * 避免再为「一个数值」开一张配置表；取不到就按 3.00 兜底并说明来源。 */
function deco_unit_fee(PDO $pdo): float {
    $v = $pdo->query("SELECT v FROM appt_settings WHERE k='decoction_unit_fee'")->fetchColumn();
    if ($v === false || $v === null || trim((string)$v) === '') return 3.00;
    $f = (float)$v;
    return $f >= 0 ? round($f, 2) : 3.00;
}

function deco_fee(int $packs, float $unit): float {
    if ($packs <= 0) return 0.00;
    return round($packs * $unit, 2);
}

/* 留痕：每次状态变更都要有可追溯记录（客户追问「什么时候煎的、谁煎的」时能答） */
function deco_log(PDO $pdo, int $oid, string $action, ?string $from, ?string $to, string $note, int $uid, string $uname): void {
    $st = $pdo->prepare("INSERT INTO decoction_logs (order_id, action, from_status, to_status, note, uid, username) VALUES (?,?,?,?,?,?,?)");
    $st->execute([$oid, $action, $from, $to, mb_substr($note, 0, 500), $uid, $uname]);
}

/* 收件人关键词匹配（加密之后的替代路径）。
 *
 * 为什么需要：`decoction_list` 的关键词检索原本有一支 `d.receiver LIKE ?`——收件人常常
 * 不是患者本人（家属代收），按"代收人姓名"搜单子是真实用法。receiver 加密成 enc:v1: 之后，
 * 这一支 LIKE **一条都命中不了而且不报错**（密文以 enc:v1: 开头，永远不含关键词），
 * 表现为"按收件人搜不到单子"，其它关键词（快递单号、患者姓名/号码）照样能搜到，
 * 所以很难被察觉。
 *
 * 做法：在 PHP 侧按解密后的值做子串匹配，返回命中的单号，调用方拼成 `d.id IN (...)`。
 * 代价是每次关键词检索要扫一遍 decoction_orders 的 (id, receiver)——取数层会顺手解密，
 * 千条量级在几毫秒；单量增长到万级时这条扫描会成为检索成本，届时应改成给收件人建
 * 子串盲索引（口径同 lib/name.php 的 name_idx）。
 *
 * 空关键词返回空数组（不参与拼条件），避免"关键词为空却把全表命中"。 */
function deco_receiver_ids(PDO $pdo, string $kw): array {
    $kw = trim($kw);
    if ($kw === '') return [];
    $ids = [];
    try {
        $st = $pdo->query('SELECT id, receiver FROM decoction_orders');
        foreach ($st->fetchAll() as $r) {
            $v = (string)($r['receiver'] ?? '');
            if ($v === '') continue;
            if (mb_strpos($v, $kw) !== false) $ids[] = (int)$r['id'];
        }
    } catch (Throwable $e) { return []; }
    return $ids;
}

function deco_get(PDO $pdo, int $id): array {
    $st = $pdo->prepare("SELECT d.*, p.name AS patient_name, p.phone AS patient_phone FROM decoction_orders d LEFT JOIN patients p ON p.id=d.patient_id WHERE d.id=?");
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) throw new InvalidArgumentException('代煎单不存在');
    return $r;
}

/* 可开代煎的就诊：已收款 + 有饮片处方（items 非空）+ 没有生效中的代煎单。
 * 作废过的可以重开，故排除条件只算 status<>'cancelled'。 */
function deco_candidates(PDO $pdo, int $limit = 200): array {
    $sql = "SELECT v.id AS visit_id, v.patient_id, p.name AS patient_name, p.phone AS patient_phone,
                   v.registered_at, v.finished_at, v.total_fee,
                   rx.id AS rx_id, rx.doses, rx.total AS rx_total,
                   (SELECT COUNT(*) FROM decoction_orders d WHERE d.visit_id=v.id AND d.status<>'cancelled') AS has_deco
            FROM visits v
            JOIN patients p ON p.id=v.patient_id AND p.is_deleted=0
            JOIN prescriptions rx ON rx.visit_id=v.id AND rx.type='chinese'
            WHERE v.pay_status='paid' AND " . rx_items_has_sql('rx.items') . "
            ORDER BY v.id DESC LIMIT {$limit}";
    $rows = $pdo->query($sql)->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        if ((int)$r['has_deco'] > 0) continue;
        $r['packs_suggest'] = max(1, (int)($r['doses'] ?? 7));
        $out[] = $r;
    }
    return $out;
}

function deco_stats(PDO $pdo): array {
    /* SUM(...) 零行返回 NULL，KPI 会显示空白；全部 IFNULL 兜底成 0 */
    $row = $pdo->query("SELECT
        IFNULL(SUM(status='pending'),0) AS pending,
        IFNULL(SUM(status IN ('soaking','decocting','packing')),0) AS working,
        IFNULL(SUM(status='ready'),0) AS ready,
        IFNULL(SUM(status='shipped'),0) AS shipped,
        IFNULL(SUM(status='done' AND DATE(done_at)=CURDATE()),0) AS done_today,
        IFNULL(SUM(status<>'cancelled' AND express_required=1 AND status IN ('ready','shipped')),0) AS express_wait,
        IFNULL(SUM(status<>'cancelled'),0) AS total
        FROM decoction_orders")->fetch() ?: [];
    $fee = $pdo->query("SELECT IFNULL(SUM(fee),0) FROM decoction_orders WHERE status<>'cancelled' AND DATE(created_at)=CURDATE()")->fetchColumn();
    $row['fee_today'] = (float)$fee;
    $row['unit_fee'] = deco_unit_fee($pdo);
    return $row;
}

/* 快递发货前置校验：快递单必须有公司与单号，否则包裹发出去就再也追不回来 */
function deco_check_ship(array $o, string $co, string $no, string $receiver, string $phone, string $addr): void {
    if ((int)$o['express_required'] === 1) {
        if ($co === '') throw new InvalidArgumentException('快递发货必须填写快递公司');
        if ($no === '') throw new InvalidArgumentException('快递发货必须填写快递单号');
        if ($receiver === '') throw new InvalidArgumentException('快递发货必须填写收件人');
        if ($phone === '') throw new InvalidArgumentException('快递发货必须填写收件电话');
        if ($addr === '') throw new InvalidArgumentException('快递发货必须填写收件地址');
    }
}
