<?php
/* 有医帮 - JSON API */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/presets.php';
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/lib/asr_clean.php';
require_once __DIR__ . '/lib/pinyin.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/patient_view.php';
require_once __DIR__ . '/lib/labels.php';
require_once __DIR__ . '/lib/fee.php'; /* 金额公式单一实现：接诊费用构成/处方合计/收费单明细/日结净额共用 */
require_once __DIR__ . '/lib/followup.php';
require_once __DIR__ . '/lib/decoction.php';
require_once __DIR__ . '/lib/pay.php';
require_once __DIR__ . '/lib/member.php';
require_once __DIR__ . '/lib/therapy.php';
require_once __DIR__ . '/lib/trace.php';
require_once __DIR__ . '/lib/insurance.php';
require_once __DIR__ . '/lib/rxcheck.php';
require_once __DIR__ . '/lib/emr.php';
require_once __DIR__ . '/lib/audit.php'; /* 审计哈希链：audit_write 写双哈希、audit_chain_check 查三类篡改 */
require_once __DIR__ . '/lib/reg.php';
require_once __DIR__ . '/lib/kb.php';
require_once __DIR__ . '/lib/chain.php';
require_once __DIR__ . '/lib/webhook.php';
require_once __DIR__ . '/lib/report.php'; /* 经营口径单一实现：业绩报表/日报/开放 API 共用，禁止各处再写一份 */
require_once __DIR__ . '/lib/dailyreport.php';
require_once __DIR__ . '/lib/tongue.php';
require_once __DIR__ . '/lib/lab.php';
require_once __DIR__ . '/lib/mkt.php';
require_once __DIR__ . '/lib/comm.php';
require_once __DIR__ . '/lib/wx.php';
require_once __DIR__ . '/lib/sec.php';
require_once __DIR__ . '/lib/appt.php'; /* 预约与就诊联动一致性：自检悬空预约、保守修复已完成但状态没跟上的 */
require_once __DIR__ . '/lib/merge.php'; /* 患者重复建档：扫描候选与合并（口径单一实现） */
require_once __DIR__ . '/lib/refs.php';  /* 引用完整性：孤儿行扫描（挂空引用不是 NULL）、无归属记录清理 */
require_once __DIR__ . '/lib/auth_matrix.php'; /* 接口鉴权口径：公开清单单一实现 + 覆盖面自检 */
require_once __DIR__ . '/lib/clinical.php'; /* 病历自由文本库内加密：主诉/现病史/过敏史/体格检查/诊断/医嘱 */
require_once __DIR__ . '/lib/patrol.php'; /* 安全巡检台账：机器采集 + 人工签收 */
require_once __DIR__ . '/lib/phone.php'; /* 手机号库内加密与盲索引：号码密文入库，模糊检索走子串索引 */
require_once __DIR__ . '/lib/rx_crypt.php'; /* 处方明细库内加密：items 密文入库，读侧由取数层解密 */
require_once __DIR__ . '/lib/name.php'; /* 姓名与身份证库内加密与盲索引：等值/分组/判空走整值索引，模糊检索走子串索引 */
require_once __DIR__ . '/lib/stock.php'; /* 库存批次可用量与扣减单一实现：可用量按批次判、扣减只扣未过期批次 */
require_once __DIR__ . '/lib/herb.php'; /* 药材取价与饮片档案单一实现：饮片售价按报价取、0 元条目必须回报 */
header('Content-Type: application/json; charset=utf-8');
/* JSON 响应必须是纯净 JSON：PHP 的 warning/notice 默认会直接打进响应体，
 * 前端 r.json() 会因此抛异常（此前已踩过：一处未定义变量让整个接口变成 HTML 报错页）。
 * 这里把所有非致命错误转进 error_log，不进响应体；E_ERROR 属致命错误，不经此 handler，仍照常暴露。 */
set_error_handler(function ($no, $str, $file, $line) {
    error_log('[api] ' . $str . ' @ ' . basename((string)$file) . ':' . $line);
    return true;
});

$act = $_GET['act'] ?? $_POST['act'] ?? '';
/* 患者自助查询等公开接口（三要素验证/签名/令牌自证），其余一律要求登录。
 * 清单读 lib/auth_matrix.php 的 api_public_acts()——登录闸与鉴权自检必须同一份清单，
 * 两处各写一份必然漂移（一处加了、另一处没加，自检就会把公开接口报成漏鉴权）。 */
if (!in_array($act, api_public_acts(), true)) need_login();
$pdo = db();

/* 去除历史数据中混入正文的 AI 标注行（免责声明统一在单据底部） */
function appt_slots($d) {
    global $pdo;
    $st = $pdo->prepare("SELECT v FROM appt_settings WHERE k=?");
    $am = (int)($pdo->query("SELECT v FROM appt_settings WHERE k='am_slots'")->fetchColumn() ?: 10);
    $pm = (int)($pdo->query("SELECT v FROM appt_settings WHERE k='pm_slots'")->fetchColumn() ?: 10);
    return $d === '上午' ? $am : $pm;
}


/* 响应封装在 lib/respond.php（与 import.php 同一份）：失败形状统一为 {"ok":false,"error":"..."}。
   原先 api.php 的失败只回 {"error":"..."}、import.php 回 {"ok":false,...}，前端按哪个字段判取决于
   打的是哪个入口——同一套系统里"失败"长什么样不一致。 */
require_once __DIR__ . '/lib/respond.php';
require_once __DIR__ . '/lib/archive.php'; /* 建档号生成单点 */

/* 越权防护：校验 case 归属当前登录用户，否则 403 */
function check_owner(int $cid): void {
    static $uid = null;
    if ($uid === null) $uid = (int)($_SESSION['uid'] ?? 1);
    $st = db()->prepare('SELECT user_id FROM cases WHERE id=?');
    $st->execute([$cid]);
    $row = $st->fetch();
    if (!$row) fail('医案不存在', 404);
    if ((int)$row['user_id'] !== $uid) fail('无权访问该医案', 403);
}

function q_text(array $q): string { return $q[1]; }
function q_is_female(array $q): bool { return !empty($q[2]); }

/* 导出打印版式（A4）
 * 注：本函数产出打印友好 HTML（window.print 出 PDF）；合规版式另走 export_ofd
 * 导出 OFD-H（GB/T 48666-2026）单文档包，两者并存，前者用于现场打印。 */
function export_html(array $c, array $rec, array $emr, array $parsed, array $res): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $drugs = $parsed['drugs'] ?? [];
    $rxRows = '';
    foreach ($drugs as $i => $d) {
        $rxRows .= '<tr><td>' . ($i + 1) . '</td><td>' . $e($d['name']) . '</td><td>' .
            ($d['dose'] === null ? '<b style="color:#c00">缺剂量</b>' : $e($d['dose'] . 'g')) . '</td><td></td></tr>';
    }
    $w = '';
    foreach ($res['warnings'] ?? [] as $x) $w .= '<li class="w">' . $e($x) . '</li>';
    $er = '';
    foreach ($res['errors'] ?? [] as $x) $er .= '<li class="e">' . $e($x) . '</li>';
    return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>有医帮 · 病历导出 #' . $e($c['id']) . '</title>
<style>
@page { size: A4; margin: 18mm 16mm; }
body { font: 12pt/1.7 "Songti SC","SimSun",serif; color:#111; max-width: 178mm; margin: 0 auto; }
h1 { text-align:center; letter-spacing: 8px; font-size: 20pt; margin: 0 0 4px; }
.sub { text-align:center; color:#555; font-size:9pt; border-bottom: 2px solid #111; padding-bottom:8px; margin-bottom: 12px; }
h2 { font-size: 12pt; border-left: 4px solid #111; padding-left: 8px; margin: 14px 0 6px; }
table { width:100%; border-collapse: collapse; margin: 6px 0; }
th, td { border: 1px solid #444; padding: 4px 8px; font-size: 10.5pt; text-align: left; }
pre { white-space: pre-wrap; font: inherit; }
.hash { font-family: monospace; font-size: 9pt; word-break: break-all; background: #f4f4f4; padding: 6px; }
.w { color: #8a6d00; } .e { color: #c00; font-weight: bold; }
.foot { margin-top: 18px; border-top: 1px solid #999; padding-top: 6px; font-size: 8.5pt; color: #666; }
.noprint { text-align:center; margin: 10px 0; }
@media print { .noprint { display: none; } }
.attach { page-break-before: always; }
.attitle { font-size: 12pt; font-weight: bold; border-left: 4px solid #111; padding-left: 8px; margin: 0 0 10px; }
.ph { display: flex; gap: 10px; margin-bottom: 12px; page-break-inside: avoid; }
.phimg img { width: 62mm; height: 62mm; object-fit: cover; border: 1px solid #999; }
.phtxt { flex: 1; font-size: 10pt; line-height: 1.6; }
.phtxt b { display: block; margin-bottom: 3px; }
.dchart { margin: 4px 0 2px; }
.dchart td, .dchart th { text-align: center; padding: 3px 2px; font-size: 8.5pt; }
.dchart td { width: 9%; }
.dchart td span { display: block; font-size: 8pt; font-weight: bold; min-height: 11px; }
.dchart td.hit { border-width: 2px; }
.dchart th.qh { width: 8%; font-size: 8.5pt; }
.dlegend { font-size: 8.5pt; color: #444; margin: 3px 0 0; }
.dsub { font-size: 9pt; color: #444; margin: 8px 0 2px; }
</style></head><body>
<div class="noprint"><button onclick="window.print()">🖨 打印 / 另存为 PDF</button></div>
<h1>有医帮 · 中医门诊病历</h1>
<div class="sub">有医帮医生 AI 助理站 · youyibang.com ｜ 电子病历编号 EMR-' . $e($c['id']) . '</div>
<h2>患者信息</h2>
<table><tr><th>姓名</th><td>' . $e($c['patient_name']) . '</td><th>性别</th><td>' . $e($c['gender']) . '</td><th>年龄</th><td>' . $e($c['age']) . '岁</td><th>就诊日期</th><td>' . $e($c['created_at']) . '</td></tr></table>
<h2>病历全文</h2>
<pre>' . $e(crypt_dec_or((string)($rec['content_md'] ?? ''), '（密文无法解密）') ?: '（无病历）') . '</pre>
<h2>处方一览</h2>
<table><tr><th>#</th><th>药名</th><th>剂量</th><th>备注</th></tr>' . ($rxRows ?: '<tr><td colspan="4">无处方</td></tr>') . '</table>
<h2>归档信息（防篡改哈希链）</h2>' . (!empty($emr)
        ? '<div class="hash">归档时间：' . $e($emr['created_at']) . ' ｜ 内容哈希：' . $e($emr['content_hash']) . '<br>前序哈希：' . $e($emr['prev_hash']) . '</div>'
        : '<div style="color:#8a6d00">尚未归档（EMR 落库后显示哈希指纹）</div>') . '
' . (($er || $w) ? '<h2>校验提示</h2><ul>' . $er . $w . '</ul>' : '') . '
<div class="foot">免责声明：本病历由 AI 辅助整理并经执业医师审核确认，仅供参考，不构成对任何人的诊疗指令。打印版式说明：本页为 A4 打印版式（可另存 PDF）；合规版式文档可另按就诊导出 OFD-H（GB/T 48666-2026）单文档包。有医帮 youyibang.com</div>
</body></html>';
}

/* 按患者性别过滤后的预设问题文本列表 */
function preset_list(int $cid): array {
    $gender = '';
    $st = db()->prepare('SELECT gender FROM cases WHERE id=?'); $st->execute([$cid]);
    $gender = (string)$st->fetchColumn();
    $out = [];
    foreach ($GLOBALS['PRESET_QUESTIONS'] as $q) {
        if (q_is_female($q) && $gender !== '女') continue;
        $out[] = $q;
    }
    return $out;
}

/* 越权防护：校验 visit 归属当前登录医生 */
function check_visit(int $vid): array {
    static $uid = null;
    if ($uid === null) $uid = (int)($_SESSION['uid'] ?? 1);
    $st = db()->prepare('SELECT * FROM visits WHERE id=?');
    $st->execute([$vid]);
    $v = $st->fetch();
    if (!$v) fail('就诊不存在', 404);
    if ((int)$v['doctor_id'] !== $uid) fail('无权访问该就诊', 403);
    return $v;
}

/* ==================== 权限与审计（阶段二第 5 项） ====================
 * 角色矩阵在代码内定义（可版本化），不依赖数据库配置，避免误改导致锁死。
 * 兼容：旧会话没有 role 时按 admin 处理，不会把现有账号锁在外面。 */
function require_perm(string $cap): void {
    if (can($cap)) return;
    $lb = perm_labels();
    fail('无权限：当前角色不能' . ($lb[$cap] ?? $cap), 403);
}

/* 逐字段差异：返回 [{field, before, after}]，仅含实际变化项 */
/* 差异计算：病历逐字段展开（record.xxx）、处方逐味展开（rx.药名），
 * 否则整块 JSON 比对既会因键序差异误报，也无法在审计页读出「改了哪一味、改了多少」。 */
function audit_diff(array $b, array $a): array {
    $out = [];
    $keys = array_unique(array_merge(array_keys($b), array_keys($a)));
    foreach ($keys as $k) {
        $vb = $b[$k] ?? null; $va = $a[$k] ?? null;
        /* 病历：按字段逐个比对 */
        if ($k === 'record' && is_array($vb) && is_array($va)) {
            foreach (array_unique(array_merge(array_keys($vb), array_keys($va))) as $f) {
                $x = $vb[$f] ?? ''; $y = $va[$f] ?? '';
                if (audit_same($x, $y)) continue;
                $out[] = ['field' => 'record.' . $f, 'before' => $x, 'after' => $y];
            }
            continue;
        }
        /* 处方：按「类型+药名」为键逐味比对，增删改三种情形分别标注 */
        if ($k === 'rx' && is_array($vb) && is_array($va)) {
            $mb = []; foreach ($vb as $it) { if (is_array($it)) $mb[audit_rx_key($it)] = $it; }
            $ma = []; foreach ($va as $it) { if (is_array($it)) $ma[audit_rx_key($it)] = $it; }
            foreach (array_unique(array_merge(array_keys($mb), array_keys($ma))) as $nk) {
                $x = $mb[$nk] ?? null; $y = $ma[$nk] ?? null;
                if ($x === null) { $out[] = ['field' => 'rx.' . $nk, 'kind' => 'add', 'before' => null, 'after' => audit_rx_fmt($y)]; continue; }
                if ($y === null) { $out[] = ['field' => 'rx.' . $nk, 'kind' => 'del', 'before' => audit_rx_fmt($x), 'after' => null]; continue; }
                $fx = audit_rx_fmt($x); $fy = audit_rx_fmt($y);
                if ($fx === $fy) continue;
                $out[] = ['field' => 'rx.' . $nk, 'kind' => 'mod', 'before' => $fx, 'after' => $fy];
            }
            continue;
        }
        if (audit_same($vb, $va)) continue;
        $out[] = ['field' => $k, 'before' => $vb, 'after' => $va];
    }
    return $out;
}

/* 值等价判断：标量按去空白后字符串比；数组按规范化 JSON 比（键序不影响） */
function audit_same($x, $y): bool {
    if (is_array($x) || is_array($y)) return audit_norm_json($x) === audit_norm_json($y);
    return trim((string)$x) === trim((string)$y);
}
function audit_norm_json($v): string {
    if (!is_array($v)) return trim((string)$v);
    $v = audit_norm_rec($v);
    return json_encode($v, JSON_UNESCAPED_UNICODE);
}
function audit_norm_rec(array $v): array {
    foreach ($v as $k => $x) if (is_array($x)) $v[$k] = audit_norm_rec($x);
    ksort($v);
    return $v;
}
/* 处方条目指纹：类型+药名（剂数行单独成键），用于增删改识别 */
function audit_rx_key(array $it): string {
    if (($it['type'] ?? '') === '_doses') return '_doses';
    return (string)($it['type'] ?? '') . '|' . (string)($it['name'] ?? '');
}
/* 处方条目可读化：药名 克数@单价/剂（数值统一两位小数，避免 0 与 0.00 误报） */
function audit_rx_fmt(array $it): string {
    if (($it['type'] ?? '') === '_doses') return '剂数 ' . (int)($it['doses'] ?? 0);
    $qty = rtrim(rtrim(number_format((float)($it['qty'] ?? 0), 2, '.', ''), '0'), '.');
    $price = number_format((float)($it['price'] ?? 0), 2, '.', '');
    return (string)($it['name'] ?? '') . ' ' . $qty . (string)($it['qty_unit'] ?? '') . ' @¥' . $price;
}

/* 写审计日志：任何异常都不得影响业务动作本身 */
function audit_write(string $action, string $targetType, string $targetId, array $opt = []): void {
    global $pdo;
    try {
        $u = current_user();
        $before = $opt['before'] ?? null;
        $after = $opt['after'] ?? null;
        $diff = (is_array($before) && is_array($after)) ? audit_diff($before, $after) : null;
        $f = [
            'uid' => (int)$u['uid'], 'username' => (string)$u['username'], 'role' => (string)$u['role'],
            'action' => $action, 'target_type' => $targetType, 'target_id' => (string)$targetId,
            'visit_id' => (int)($opt['visit_id'] ?? 0), 'patient_id' => (int)($opt['patient_id'] ?? 0),
            'summary' => mb_substr((string)($opt['summary'] ?? ''), 0, 250),
            'before_json' => is_array($before) ? json_encode($before, JSON_UNESCAPED_UNICODE) : '',
            'after_json' => is_array($after) ? json_encode($after, JSON_UNESCAPED_UNICODE) : '',
            'diff_json' => $diff !== null ? json_encode($diff, JSON_UNESCAPED_UNICODE) : '',
            'ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            /* created_at 自己算并写死：行哈希里含这个字段，交给库默认值就拿不到准确值，事后永远验不过 */
            'created_at' => date('Y-m-d H:i:s'),
        ];
        /* 落库与链口径（取链尾/算行哈希/插锚/串行锁）只在 lib/audit.php 的 audit_log_insert()
         * 里写一次——页面写的行与脚本写的行必须同一口径，否则会出现"页面写的验得过、脚本写的
         * 验不过"（实测踩过：CLI 脚本自己拼 INSERT，留下两条空哈希行）。 */
        audit_log_insert($pdo, $f);
    } catch (Throwable $e) { /* 审计失败不阻断业务 */ }
}

/* 病历/处方的当前快照（用于留痕前后值对比） */
function opd_snapshot(int $vid): array {
    global $pdo;
    $st = $pdo->prepare('SELECT chief_complaint, present_illness, allergy_history, physical_exam, diagnosis, notes, inspection, tcm_checklist, dental_chart FROM opd_records WHERE visit_id=?');
    $st->execute([$vid]);
    $rec = clinical_dec_row($st->fetch() ?: []); /* 六列密文入库，读出来先解密 */
    $st = $pdo->prepare('SELECT type, items, doses FROM prescriptions WHERE visit_id=? ORDER BY id');
    $st->execute([$vid]);
    $rx = [];
    foreach ($st->fetchAll() as $r) {
        $items = json_decode((string)$r['items'], true) ?: [];
        foreach ($items as $it) { unset($it['type']); $rx[] = $it + ['type' => $r['type']]; }
        if ($r['type'] === 'chinese' && (int)$r['doses'] > 0) $rx[] = ['type' => '_doses', 'doses' => (int)$r['doses']];
    }
    return ['record' => $rec, 'rx' => $rx];
}


/* ==================== 收费结算（阶段一第 1 项） ====================
 * 口径：金额一律由服务端按库内价格重算，不信任前端传入；
 *      中药按「每克价 × 克数 × 剂数」，西药/输液按「单价 × 数量」，检查/治疗按「单价 × 次数」。
 */
function charge_operator(): string {
    if (defined('ADMIN_USER')) return (string)ADMIN_USER;
    return 'uid' . (int)($_SESSION['uid'] ?? 1);
}

function charge_build_items(int $vid): array {
    global $pdo;
    $items = [];
    $st = $pdo->prepare('SELECT reg_fee, pay_status FROM visits WHERE id=?');
    $st->execute([$vid]);
    $v = $st->fetch();
    if (!$v) fail('就诊不存在', 404);
    $reg = round((float)$v['reg_fee'], 2);
    if ($reg > 0) $items[] = ['kind' => 'reg', 'ref_id' => null, 'name' => '挂号费', 'spec' => '',
                              'qty' => 1, 'unit_price' => $reg, 'amount' => $reg];

    $st = $pdo->prepare('SELECT id, type, items, doses FROM prescriptions WHERE visit_id=? ORDER BY id');
    $st->execute([$vid]);
    /* 外治计入治疗费（treat）而不是药费：它没有实物药品，但必须计费，不能像发药单那样跳过 */
    $cat = fee_kind_order(); /* 单据口径：输液单列一类（收费员要看出输液收了多少钱），报表汇总时并回西药费 */
    $num = fn($x) => rtrim(rtrim(number_format((float)$x, 2, '.', ''), '0'), '.');
    foreach ($st->fetchAll() as $rx) {
        $arr = json_decode((string)$rx['items'], true);
        if (!is_array($arr)) continue;
        [$kind, $cn] = $cat[$rx['type']] ?? ['other', (string)$rx['type']];
        $doses = $rx['type'] === 'chinese' ? max(1, (int)($rx['doses'] ?: 1)) : 1;
        foreach ($arr as $it) {
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') continue;
            $qty = (float)($it['qty'] ?? 0);
            $up  = round((float)($it['price'] ?? 0), 4);
            $amt = fee_line_amount($it, (string)$rx['type'], $doses); /* 单一实现，含中药剂数 */
            $unit = (string)($it['qty_unit'] ?? ($rx['type'] === 'chinese' ? 'g' : ''));
            $spec = $rx['type'] === 'chinese'
                ? $cn . ' · 每剂' . $num($qty) . $unit . ' × ' . $doses . '剂'
                : $cn . (($it['spec'] ?? '') !== '' ? ' · ' . $it['spec'] : '') . ' × ' . $num($qty) . $unit;
            $items[] = ['kind' => $kind, 'ref_id' => !empty($it['drug_id']) ? (int)$it['drug_id'] : null,
                        'name' => $name, 'spec' => $spec, 'qty' => $qty, 'unit_price' => $up, 'amount' => $amt];
        }
    }

    $st = $pdo->prepare('SELECT auxiliary_exam, treatments FROM opd_records WHERE visit_id=?');
    $st->execute([$vid]);
    /* 检查/治疗两列已密文入库（第四十七章）：不先解密，json_decode 解不开 → 检查费治疗费
     * 静默算成 0，收费单上少了钱却没人报错。 */
    $r = clinical_dec_row($st->fetch() ?: []);
    $pairs = [['exam', '检查费', $r['auxiliary_exam'] ?? ''], ['treat', '治疗费', $r['treatments'] ?? '']];
    foreach ($pairs as [$kind, $cn, $raw]) {
        $arr = json_decode((string)$raw, true);
        foreach (is_array($arr) ? $arr : [] as $it) {
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') continue;
            $times = (float)($it['times'] ?? 1);
            if ($times <= 0) $times = 1;
            $up = round((float)($it['price'] ?? 0), 2);
            $items[] = ['kind' => $kind, 'ref_id' => !empty($it['id']) ? (int)$it['id'] : null,
                        'name' => $name, 'spec' => $cn . ' × ' . $num($times) . '次',
                        'qty' => $times, 'unit_price' => $up, 'amount' => fee_times_amount($it)];
        }
    }

    $total = 0.0;
    foreach ($items as $x) $total += $x['amount'];
    return ['items' => $items, 'total' => round($total, 2)];
}

/* 单号：C + 日期 + 4 位当日流水；冲突时顺延 */
function charge_order_no(): string {
    global $pdo;
    $pre = 'C' . date('Ymd');
    $n = (int)$pdo->query("SELECT COUNT(*) FROM charge_orders WHERE order_no LIKE '{$pre}%'")->fetchColumn();
    for ($i = 1; $i <= 50; $i++) {
        $no = $pre . sprintf('%04d', $n + $i);
        $st = $pdo->prepare('SELECT 1 FROM charge_orders WHERE order_no=?');
        $st->execute([$no]);
        if (!$st->fetchColumn()) return $no;
    }
    return $pre . sprintf('%04d', random_int(1000, 9999));
}

/* ==================== 药品库存台账（阶段一第 2 项） ====================
 * 库存只能由流水驱动：入库/出库/发药/退药/盘点都要写 stock_moves 并同步 drug_dict.stock。
 * 失败一律抛 RuntimeException，由调用方回滚事务后再转 fail，避免半截数据。
 */
function stock_op(string $type, int $drug_id, float $delta, array $opt = []): array {
    global $pdo;
    $st = $pdo->prepare('SELECT id, name, stock FROM drug_dict WHERE id=? FOR UPDATE');
    $st->execute([$drug_id]);
    $d = $st->fetch();
    if (!$d) throw new RuntimeException('药品不存在');
    $before = round((float)$d['stock'], 2);
    $after = round($before + $delta, 2);
    if ($after < 0) throw new RuntimeException('库存不足：' . $d['name'] . ' 当前 ' . $before . '，本次变动 ' . $delta);
    $pdo->prepare('UPDATE drug_dict SET stock=? WHERE id=?')->execute([$after, $drug_id]);
    $pdo->prepare('INSERT INTO stock_moves (drug_id, batch_id, type, qty, before_stock, after_stock, ref_type, ref_id, note, operator)
        VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$drug_id, $opt['batch_id'] ?? null, $type, $delta, $before, $after,
                   $opt['ref_type'] ?? '', $opt['ref_id'] ?? null, mb_substr((string)($opt['note'] ?? ''), 0, 200), charge_operator()]);
    return ['drug_id' => $drug_id, 'before' => $before, 'after' => $after, 'move_id' => (int)$pdo->lastInsertId()];
}

/* 按效期先到期先出扣批次、按批次判可用量：实现移入 lib/stock.php。
 * 放库里的理由与前几章同——api.php 是路由入口，别的页面与验收脚本没法只 require 它拿函数。
 * 更要紧的是：可用量判据原先按 drug_dict.stock（总账）写在这里，扣减按批次扣，
 * 两本账不一致时判据与扣减对着不同的数字说话（线上柴胡总账 0、批次实物 300，发药被拒）。 */

/* 低库存/效期预警判定（统一口径，页面与接口共用） */
function stock_alert_of(array $d, int $days = 90): array {
    $stock = (float)$d['stock'];
    $min = (float)($d['min_stock'] ?? 0);
    $near = $d['near_expire'] ?? null;
    $flags = [];
    if ($min > 0 && $stock <= $min) $flags[] = '低库存';
    if ($stock <= 0) $flags[] = '缺货';
    if ($near) {
        $left = (int)floor((strtotime($near) - strtotime(date('Y-m-d'))) / 86400);
        if ($left < 0) $flags[] = '已过期';
        elseif ($left <= $days) $flags[] = '近效期' . $left . '天';
    }
    return $flags;
}

/* ============ 处方审核规则库（阶段二第 2 项） ============
 * 只对中药处方条目做规则匹配（十八反/十九畏、用量上限、妊娠禁忌、特殊人群）。
 * 返回 [{code,kind,level,title,detail}]，level=block 的项用于拦截保存。
 * 口径：中药 qty 为每剂克数，一剂一日，故与药典每日用量上限直接比较。 */
function rx_rule_hits(array $items, array $ctx = []): array {
    global $pdo;
    static $rules = null;
    if ($rules === null) {
        $rules = [];
        $rows = $pdo->query('SELECT code, kind, level, title, terms_a, terms_b, max_dose, dose_unit, cond_json, note FROM rx_rules WHERE active=1 ORDER BY id')->fetchAll();
        foreach ($rows as $r) {
            $r['a'] = json_decode((string)$r['terms_a'], true) ?: [];
            $r['b'] = json_decode((string)$r['terms_b'], true) ?: [];
            $r['cond'] = json_decode((string)$r['cond_json'], true) ?: [];
            $rules[] = $r;
        }
    }
    $herbs = [];
    foreach ($items as $it) {
        if (($it['type'] ?? 'western') !== 'chinese') continue;
        $nm = trim((string)($it['name'] ?? ''));
        if ($nm === '') continue;
        $herbs[] = ['name' => $nm, 'qty' => round((float)($it['qty'] ?? 0), 2)];
    }
    if (!$herbs) return [];
    /* 按术语表命中：药名包含术语即算命中（覆盖制/法/姜/清/炒等炮制前缀） */
    $hit = function (array $terms) use ($herbs): array {
        $out = [];
        foreach ($herbs as $h) {
            foreach ($terms as $t) {
                if ($t !== '' && mb_strpos($h['name'], $t) !== false) { $out[$h['name']] = $h['qty']; break; }
            }
        }
        return $out;
    };
    $age = (int)($ctx['age'] ?? 0);
    $pregnant = !empty($ctx['pregnant']);
    $res = [];
    foreach ($rules as $r) {
        if ($r['kind'] === 'pair') {
            $ha = $hit($r['a']); $hb = $hit($r['b']);
            if ($ha && $hb) {
                $res[] = ['code' => $r['code'], 'kind' => 'pair', 'level' => $r['level'], 'title' => $r['title'],
                    'detail' => '同方出现 ' . implode('、', array_keys($ha)) . ' 与 ' . implode('、', array_keys($hb))
                        . ($r['note'] ? '｜' . $r['note'] : '')];
            }
        } elseif ($r['kind'] === 'limit') {
            $h = $hit($r['a']);
            foreach ($h as $nm => $qty) {
                if ($qty > (float)$r['max_dose']) {
                    $res[] = ['code' => $r['code'], 'kind' => 'limit', 'level' => $r['level'], 'title' => $r['title'],
                        'detail' => $nm . ' 每剂 ' . $qty . $r['dose_unit'] . '，超出上限 ' . (float)$r['max_dose'] . $r['dose_unit']
                            . ($r['note'] ? '｜' . $r['note'] : '')];
                    break;
                }
            }
        } elseif ($r['kind'] === 'pregnancy') {
            if (!$pregnant) continue;
            $h = $hit($r['a']);
            if ($h) {
                $res[] = ['code' => $r['code'], 'kind' => 'pregnancy', 'level' => $r['level'], 'title' => $r['title'],
                    'detail' => '妊娠期出现 ' . implode('、', array_keys($h)) . ($r['note'] ? '｜' . $r['note'] : '')];
            }
        } elseif ($r['kind'] === 'special') {
            $c = $r['cond'];
            if (isset($c['age_max']) && ($age <= 0 || $age > (int)$c['age_max'])) continue;
            if (isset($c['age_min']) && ($age <= 0 || $age < (int)$c['age_min'])) continue;
            $h = $hit($r['a']);
            if ($h) {
                $res[] = ['code' => $r['code'], 'kind' => 'special', 'level' => $r['level'], 'title' => $r['title'],
                    'detail' => '患者 ' . $age . ' 岁，方含 ' . implode('、', array_keys($h)) . ($r['note'] ? '｜' . $r['note'] : '')];
            }
        }
    }
    /* 补充规则（煎法/重复/过敏/缺量）与规则表同源汇总：调用方不必区分来源，
     * 保存校验与前端提示都拿这一份结果 */
    return array_merge($res, rx_check_extra($items, $ctx));
}


/* 发药清单构建：按处方逐味展开，中药发药量=每剂量×剂数（与收费口径一致）。
 * 药品字典按名称精确匹配；匹配不到标记 matched=false，由发药动作阻断，避免库存失真。 */
function dispense_build(int $vid): array {
    global $pdo;
    $items = [];
    $st = $pdo->prepare('SELECT id, type, items, doses FROM prescriptions WHERE visit_id=? ORDER BY id');
    $st->execute([$vid]);
    foreach ($st->fetchAll() as $rx) {
        /* 外治处方没有实物药品，进发药单只会被标 matched=false 卡住发药，直接跳过 */
        if ($rx['type'] === 'external') continue;
        $arr = json_decode((string)$rx['items'], true);
        if (!is_array($arr)) continue;
        $doses = $rx['type'] === 'chinese' ? max(1, (int)($rx['doses'] ?: 1)) : 1;
        foreach ($arr as $it) {
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') continue;
            $qty = round((float)($it['qty'] ?? 0) * ($rx['type'] === 'chinese' ? $doses : 1), 2);
            if ($qty <= 0) continue;
            /* 档案匹配：先按条目自带的 drug_id，再按名称。饮片走 herb_archive_get（含炮制前缀/别名
             * 降级，口径与取价同一份），不再只按 name 精确查字典——原先中药条目 91/91 条 drug_id
             * 为空，只按名称查又查不到炮制品，整张方在发药页被标成「无档案」而发不出去。 */
            $d = null;
            if (!empty($it['drug_id'])) {
                $st2 = $pdo->prepare('SELECT id, name, spec, unit, stock FROM drug_dict WHERE id=?');
                $st2->execute([(int)$it['drug_id']]);
                $d = $st2->fetch() ?: null;
            }
            if (!$d) {
                if ($rx['type'] === 'chinese') {
                    $d = herb_archive_get($pdo, $name);
                } else {
                    $st2 = $pdo->prepare('SELECT id, name, spec, unit, stock FROM drug_dict WHERE name=? LIMIT 1');
                    $st2->execute([$name]);
                    $d = $st2->fetch() ?: null;
                }
            }
            /* 够不够按批次可用量判，不按总账 stock 判：扣减扣的是批次，判据必须与扣减同一本账。
             * 两本账不一致时按总账判会出现「药在药柜里、系统说库存不足」（线上柴胡总账 0、
             * 批次实物 300，就诊 43 的柴胡 42 克被拒发）。总账 stock 仍照旧给页面显示，
             * 另给 avail（可发量）与 expired（已过期量）让人看得出差别在哪。 */
            $av = $d ? stock_batch_avail($pdo, (int)$d['id']) : ['valid' => 0.0, 'expired' => 0.0, 'total' => 0.0];
            $items[] = [
                'prescription_id' => (int)$rx['id'],
                'drug_id' => $d ? (int)$d['id'] : null,
                'name' => $name,
                'spec' => $d ? (string)$d['spec'] : '',
                'qty' => $qty,
                'unit' => $d ? (string)$d['unit'] : (string)($it['qty_unit'] ?? ''),
                'stock' => $d ? round((float)$d['stock'], 2) : null,
                'avail' => round($av['valid'], 2),
                'expired' => round($av['expired'], 2),
                'matched' => $d ? true : false,
                'archive' => $d ? (string)($d['name'] ?? '') : '', /* 挂到哪条档案上：降级匹配要让人看得出 */
                'enough' => $d ? ($av['valid'] >= $qty) : false,
            ];
        }
    }
    return $items;
}

/* 三单联动核销（阶段一第 4 项）：处方、收费单、发药单一致性核对。
 * 差异类型：未收费 / 已收费未发药 / 已发药未收费 / 金额不一致（收费后改处方）/ 无处方却发药。
 * 金额不一致按"当前处方应收费"与"已收款金额"比对，用于发现收费后改方导致的账实不符。 */
function reconcile_of(int $vid): array {
    global $pdo;
    $st = $pdo->prepare('SELECT v.id, v.patient_id, v.status, v.pay_status, v.reg_fee, v.total_fee, v.registered_at, p.name, p.phone
        FROM visits v JOIN patients p ON p.id=v.patient_id WHERE v.id=?');
    $st->execute([$vid]);
    $v = $st->fetch();
    if (!$v) return [];
    $st = $pdo->prepare('SELECT id, order_no, total, status, paid_at FROM charge_orders WHERE visit_id=? ORDER BY id DESC LIMIT 1');
    $st->execute([$vid]);
    $ch = $st->fetch() ?: null;
    $st = $pdo->prepare('SELECT id, status, issued_at, returned_at FROM dispense_orders WHERE visit_id=? ORDER BY id DESC LIMIT 1');
    $st->execute([$vid]);
    $dp = $st->fetch() ?: null;
    $st = $pdo->prepare('SELECT COUNT(*) c, COALESCE(SUM(total),0) s FROM prescriptions WHERE visit_id=?');
    $st->execute([$vid]);
    $rx = $st->fetch();
    $should = charge_build_items($vid);
    $diff = [];
    if (!$ch) $diff[] = '未收费';
    elseif ($ch['status'] !== 'paid') $diff[] = '收费单状态「' . $ch['status'] . '」';
    if ($ch && $ch['status'] === 'paid' && !$dp) $diff[] = '已收费未发药';
    if ($dp && $dp['status'] === 'issued' && !$ch) $diff[] = '已发药未收费';
    if ($ch && $ch['status'] === 'paid' && abs((float)$ch['total'] - (float)$should['total']) > 0.01)
        $diff[] = '金额不一致（已收 ' . $ch['total'] . ' / 当前应收 ' . $should['total'] . '）';
    if ($dp && $dp['status'] === 'issued' && (int)$rx['c'] === 0) $diff[] = '无处方却发药';
    return ['visit' => $v, 'charge' => $ch, 'dispense' => $dp,
            'rx' => ['cnt' => (int)$rx['c'], 'total' => round((float)$rx['s'], 2)],
            'should' => $should['total'], 'diff' => $diff];
}

/* 日结口径：收款按 paid_at 归日（含已退费的单——钱确实收过，审计要求发生过即记），
   退费按 refund_at 归日单列，净额 = 收款 − 退费；待收费按建单日统计。 */
function cashier_summary(string $day): array {
    global $pdo;
    $st = $pdo->prepare("SELECT pay_method, COUNT(*) c, COALESCE(SUM(total),0) amt FROM charge_orders
        WHERE status IN ('paid','refunded') AND DATE(paid_at)=? GROUP BY pay_method");
    $st->execute([$day]);
    $by = [];
    $cnt = 0;
    $amt = 0.0;
    foreach ($st->fetchAll() as $r) {
        $by[$r['pay_method']] = ['cnt' => (int)$r['c'], 'amount' => round((float)$r['amt'], 2)];
        $cnt += (int)$r['c'];
        $amt += (float)$r['amt'];
    }
    $st = $pdo->prepare("SELECT COUNT(*) c, COALESCE(SUM(total),0) amt FROM charge_orders WHERE status='refunded' AND DATE(refund_at)=?");
    $st->execute([$day]);
    $rf = $st->fetch() ?: ['c' => 0, 'amt' => 0];
    $st = $pdo->prepare("SELECT COUNT(*) c, COALESCE(SUM(total),0) amt FROM charge_orders WHERE status='pending' AND DATE(created_at)=?");
    $st->execute([$day]);
    $pd = $st->fetch() ?: ['c' => 0, 'amt' => 0];
    return ['orders_cnt' => $cnt, 'amount' => round($amt, 2), 'by_method' => $by,
            'refund_cnt' => (int)$rf['c'], 'refund_amount' => round((float)$rf['amt'], 2),
            'pending_cnt' => (int)$pd['c'], 'pending_amount' => round((float)$pd['amt'], 2),
            'net_amount' => fee_net($amt, (float)$rf['amt'])]; /* 净额=收款-退费，公式单一实现 */
}


/* 患者历史：该患者既往就诊（含诊断摘要） */
function patient_history(int $patient_id, int $exclude_vid = 0): array {
    $st = db()->prepare('SELECT v.id, v.status, v.registered_at, v.finished_at, v.reg_fee, r.diagnosis
        FROM visits v LEFT JOIN opd_records r ON r.visit_id = v.id
        WHERE v.patient_id = ? AND v.id <> ? ORDER BY v.id DESC LIMIT 20');
    $st->execute([$patient_id, $exclude_vid]);
    return clinical_dec_rows($st->fetchAll()); /* 诊断列密文入库 */
}

function queue_timeout_min(): int { return 10; }
function queue_rank(): string { return "FIELD(time_period,'上午','下午'), queue_no ASC, id ASC"; }
/* appt_expire_lazy() 在 lib/appt.php —— 它是"预约事实的修正"，跟联动自检同一类东西，
 * 放库里才能被别的页面与验收脚本单独 require（api.php 是路由，require 它会执行整个入口）。 */
/* 一条预约的可计算状态：叫号已过多久、是否建议过号 */
function queue_row_ext(array $r): array {
    $el = 0;
    if ($r['status'] === 'called' && !empty($r['called_at'])) {
        $el = max(0, (int)round((time() - strtotime((string)$r['called_at'])) / 60));
    }
    $r['elapsed_min'] = $el;
    $r['suggest_noshow'] = ($r['status'] === 'called' && $el >= queue_timeout_min()) ? 1 : 0;
    $r['name_mask'] = queue_mask_name((string)($r['name'] ?? ''));
    return $r;
}

function tag_sync_cache(int $pid): void {
    global $pdo;
    $st = $pdo->prepare("SELECT t.name FROM patient_tag_links l JOIN patient_tags t ON t.id=l.tag_id
        WHERE l.patient_id=? ORDER BY t.category, t.name");
    $st->execute([$pid]);
    $names = array_map(fn($r) => (string)$r['name'], $st->fetchAll());
    $pdo->prepare('UPDATE patients SET tags=? WHERE id=?')->execute([implode(',', $names), $pid]);
}
/* 反向关系：用于从成员视角还原「他是我什么人」 */
function family_inv(string $rel): string {
    $m = ['配偶' => '配偶', '父' => '子女', '母' => '子女', '子' => '父母', '女' => '父母',
        '兄弟姐妹' => '兄弟姐妹', '其他' => '其他'];
    return $m[$rel] ?? '其他';
}

/* ==================== 打印中心（阶段二第 6 项） ====================
 * 单据口径：所有单据金额一律按库内数据重算（处方 price×qty×剂数、收费单实收），
 * 不信任前端传值，保证打印出来的数与收费/发药台账一致。
 * 版式：A4 用于病历/发药单，A5 用于收费收据，小票尺寸用于药袋标签与挂号条；
 * 每种单据自带 window.print 按钮，@media print 下隐藏，可直接另存 PDF。
 */
function print_shell(string $title, string $body, string $pageCss = ''): string {
    return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>' . $title . '</title>
<style>
@page { ' . ($pageCss ?: 'size: A4; margin: 16mm 14mm;') . ' }
body { font: 11pt/1.6 "Songti SC","SimSun",serif; color:#111; margin:0 auto; }
h1 { text-align:center; font-size:16pt; letter-spacing:4px; margin:0 0 2px; }
.sub { text-align:center; font-size:8.5pt; color:#555; border-bottom:1px solid #333; padding-bottom:6px; margin-bottom:10px; }
h2 { font-size:11pt; margin:12px 0 6px; border-left:3px solid #333; padding-left:6px; }
table { width:100%; border-collapse:collapse; margin:4px 0; }
th,td { border:1px solid #666; padding:3px 6px; font-size:9.5pt; text-align:left; }
th { background:#f2f2f2; }
.kv { display:flex; flex-wrap:wrap; gap:4px 18px; font-size:10pt; }
.kv span { min-width:46%; }
.tot { text-align:right; font-size:11pt; font-weight:bold; margin-top:6px; }
.foot { margin-top:14px; border-top:1px dashed #999; padding-top:6px; font-size:8pt; color:#666; }
.noprint { text-align:center; margin:8px 0; }
@media print { .noprint { display:none; } }
.lab { border:1px dashed #333; padding:8px; margin-bottom:8px; page-break-inside:avoid; }
.lab .nm { font-size:13pt; font-weight:bold; }
.lab .li { font-size:9pt; line-height:1.5; }
</style></head><body>
<div class="noprint"><button onclick="window.print()">🖨 打印 / 另存为 PDF</button></div>
' . $body . '
</body></html>';
}
function print_esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
/* 取就诊与患者基础信息（打印各单据共用） */
function print_visit_base(int $vid): array {
    global $pdo;
    /* name_h 是给 print_reg 取号位用的：姓名在库里是密文，拿解出来的明文去 `WHERE name=?`
     * 一条都命中不了（AES-GCM 每次 IV 不同），号位就会退成就诊号——打出来的挂号条是 6547 号
     * 而不是 3 号。这里把盲索引一并取出，让调用方按盲索引匹配。 */
    $st = $pdo->prepare('SELECT v.id, v.reg_fee, v.registered_at, v.status, v.total_fee, v.pay_status, v.doctor_id, v.visit_type,
        p.id pid, p.name, p.name_h, p.gender, p.age, p.phone, p.archive_no, p.allergy
        FROM visits v JOIN patients p ON p.id=v.patient_id WHERE v.id=?');
    $st->execute([$vid]);
    $r = $st->fetch();
    if (!$r) fail('就诊不存在', 404);
    return $r;
}
/* 处方明细（打印发药单/标签共用）：返回 [{type,name,spec,usage,freq,qty,unit,price,doses,line}] */
function print_rx_lines(int $vid): array {
    global $pdo;
    $st = $pdo->prepare('SELECT type, items, doses FROM prescriptions WHERE visit_id=? ORDER BY id');
    $st->execute([$vid]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $items = json_decode((string)$r['items'], true) ?: [];
        $doses = (int)($r['doses'] ?? 0);
        foreach ($items as $it) {
            $qty = (float)($it['qty'] ?? 0);
            $price = (float)($it['price'] ?? 0);
            $line = fee_line_amount($it, (string)$r['type'], $doses); /* 单一实现：中药乘剂数 */
            $out[] = ['type' => (string)$r['type'], 'name' => (string)($it['name'] ?? ''), 'spec' => (string)($it['spec'] ?? ''),
                'usage' => (string)($it['usage'] ?? ''), 'freq' => (string)($it['freq'] ?? ''),
                'qty' => $qty, 'unit' => (string)($it['qty_unit'] ?? ''), 'price' => $price,
                'doses' => $doses, 'note' => (string)($it['note'] ?? ''), 'line' => round($line, 2)];
        }
    }
    return $out;
}


/* ===== 业绩报表（阶段二第 7 项）=====
 * 口径（与 docs/api.md 保持一致，不允许前端自行重算）：
 * - 收入 = visits.total_fee 区间合计（记账口径，含未收款）；净收入 = 收入 - pay_status='refunded' 的合计
 * - 收费明细口径仅统计 charge_orders.status='paid' 且 paid_at 落在区间的单据，与记账口径不等价，两栏并列呈现
 * - 医生名解析：users.username 优先，缺失回退「医生#id」，不编造姓名
 * - 初诊→复诊间隔用同患者就诊时间自连接实现（MySQL 5.7 无窗口函数），只统计区间内发生的初诊
 * - 环比基期为同长度前推区间；基期为 0 时变化率返回 null（不报 ∞）
 */
function doctor_names(): array {
    global $pdo;
    /* 唯一实现移到 lib/labels.php（真名→账号名→医生#id），报表/日报/提成/打印共用一份，
     * 否则同一医生在打印件上写「医生#3」、在日报里写真名、在报表里写账号名。 */
    return labels_doctor_map($pdo);
}
function report_doctor_label(int $uid, array $names): string {
    return labels_doctor($uid, $names);
}
/* 区间参数：非法输入回退「近 30 天」，并强制 from<=to */
function report_range(): array {
    $from = trim((string)($_GET['from'] ?? $_POST['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? $_POST['to'] ?? ''));
    $re = '/^\d{4}-\d{2}-\d{2}$/';
    if (!preg_match($re, $to)) $to = (string)db()->query("SELECT CURDATE()")->fetchColumn();
    if (!preg_match($re, $from)) $from = date('Y-m-d', strtotime($to . ' -29 days'));
    if ($from > $to) { $t = $from; $from = $to; $to = $t; }
    return [$from, $to];
}

/* CSV 输出：不用 fputcsv 是因为它按流写且中文 Excel 需另加 BOM；这里一次性拼好再输出，
 * 同时给 Content-Length，浏览器能显示进度而不是挂成未知大小。 */
/* 公式注入防护：Excel/WPS 打开 CSV 时，以 = + - @ 开头的单元格会被当公式求值，
 * 以制表符/回车开头的会被当特殊值，结果是整格被吞掉或算出个错数，而且不报错。
 * 患者姓名、备注、审计摘要这类自由文本一旦以这些字符开头就中招（例如姓名写成「=1+1」）。
 * 规则：纯数字不处理（-12.50 这种负金额本来就安全，加前缀反而把金额变成文本）；
 * 其余首字符命中危险集时前缀单引号，Excel 按文本标记解析、显示原文。
 * 只做前缀不改内容，导出仍是逐字节可复现的。 */
function csv_cell_guard(string $v): string {
    if ($v === '') return $v;
    /* 数字白名单：整数/小数/负数，含前后空白也放行，避免把金额、年龄、剂数变成文本 */
    if (preg_match('/^\s*-?\d+(?:\.\d+)?\s*$/', $v)) return $v;
    $c = $v[0];
    if ($c === '=' || $c === '+' || $c === '-' || $c === '@' || $c === "\t" || $c === "\r") {
        return "'" . $v;
    }
    return $v;
}
/* 逐格转义：新旧两条导出通道共用同一份实现，否则新旧文件对不上账（审计底稿要能逐字节比对）。
 * 防护在前、转义在后，所有导出（八条通道）都经这里，不存在漏网的一路。 */
function csv_cell_line(array $r): string {
    $cells = [];
    foreach ($r as $c) $cells[] = '"' . str_replace('"', '""', csv_cell_guard((string)$c)) . '"';
    return implode(',', $cells) . "\r\n";
}
/* 一次性输出（小结果集用）：仍在内存拼串，仅适合几百行的场景 */
function csv_send(string $filename, array $rows): void {
    $out = "\xEF\xBB\xBF";
    foreach ($rows as $r) $out .= csv_cell_line($r);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($out));
    echo $out;
    exit;
}
/* 流式输出（全库归档用）：边查边写，不把结果集攒在内存里。
 * 十万级就诊时原实现要同时扛「结果集数组 + 拼串缓冲」两份内存，撞 memory_limit 直接 500；
 * 这里改成逐行吐给客户端，内存只与单行大小有关。 */
function csv_stream_start(string $filename): void {
    /* 关掉所有缓冲层：fpm/nginx 的压缩与缓冲会把「流式」变回「攒完再发」，
     * 十万级时等于又回到内存里拼串，流式就白做了。 */
    while (ob_get_level() > 0) ob_end_clean();
    @ini_set('zlib.output_compression', '0');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Accel-Buffering: no'); /* 让 nginx 不缓存整包 */
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF";
}
function csv_stream_row(array $r): void {
    static $n = 0;
    echo csv_cell_line($r);
    $n++;
    /* 每 500 行刷一次：太密会把 syscall 打满，太稀会让客户端长时间收不到数据 */
    if ($n % 500 === 0) flush();
}
function csv_stream_end(): void { flush(); exit; }
/* 无缓冲查询开关：PDO 默认把整个结果集拉到客户端内存，十万级就诊会直接吃掉几十 MB。
 * 注意：无缓冲期间同一连接上不能再执行其它查询，循环里用到的映射必须先取好。 */
function export_unbuffered(PDO $pdo): void { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); }
function export_buffered(PDO $pdo): void { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); }
/* 导出区间：与 report_range() 的「非法回退近 30 天」不同，导出允许留空表示全量，
 * 否则想做全库归档时会被区间卡住。 */
function export_range(): array {
    $re = '/^\d{4}-\d{2}-\d{2}$/';
    $f = trim((string)($_GET['from'] ?? ''));
    $t = trim((string)($_GET['to'] ?? ''));
    if ($f !== '' && !preg_match($re, $f)) fail('开始日期格式应为 YYYY-MM-DD');
    if ($t !== '' && !preg_match($re, $t)) fail('结束日期格式应为 YYYY-MM-DD');
    if ($f !== '' && $t !== '' && $f > $t) { $x = $f; $f = $t; $t = $x; }
    return [$f, $t];
}
function export_where(array $w, array $args, string $col, string $f, string $t, bool $endOfDay = true): array {
    if ($f !== '') { $w[] = "$col >= ?"; $args[] = $f . ' 00:00:00'; }
    if ($t !== '') { $w[] = "$col <= ?"; $args[] = $t . ($endOfDay ? ' 23:59:59' : ''); }
    return [$w, $args];
}

function report_prev_range(string $from, string $to): array {
    $days = (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
    if ($days < 1) $days = 1;
    $pTo = date('Y-m-d', strtotime($from . ' -1 day'));
    $pFrom = date('Y-m-d', strtotime($pTo . ' -' . ($days - 1) . ' days'));
    return [$pFrom, $pTo];
}
/* 区间聚合：本期与环比基期共用同一 SQL，避免两侧口径漂移 */
/* 口径实现已抽到 lib/report.php（日报、开放 API 共用同一份）。这里只保留原签名，
 * 让既有调用点不用改，同时杜绝"再写一份公式"。 */
function report_agg(string $from, string $to, int $doctorId = 0): array {
    global $pdo;
    return report_agg_pdo($pdo, $from, $to, $doctorId);
}
function report_delta($now, $prev) {
    return report_delta_pdo($now, $prev);
}

/* 拼音简拼转换见 lib/pinyin.php（py_abbr/py_map），由 require 引入，脚本与接口共用同一实现 */
/* ==================== AI 模型端点配置（第八十二章）====================
 * 端点原先写死在 config.php 的 $LLM_ENDPOINTS，换模型/换 key 要登服务器改文件。
 * 现在进 ai_endpoints 表（sort 决定切换顺序、enabled 停用不删行），
 * 管理员在 ai_config.php 页面增删改、一键测连通。表空回退 config.php（升级零断档）。 */
/* 读端点清单：表优先，表空回退 config.php 的 $LLM_ENDPOINTS（口径：升级零断档） */
function ai_endpoint_rows(PDO $pdo): array {
    try {
        $rows = $pdo->query('SELECT id, sort, base, api_key, model, note, enabled FROM ai_endpoints ORDER BY sort, id')->fetchAll();
        if ($rows) return $rows;
    } catch (Throwable $e) { /* 表不存在时走兜底 */ }
    global $LLM_ENDPOINTS;
    $rows = [];
    foreach ($LLM_ENDPOINTS as $i => $ep) {
        $rows[] = ['id' => 0, 'sort' => ($i + 1) * 10, 'base' => $ep['base'], 'api_key' => $ep['key'],
                   'model' => $ep['model'], 'note' => 'config.php 兜底', 'enabled' => 1];
    }
    return $rows;
}
/* 向单个端点发一条 max_tokens=5 的真实请求，返回 [ok, ms, sample, err] */
function ai_endpoint_probe(array $ep, float $timeout = 30): array {
    $t0 = microtime(true);
    $ch = curl_init(rtrim($ep['base'], '/') . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => (int)$timeout, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . ($ep['api_key'] ?? $ep['key'])],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $ep['model'],
            'messages' => [['role' => 'user', 'content' => '只回复一个字：通']],
            'stream' => false, 'max_tokens' => 200, /* 思考型模型（qwen3.6 等）思考链也占 token，5 个不够吐出正文 */
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    $ms = (int)round((microtime(true) - $t0) * 1000);
    if ($res === false || $err !== '') return ['ok' => false, 'ms' => $ms, 'err' => $err ?: '无响应'];
    $j = json_decode($res, true);
    $txt = $j['choices'][0]['message']['content'] ?? null;
    if ($txt === null || $txt === '') return ['ok' => false, 'ms' => $ms, 'err' => '返回格式异常'];
    return ['ok' => true, 'ms' => $ms, 'sample' => mb_substr(trim($txt), 0, 20)];
}

/* ===== 预约挂号（复刻 ABC：就诊前/中/后，患者端公开 + 医生端叫号） ===== */
/* 门店口径：患者端 ?clinic=pzh 切门店，医生配置按门店分键存 appt_settings（doctors=福俭堂 / doctors_pzh=片仔癀），
 * 号源隔离靠 appointments.clinic 过滤——同医生在不同店出诊互不占号。默认 fjt（福俭堂），老链接不断。 */
function appt_clinic_code(): string {
    $c = trim($_POST['clinic'] ?? $_GET['clinic'] ?? '');
    return in_array($c, ['fjt', 'pzh'], true) ? $c : 'fjt';
}
function appt_doctors_key(string $c): string {
    return $c === 'pzh' ? 'doctors_pzh' : 'doctors';
}

switch ($act) {

/* ---------- 八字排盘（施宣赫【太素八部】思路：真太阳时+十神+藏干+纳音+神煞） ---------- */
case 'bazi_paipan': {
    $solar = trim($_REQUEST['solar'] ?? '');
    $time = trim($_REQUEST['time'] ?? '');
    $lon = floatval($_REQUEST['lon'] ?? 120);
    $sex = ($_REQUEST['sex'] ?? 'male') === 'female' ? 'female' : 'male';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $solar) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
        echo json_encode(['ok' => false, 'error' => '日期或时间格式不正确'], JSON_UNESCAPED_UNICODE); exit;
    }
    $cmd = sprintf('python3 %s/bazi_json.py %s %s %s %s 2>&1',
        escapeshellarg(__DIR__ . '/api'),
        escapeshellarg($solar), escapeshellarg($time),
        escapeshellarg((string)$lon), escapeshellarg($sex));
    $raw_lines = @exec($cmd, $out_lines, $ret_code);
    $raw = implode("\n", $out_lines);
    $data = json_decode($raw, true);
    if (!is_array($data) || isset($data['error'])) {
        echo json_encode(['ok' => false, 'error' => $data['error'] ?? '排盘引擎异常'], JSON_UNESCAPED_UNICODE); exit;
    }
    echo json_encode(['ok' => true, 'pan' => $data], JSON_UNESCAPED_UNICODE); exit;
}

case 'xiaming_detail': {
    /* 施宣赫【太素八部】详细测算：一甲子逐年白话披露（含健康/家人），只读不落库 */
    $solar = trim($_REQUEST['solar'] ?? '');
    $time = trim($_REQUEST['time'] ?? '');
    $lon = floatval($_REQUEST['lon'] ?? 120);
    $sex = ($_REQUEST['sex'] ?? 'male') === 'female' ? 'female' : 'male';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $solar) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
        echo json_encode(['ok' => false, 'error' => '日期或时间格式不正确'], JSON_UNESCAPED_UNICODE); exit;
    }
    $cmd = sprintf('python3 %s/xiaming_json.py %s %s %s %s 2>&1',
        escapeshellarg(__DIR__ . '/api'),
        escapeshellarg($solar), escapeshellarg($time),
        escapeshellarg((string)$lon), escapeshellarg($sex));
    @exec($cmd, $out_lines, $ret_code);
    $raw = implode("\n", $out_lines);
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['ok'])) {
        echo json_encode(['ok' => false, 'error' => $data['error'] ?? '详细测算引擎异常'], JSON_UNESCAPED_UNICODE); exit;
    }
    echo json_encode(['ok' => true, 'detail' => $data['detail']], JSON_UNESCAPED_UNICODE); exit;
}

/* ---------- 五运六气/排盘测算记录：保存 / 列表 / 读取快照 ----------
 * 点击测算即落库（出生信息 + 整份 pan JSON 快照）；再打开同一患者自动读取最近一条；
 * 重新测算新增一条，旧记录不覆盖（历史可回看）。 */
case 'wuyun_list': {
    $pid = (int)($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
    if ($pid <= 0) { ok(['records' => []]); }
    $st = $pdo->prepare('SELECT id, patient_id, birth, cal, hour_idx, place, solar, clock, lon, sex, uid, uname, created_at
        FROM wuyun_records WHERE patient_id=? ORDER BY id DESC LIMIT 60');
    $st->execute([$pid]);
    ok(['records' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}
case 'wuyun_get': {
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $pid = (int)($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
    if ($id <= 0) fail('缺少记录 ID');
    $st = $pdo->prepare('SELECT * FROM wuyun_records WHERE id=?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || ($pid > 0 && (int)$r['patient_id'] !== $pid)) fail('测算记录不存在', 404);
    $pan = json_decode((string)$r['pan_json'], true);
    if (!is_array($pan)) fail('测算记录已损坏', 500);
    unset($r['pan_json']);
    ok(['record' => $r, 'pan' => $pan]);
}
case 'wuyun_save': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $birth = trim((string)($_POST['birth'] ?? ''));
    $cal = ($_POST['cal'] ?? 'lunar') === 'solar' ? 'solar' : 'lunar';
    $hourIdx = trim((string)($_POST['hour_idx'] ?? ''));
    $place = trim((string)($_POST['place'] ?? ''));
    $solar = trim((string)($_POST['solar'] ?? ''));
    $clock = trim((string)($_POST['clock'] ?? ''));
    $sex = ($_POST['sex'] ?? 'male') === 'female' ? 'female' : 'male';
    $lon = (float)($_POST['lon'] ?? 120);
    $pan = json_decode((string)($_POST['pan'] ?? ''), true);
    if ($pid <= 0) fail('缺少患者 ID');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $birth) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $solar) || !preg_match('/^\d{2}:\d{2}$/', $clock)) {
        fail('出生信息格式不正确');
    }
    if ($hourIdx !== '' && !preg_match('/^([0-9]|1[0-2])$/', $hourIdx)) fail('出生时辰不正确');
    if (mb_strlen($place) > 50) fail('出生地点过长');
    if (!is_array($pan) || !isset($pan['pillars']) || !is_array($pan['pillars'])) fail('排盘数据不完整');
    /* 快照会原样回填到 HTML 渲染，拒绝含尖括号的字符串（合法排盘数据只有干支/五行/脏腑等汉字与数字） */
    $bad = false;
    array_walk_recursive($pan, function ($v) use (&$bad) {
        if (is_string($v) && (strpos($v, '<') !== false || strpos($v, '>') !== false)) $bad = true;
    });
    if ($bad) fail('排盘数据含非法字符');
    $raw = json_encode($pan, JSON_UNESCAPED_UNICODE);
    if ($raw === false || strlen($raw) > 262144) fail('排盘数据过大');
    $chk = $pdo->prepare('SELECT 1 FROM patients WHERE id=?');
    $chk->execute([$pid]);
    if (!$chk->fetchColumn()) fail('患者不存在', 404);
    $u = current_user();
    $st = $pdo->prepare('INSERT INTO wuyun_records
        (patient_id, birth, cal, hour_idx, place, solar, clock, lon, sex, pan_json, uid, uname)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$pid, $birth, $cal, $hourIdx, $place, $solar, $clock, $lon, $sex, $raw, (int)$u['uid'], (string)$u['username']]);
    ok(['id' => (int)$pdo->lastInsertId()]);
}

case 'wuyun_del': {
    require_perm('patient_edit');
    $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    $pid = (int)($_POST['patient_id'] ?? $_GET['patient_id'] ?? 0);
    if ($id <= 0 || $pid <= 0) fail('缺少记录 ID');
    $st = $pdo->prepare('DELETE FROM wuyun_records WHERE id=? AND patient_id=?');
    $st->execute([$id, $pid]);
    if (!$st->rowCount()) fail('记录不存在或无权删除', 404);
    ok(['id' => $id]);
}
/* ---------- 拉取增量（轮询同步） ---------- */
case 'poll': {
    $cid = (int)($_GET['case_id'] ?? 0);
    check_owner($cid);
    $lastMsg = (int)($_GET['last_msg'] ?? 0);
    $lastImg = (int)($_GET['last_img'] ?? 0);
    $recVer  = (int)($_GET['rec_ver'] ?? 0);

    $msgs = $pdo->prepare('SELECT id, role, content, created_at FROM messages WHERE case_id=? AND id>? AND role<>"system" ORDER BY id');
    $msgs->execute([$cid, $lastMsg]);

    $imgs = $pdo->prepare('SELECT id, path, type, ai_result, created_at FROM images WHERE case_id=? AND id>? ORDER BY id');
    $imgs->execute([$cid, $lastImg]);

    /* 病历正文是密文入库的，给前端之前必须解密——漏一处前端就会看到一长串 enc:v1: 的 base64 */
    $rec = $pdo->prepare('SELECT id, content_md, archived, UNIX_TIMESTAMP(updated_at) AS ver FROM records WHERE case_id=?');
    $rec->execute([$cid]);
    $recRow = $rec->fetch();

    ok([
        'messages' => $msgs->fetchAll(),
        'images'   => $imgs->fetchAll(),
        /* 解不开时给占位提示而不是空串：空串会让医生以为病历被清空了 */
        'record'   => ($recRow && (int)$recRow['ver'] > $recVer) ? ['content_md' => crypt_dec_or((string)$recRow['content_md']), 'ver' => (int)$recRow['ver'], 'archived' => (int)$recRow['archived']] : null,
        'preset'   => array_map('q_text', preset_list($cid)),
    ]);
}

/* ---------- 发送消息 + AI 回复 ---------- */
case 'send': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $text = trim($_POST['text'] ?? '');
    if ($text === '' && empty($_POST['preset_index'])) fail('内容为空');
    $body = $text;
    if (isset($_POST['preset_index']) && $_POST['preset_index'] !== '') {
        $i = (int)$_POST['preset_index'];
        $list = preset_list($cid);
        if (isset($list[$i])) $body = q_text($list[$i]) . ($text !== '' ? "\n（医生补充：" . $text . "）" : '');
    }
    if ($body === '') fail('内容为空');
    $pdo->prepare('INSERT INTO messages (case_id, role, content) VALUES (?,?,?)')->execute([$cid, 'user', $body]);
    $mid = (int)$pdo->lastInsertId();

    // 组装上下文（最近 30 条 + 图片摘要）
    $hist = $pdo->prepare('SELECT role, content FROM messages WHERE case_id=? ORDER BY id DESC LIMIT 30');
    $hist->execute([$cid]);
    $ctx = array_reverse($hist->fetchAll());
    $imgRes = $pdo->prepare('SELECT type, ai_result FROM images WHERE case_id=? AND ai_result IS NOT NULL AND ai_result<>"" ');
    $imgRes->execute([$cid]);
    foreach ($imgRes->fetchAll() as $im) {
        $ctx[] = ['role' => 'system', 'content' => "（患者图片资料[{$im['type']}]解析：{$im['ai_result']}）"];
    }
    $reply = llm_chat($ctx, 120);
    if ($reply === null) $reply = '（AI 服务暂不可用（上游模型离线中，数据已保留；恢复后功能自动生效）。已记录本次对话。）';
    $pdo->prepare('INSERT INTO messages (case_id, role, content) VALUES (?,?,?)')->execute([$cid, 'assistant', $reply]);
    ok(['user_id' => $mid, 'reply' => $reply]);
}

/* ---------- 上传图片 ---------- */
case 'upload': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $type = $_POST['type'] ?? '其他';
    if (!in_array($type, ['面色', '舌苔', '化验单', '其他'])) $type = '其他';
    if (empty($_FILES['files'])) fail('没有文件');
    // 归一化：字段名为 files（非 files[]）时各键是标量，转成单元素数组，避免 foreach 产生 PHP Warning
    foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $k) {
        if (isset($_FILES['files'][$k]) && !is_array($_FILES['files'][$k])) {
            $_FILES['files'][$k] = [$_FILES['files'][$k]];
        }
    }
    $dir = __DIR__ . '/uploads/case_' . $cid;
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $out = [];
    foreach ($_FILES['files']['name'] as $i => $n) {
        if ($_FILES['files']['error'][$i] !== UPLOAD_ERR_OK) continue;
        // 真实图片类型校验（防伪装上传），保留扩展名白名单
        $check = @getimagesize($_FILES['files']['tmp_name'][$i]);
        if ($check === false) fail('非有效图片文件');
        $tmp = $_FILES['files']['tmp_name'][$i];
        $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic'])) $ext = 'jpg';
        $name = 'c' . $cid . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . '/' . $name)) continue;
        $rel = 'uploads/case_' . $cid . '/' . $name;
        $pdo->prepare('INSERT INTO images (case_id, path, type) VALUES (?,?,?)')->execute([$cid, $rel, $type]);
        $out[] = ['id' => (int)$pdo->lastInsertId(), 'path' => $rel, 'type' => $type];
    }
    if (!$out) fail('上传失败');
    ok(['images' => $out]);
}

/* ---------- AI 解析图片 ---------- */
case 'ai_image': {
    $iid = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM images WHERE id=?'); $st->execute([$iid]);
    $img = $st->fetch(); if (!$img) fail('图片不存在', 404);
    check_owner((int)$img['case_id']);
    $abs = __DIR__ . '/' . $img['path'];
    if (!is_file($abs)) fail('文件丢失', 404);
    $data = base64_encode(file_get_contents($abs));
    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    $mime = $ext === 'png' ? 'image/png' : ($ext === 'gif' ? 'image/gif' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg'));

    global $IMAGE_PROMPTS;
    $type = $img['type'];
    $prompt = $IMAGE_PROMPTS[$type] ?? $IMAGE_PROMPTS['其他'];

    global $LLM_ENDPOINTS;
    $result = null; $err = '';
    foreach ($LLM_ENDPOINTS as $ep) {
        $ch = curl_init(rtrim($ep['base'], '/') . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $ep['key']],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $ep['model'],
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,$data"]],
                    ],
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $res = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($res !== false) {
            $j = json_decode($res, true);
            if (!empty($j['choices'][0]['message']['content'])) { $result = $j['choices'][0]['message']['content']; break; }
        }
    }
    if ($result === null) fail('AI 解析失败：' . ($err ?: '模型不可用'), 502);
    $pdo->prepare('UPDATE images SET ai_result=? WHERE id=?')->execute([$result, $iid]);
    ok(['id' => $iid, 'ai_result' => $result]);
}

/* ---------- AI 整理病案 ---------- */
case 'record': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $msgs = $pdo->prepare('SELECT role, content FROM messages WHERE case_id=? AND role<>"system" ORDER BY id');
    $msgs->execute([$cid]);
    $dialog = '';
    foreach ($msgs->fetchAll() as $m) $dialog .= ($m['role'] === 'user' ? '【医生】' : '【AI】') . $m['content'] . "\n";

    $imgs = $pdo->prepare('SELECT type, ai_result FROM images WHERE case_id=? AND ai_result IS NOT NULL AND ai_result<>""');
    $imgs->execute([$cid]);
    $imgTxt = '';
    foreach ($imgs->fetchAll() as $im) $imgTxt .= "· [{$im['type']}] {$im['ai_result']}\n";

    $case = $pdo->prepare('SELECT * FROM cases WHERE id=?'); $case->execute([$cid]);
    $c = $case->fetch();
    $prompt = medical_record_prompt($c, $dialog, $imgTxt);
    $r = llm_chat([['role' => 'user', 'content' => $prompt]], 240);
    if ($r === null) fail('AI 服务暂不可用（上游模型离线中，数据已保留；恢复后功能自动生效）', 502);
    $pdo->prepare('INSERT INTO records (case_id, content_md) VALUES (?,?) ON DUPLICATE KEY UPDATE content_md=VALUES(content_md)')
        ->execute([$cid, crypt_enc($r)]);
    ok(['content_md' => $r]);
}

/* ---------- 保存编辑病案 ----------
 * 走 emr_save_draft：每次保存都进哈希链（修改留痕），归档/签名后拒改。
 * 原先这里直接覆盖 records，改了什么、谁改的、什么时候改的全都留不下。 */
case 'record_save': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $md = $_POST['content_md'] ?? '';
    $u = current_user();
    try {
        $res = emr_save_draft($pdo, $cid, (string)$md, $u['uid'], $u['username'], (string)($_POST['note'] ?? ''));
    } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['ver' => time(), 'emr_id' => $res['emr_id'], 'content_hash' => $res['content_hash']]);
}

/* ---------- 规则引擎校验 ---------- */
case 'validate': {
    $cid = (int)($_GET['case_id'] ?? $_POST['case_id'] ?? 0);
    check_owner($cid);
    $st = $pdo->prepare('SELECT content_md, is_signed, archived FROM records WHERE case_id=?'); $st->execute([$cid]);
    $rec = $st->fetch();
    $mdPlain = $rec ? (string)(crypt_dec((string)($rec['content_md'] ?? '')) ?? '') : '';
    if (!$rec || trim($mdPlain) === '') fail('尚无病历草稿', 404);
    $parsed = parse_record($mdPlain);
    $res = validate_record($parsed);
    ok([
        'parsed' => [
            'chief_complaint' => $parsed['chief_complaint'],
            'present_illness' => $parsed['present_illness'],
            'tongue' => $parsed['tongue'],
            'pulse' => $parsed['pulse'],
            'syndrome' => $parsed['syndrome'],
            'drugs' => $parsed['drugs'],
            'pregnant' => !empty($parsed['pregnant']),
        ],
        'errors' => $res['errors'],
        'warnings' => $res['warnings'],
        'signed' => (bool)$rec['is_signed'],
        'archived' => (bool)$rec['archived'],
    ]);
}

/* ---------- EMR 防篡改归档（追加式，仅 INSERT） ----------
 * 走 emr_commit：已归档拒重复归档（重复归档会白占一条链），归档即锁定。 */
case 'commit_emr': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $u = current_user();
    try { $res = emr_commit($pdo, $cid, $u['uid'], $u['username'], (string)($_POST['note'] ?? '')); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    /* 归档事件：第三方（HIS/病案室/保险）靠这条做归档同步，带上链哈希便于对方核对 */
    webhook_emit_safe($pdo, 'emr.committed', ['case_id' => $cid, 'emr_id' => (int)($res['emr_id'] ?? 0),
        'content_hash' => (string)($res['content_hash'] ?? ''), 'uid' => (int)$u['uid']]);
    ok($res);
}

/* ---------- EMR 哈希链完整性验证 ---------- */
case 'verify_emr': {
    $cid = (int)($_GET['case_id'] ?? 0);
    check_owner($cid);
    $u = current_user();
    $r = emr_verify_chain($pdo, $cid);
    emr_access($pdo, $cid, 'verify', $u['uid'], $u['username'], $r['valid'], $r['valid'] ? '链完整' : ('断在 #' . $r['broken_at']));
    ok($r);
}

/* ---------- 病历合规状态（归档/签名/版本数/锁原因） ---------- */
case 'emr_state': {
    $cid = (int)($_GET['case_id'] ?? 0);
    check_owner($cid);
    $u = current_user();
    $st = emr_state($pdo, $cid);
    emr_access($pdo, $cid, 'view', $u['uid'], $u['username']);
    $st['actions'] = emr_action_map();
    $st['access'] = emr_recent_access($pdo, $cid);
    ok($st);
}

/* ---------- 病历版本列表（修改留痕逐条） ---------- */
case 'emr_versions': {
    $cid = (int)($_GET['case_id'] ?? 0);
    check_owner($cid);
    ok(['case_id' => $cid, 'rows' => emr_versions($pdo, $cid),
        'signatures' => emr_signatures($pdo, $cid), 'actions' => emr_action_map()]);
}

/* ---------- 电子签名 ----------
 * 校验快照由服务端自己跑一遍规则生成，不取前端传值——前端传的快照可能被改，
 * 而签名要证明的正是"签名那一刻病历是合规的"。 */
case 'emr_sign': {
    require_perm('emr_sign');
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $u = current_user();
    $st = $pdo->prepare('SELECT content_md FROM records WHERE case_id=? LIMIT 1'); $st->execute([$cid]);
    $md = crypt_dec_or((string)($st->fetchColumn() ?: ''), '');
    $parsed = parse_record($md);
    $chk = validate_record($parsed, !empty($parsed['pregnant']));
    $snapshot = ['errors' => $chk['errors'], 'warnings' => $chk['warnings'], 'at' => date('Y-m-d H:i:s')];
    try {
        $res = emr_sign($pdo, $cid, $u['uid'], $u['username'], (string)($_POST['signer_name'] ?? ''),
            (string)($_POST['sign_path'] ?? ''), $snapshot);
    } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($res + ['state' => emr_state($pdo, $cid)]);
}

case 'emr_revoke_sign': {
    require_perm('emr_sign');
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $u = current_user();
    try { $res = emr_revoke_sign($pdo, $cid, $u['uid'], $u['username'], (string)($_POST['reason'] ?? '')); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($res + ['state' => emr_state($pdo, $cid)]);
}

/* ---------- 解锁修订（归档后要改，必须先解锁并写明原因） ---------- */
case 'emr_reopen': {
    require_perm('emr_sign');
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $u = current_user();
    try { $res = emr_reopen($pdo, $cid, $u['uid'], $u['username'], (string)($_POST['reason'] ?? '')); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($res + ['state' => emr_state($pdo, $cid)]);
}

/* ============ 卫健监管上报（诊所化监管平台对接） ============ */
case 'reg_metrics': {
    require_perm('reg_view');
    $from = trim((string)($_GET['from'] ?? date('Y-m-01')));
    $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
    try { $m = reg_metrics($pdo, $from, $to); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['from' => $m['from'], 'to' => $m['to'], 'days' => $m['days'], 'rows' => $m['rows'], 'total' => $m['total'],
        'metrics' => reg_metric_map(), 'org_code' => reg_org_code(), 'statuses' => reg_status_map()]);
}
case 'reg_report': {
    require_perm('reg_edit');
    $from = trim((string)($_POST['from'] ?? ''));
    $to = trim((string)($_POST['to'] ?? ''));
    $u = current_user();
    try { $r = reg_report($pdo, $from, $to, $u['uid'], $u['username'], (string)($_POST['note'] ?? '')); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['report' => $r, 'statuses' => reg_status_map()]);
}
case 'reg_list': {
    require_perm('reg_view');
    ok(['rows' => reg_list($pdo, (int)($_GET['limit'] ?? 60)), 'statuses' => reg_status_map(),
        'metrics' => reg_metric_map(), 'org_code' => reg_org_code()]);
}
case 'reg_recon': {
    require_perm('reg_view');
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) fail('缺批次');
    try { $recon = reg_reconcile($pdo, $id); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok(['recon' => $recon, 'metrics' => reg_metric_map()]);
}
case 'reg_stats': {
    require_perm('reg_view');
    $from = trim((string)($_GET['from'] ?? date('Y-m-01')));
    $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) fail('日期格式错误');
    ok(['from' => $from, 'to' => $to, 'stats' => reg_stats($pdo, $from, $to), 'statuses' => reg_status_map()]);
}

/* ============ 药品知识库（说明书检索与维护） ============ */
case 'kb_search': {
    require_perm('kb_view');
    $kw = trim((string)($_GET['kw'] ?? ''));
    $cat = trim((string)($_GET['cat'] ?? ''));
    ok(['kw' => $kw, 'cat' => $cat, 'rows' => kb_search($pdo, $kw, $cat, (int)($_GET['limit'] ?? 50)),
        'cats' => kb_cat_map(), 'fields' => kb_fields(), 'stats' => kb_stats($pdo)]);
}
case 'kb_get': {
    require_perm('kb_view');
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) fail('缺条目');
    try { $r = kb_get($pdo, $id); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok(['row' => $r, 'fields' => kb_fields(), 'cats' => kb_cat_map()]);
}
/* 开方时只有药名：按名称取说明书，并把同名其它规格列出来（避免看到别的规格的禁忌） */
case 'kb_by_name': {
    require_perm('kb_view');
    $name = trim((string)($_GET['name'] ?? ''));
    $spec = trim((string)($_GET['spec'] ?? '')); /* 开方时药名里带规格，指定规格可精确命中 */
    try { $r = kb_by_name($pdo, $name, $spec); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['fields' => kb_fields()]);
}
case 'kb_save': {
    require_perm('kb_edit');
    $u = current_user();
    try { $r = kb_save($pdo, $_POST, $u['uid'], $u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['row' => $r]);
}
case 'kb_seed': {
    require_perm('kb_edit');
    $u = current_user();
    ok(kb_seed($pdo, $u['uid'], $u['username']) + ['stats' => kb_stats($pdo)]);
}
case 'kb_import': {
    require_perm('kb_edit');
    $u = current_user();
    try { $r = kb_import_csv($pdo, (string)($_POST['csv'] ?? ''), $u['uid'], $u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['stats' => kb_stats($pdo)]);
}
case 'kb_stats': {
    require_perm('kb_view');
    ok(['stats' => kb_stats($pdo), 'uncovered' => kb_uncovered($pdo, 60),
        'cats' => kb_cat_map(), 'headers' => kb_csv_headers()]);
}

/* ---------- 连锁多门店（门店档案 / 当前门店 / 跨店汇总） ----------
 * 口径：门店编码唯一（监管与医保按编码区分门店）；切换门店受归属限制（admin 例外）；
 * 收入与报表同口径（done 就诊的 total_fee 求和），不按收费单求和。 */
case 'clinic_list': {
    require_perm('clinic_view');
    $cur = chain_current($pdo);
    ok(['rows' => chain_list($pdo), 'current' => $cur, 'users' => chain_users($pdo),
        'statuses' => chain_status_map(), 'kinds' => chain_kind_map(),
        'stats' => chain_stats($pdo)]);
}
case 'clinic_get': {
    require_perm('clinic_view');
    $id = (int)($_GET['id'] ?? 0);
    try { $r = chain_get($pdo, $id); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok(['row' => $r, 'statuses' => chain_status_map(), 'kinds' => chain_kind_map()]);
}
case 'clinic_save': {
    require_perm('clinic_edit');
    $u = current_user();
    try { $r = chain_save($pdo, $_POST, $u['uid'], $u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['row' => $r, 'stats' => chain_stats($pdo)]);
}
case 'clinic_switch': {
    require_perm('clinic_view');
    $u = current_user();
    $id = (int)($_POST['id'] ?? 0);
    try { $r = chain_switch($pdo, $id, (string)$u['role']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['current' => $r]);
}
case 'clinic_stats': {
    require_perm('clinic_view');
    ok(chain_stats($pdo) + ['current' => chain_current($pdo)]);
}
case 'clinic_overview': {
    require_perm('clinic_view');
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    if ($from === '') $from = date('Y-m-01');
    if ($to === '') $to = date('Y-m-d');
    try { $r = chain_overview($pdo, $from, $to); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r);
}
case 'clinic_assign': {
    require_perm('clinic_edit');
    $uid2 = (int)($_POST['uid'] ?? 0);
    $cid = (int)($_POST['clinic_id'] ?? 0);
    try { $r = chain_assign_user($pdo, $uid2, $cid); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['users' => chain_users($pdo)]);
}

/* ---------- 业务事件回调与开放 API ----------
 * 回调是旁路：投递异常不影响业务（emit 内部已 try/catch）；密钥只存哈希，明文只在创建时返回一次。 */
case 'webhook_stats': {
    require_perm('webhook_view');
    ok(['stats' => wh_stats($pdo), 'subs' => wh_sub_list($pdo), 'keys' => api_key_list($pdo),
        'logs' => wh_logs($pdo, 100), 'events' => webhook_events()]);
}
case 'webhook_sub_save': {
    require_perm('webhook_edit');
    $u = current_user();
    try { $r = wh_sub_save($pdo, $_POST, $u['uid'], $u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['row' => $r, 'subs' => wh_sub_list($pdo)]);
}
case 'webhook_sub_delete': {
    require_perm('webhook_edit');
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺订阅 id');
    wh_sub_delete($pdo, $id);
    ok(['subs' => wh_sub_list($pdo)]);
}
case 'webhook_deliver': {
    require_perm('webhook_edit');
    $id = (int)($_POST['id'] ?? 0);
    try { $r = wh_deliver($pdo, $id); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok($r + ['stats' => wh_stats($pdo)]);
}
case 'webhook_drain': {
    require_perm('webhook_edit');
    ok(wh_drain($pdo, (int)($_POST['limit'] ?? 20)) + ['stats' => wh_stats($pdo)]);
}
case 'webhook_key_create': {
    require_perm('webhook_edit');
    $u = current_user();
    $scopes = array_filter(array_map('trim', explode(',', (string)($_POST['scopes'] ?? ''))));
    try { $k = api_key_create($pdo, (string)($_POST['name'] ?? ''), $scopes, $u['uid'], $u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['key' => $k, 'keys' => api_key_list($pdo)]);
}
case 'webhook_key_revoke': {
    require_perm('webhook_edit');
    $id = (int)($_POST['id'] ?? 0);
    api_key_revoke($pdo, $id);
    ok(['keys' => api_key_list($pdo)]);
}

/* ---------- 经营日报：生成/留档/推送/配置 ---------- */
case 'daily_list': {
    require_perm('daily_view');
    ok(['rows' => dr_list($pdo, (int)($_GET['limit'] ?? 60)), 'settings' => dr_settings($pdo),
        'today' => date('Y-m-d'), 'yesterday' => date('Y-m-d', strtotime('-1 day'))]);
}
case 'daily_get': {
    require_perm('daily_view');
    $date = trim((string)($_GET['date'] ?? ''));
    if ($date === '') $date = date('Y-m-d', strtotime('-1 day'));
    $r = dr_get($pdo, $date);
    if (!$r) fail('该日期还没有日报：' . $date, 404);
    ok(['row' => $r, 'settings' => dr_settings($pdo)]);
}
/* 生成是幂等的：同一天重复生成覆盖同一份（date 唯一键），不堆重复记录 */
case 'daily_build': {
    require_perm('daily_push');
    $u = current_user();
    $date = trim((string)($_POST['date'] ?? ''));
    if ($date === '') $date = date('Y-m-d', strtotime('-1 day'));
    try { $d = dr_build($pdo, $date); $row = dr_save($pdo, $d, $u['uid'], $u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['row' => $row, 'data' => $d, 'rows' => dr_list($pdo, 60)]);
}
case 'daily_push': {
    require_perm('daily_push');
    $u = current_user();
    $date = trim((string)($_POST['date'] ?? ''));
    if ($date === '') $date = date('Y-m-d', strtotime('-1 day'));
    try { $r = dr_push($pdo, $date, $u['uid'], $u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok($r + ['rows' => dr_list($pdo, 60)]);
}
case 'daily_setting_save': {
    require_perm('daily_push');
    try { $s = dr_settings_save($pdo, $_POST); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['settings' => $s]);
}
case 'daily_stats': {
    require_perm('daily_view');
    $cnt = (int)$pdo->query('SELECT COUNT(*) FROM daily_reports')->fetchColumn();
    $st = $pdo->query("SELECT COUNT(*) FROM daily_reports WHERE push_ok=1");
    $pushed = (int)$st->fetchColumn();
    $st = $pdo->query('SELECT MAX(date) FROM daily_reports');
    $last = (string)($st->fetchColumn() ?: '');
    ok(['stats' => ['cnt' => $cnt, 'pushed' => $pushed, 'last_date' => $last], 'settings' => dr_settings($pdo),
        'due' => dr_due($pdo)]);
}

/* ---------- AI 舌诊（拍照 → 结构化 → 写入病历） ---------- */
case 'tongue_stats': {
    require_perm('tongue_view');
    $r = $pdo->query("SELECT COUNT(*) cnt, SUM(adopted=1) adopted, SUM(syndrome<>'') synd FROM tongue_dx")->fetch() ?: [];
    foreach (['cnt', 'adopted', 'synd'] as $k) $r[$k] = (int)($r[$k] ?? 0);
    ok(['stats' => $r, 'dict' => tongue_dict(), 'hints' => tongue_hints(),
        'rows' => tongue_list($pdo, (int)($_GET['visit_id'] ?? 0), (int)($_GET['patient_id'] ?? 0), 50)]);
}
/* 拍照识别：上传舌象照片 → 视觉模型 → 结构化字段（不落库，由前端让医生确认后再保存） */
case 'tongue_analyze': {
    require_perm('tongue_edit');
    if (empty($_FILES['photo'])) fail('没有上传舌象照片');
    if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) fail('上传失败（错误码 ' . $_FILES['photo']['error'] . '）');
    $tmp = $_FILES['photo']['tmp_name'];
    if (@getimagesize($tmp) === false) fail('非有效图片文件');
    $dir = __DIR__ . '/uploads/tongue';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) $ext = 'jpg';
    $name = 't_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($tmp, $dir . '/' . $name)) fail('保存舌象照片失败');
    $rel = 'uploads/tongue/' . $name;
    $raw = tongue_llm_vision(tongue_prompt(), $dir . '/' . $name);
    if ($raw === null) {
        /* 模型不可用不能挡住医生：把照片存下来，先让医生手填，回头再识别 */
        ok(['image_path' => $rel, 'structured' => null, 'ai_raw' => '',
            'note' => 'AI 服务暂不可用，照片已保存，可先手工填写舌象']);
    }
    try { $st = tongue_parse($raw); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 502); }
    ok(['image_path' => $rel, 'structured' => $st, 'ai_raw' => $raw]);
}
case 'tongue_save': {
    require_perm('tongue_edit');
    $u = current_user();
    $d = $_POST;
    /* 医生可以在前端修正 AI 结果后再保存：以提交的字段为准，ai_raw 留原始输出 */
    try { $row = tongue_save($pdo, $d, $u['uid'], $u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['row' => $row]);
}
case 'tongue_adopt': {
    require_perm('tongue_edit');
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺舌诊记录 id');
    try { $r = tongue_adopt($pdo, $id); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r);
}

/* ---------- 检验结构化（按项目录结果 + 自动判读 + 摘要进病历） ---------- */
case 'lab_stats': {
    require_perm('lab_view');
    ok(['stats' => lab_stats($pdo), 'cats' => lab_cats($pdo), 'items' => lab_items($pdo),
        'rows' => lab_list($pdo, (int)($_GET['visit_id'] ?? 0), (int)($_GET['patient_id'] ?? 0), 300),
        'summary' => lab_summary($pdo, (int)($_GET['visit_id'] ?? 0), (int)($_GET['patient_id'] ?? 0))]);
}
case 'lab_save': {
    require_perm('lab_edit');
    $u = current_user();
    /* items 走 JSON 字符串（前端一次提交多项，表单键太多不适合逐个传） */
    $items = json_decode((string)($_POST['items'] ?? ''), true);
    if (!is_array($items)) fail('items 必须是 JSON 数组');
    $d = ['visit_id' => (int)($_POST['visit_id'] ?? 0), 'patient_id' => (int)($_POST['patient_id'] ?? 0),
        'lab_name' => (string)($_POST['lab_name'] ?? ''), 'tested_at' => (string)($_POST['tested_at'] ?? ''), 'items' => $items];
    try { $r = lab_save($pdo, $d, $u['uid'], $u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['stats' => lab_stats($pdo), 'summary' => lab_summary($pdo, (int)$d['visit_id'], (int)$d['patient_id'])]);
}
case 'lab_delete': {
    require_perm('lab_edit');
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺结果 id');
    $pdo->prepare('DELETE FROM lab_results WHERE id=?')->execute([$id]);
    ok(['stats' => lab_stats($pdo)]);
}
case 'lab_adopt': {
    require_perm('lab_edit');
    $vid = (int)($_POST['visit_id'] ?? 0);
    try { $r = lab_adopt($pdo, $vid); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r);
}

/* ---------- 营销触达（人群筛选 → 批量触达 → 到店归因） ---------- */
case 'mkt_stats': {
    require_perm('mkt_view');
    ok(['stats' => mkt_stats($pdo), 'campaigns' => mkt_campaigns($pdo, 100), 'rules' => mkt_rules($pdo),
        'channels' => mkt_channels(), 'org' => mkt_org_name()]);
}
/* 人群预览：给条件，回人数 + 前几条渲染效果（发之前先看看会发给谁、长什么样） */
case 'mkt_preview': {
    require_perm('mkt_view');
    $aud = json_decode((string)($_POST['audience'] ?? ($_GET['audience'] ?? '')), true);
    if (!is_array($aud)) $aud = [];
    $tpl = trim((string)($_POST['template'] ?? ($_GET['template'] ?? '')));
    $cnt = mkt_audience_count($pdo, $aud);
    $rows = $cnt > 0 ? mkt_audience_rows($pdo, $aud, 5) : [];
    $sample = [];
    foreach ($rows as $r) {
        $sample[] = ['name' => $r['name'], 'phone' => $r['phone'], 'cnt' => (int)$r['cnt'],
            'fee' => (float)$r['fee'], 'gap' => $r['last_at'] ? (int)floor((strtotime(date('Y-m-d')) - strtotime(substr((string)$r['last_at'], 0, 10))) / 86400) : null,
            'content' => $tpl !== '' ? mkt_render($tpl, $r) : ''];
    }
    ok(['count' => $cnt, 'sample' => $sample]);
}
case 'mkt_save': {
    require_perm('mkt_edit');
    $u = current_user();
    $d = $_POST;
    if (isset($d['audience']) && !is_array($d['audience'])) $d['audience'] = json_decode((string)$d['audience'], true) ?: [];
    try { $r = mkt_campaign_save($pdo, $d, $u['uid'], $u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['stats' => mkt_stats($pdo), 'campaigns' => mkt_campaigns($pdo, 100)]);
}
case 'mkt_run': {
    require_perm('mkt_edit');
    $u = current_user();
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺活动 id');
    try { $r = mkt_run($pdo, $id, $u['uid'], $u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['stats' => mkt_stats($pdo), 'campaigns' => mkt_campaigns($pdo, 100)]);
}
case 'mkt_get': {
    require_perm('mkt_view');
    $id = (int)($_GET['id'] ?? 0);
    try { $r = mkt_get($pdo, $id, (int)($_GET['limit'] ?? 300)); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok($r);
}
case 'mkt_cancel': {
    require_perm('mkt_edit');
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺活动 id');
    try { $r = mkt_cancel($pdo, $id); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok($r + ['stats' => mkt_stats($pdo), 'campaigns' => mkt_campaigns($pdo, 100)]);
}
case 'mkt_push': {
    require_perm('mkt_edit');
    $u = current_user();
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺活动 id');
    try { $r = mkt_push_batch($pdo, $id, $u['uid'], $u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['stats' => mkt_stats($pdo), 'campaigns' => mkt_campaigns($pdo, 100)]);
}
case 'mkt_attr': {
    require_perm('mkt_edit');
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺活动 id');
    try { $r = mkt_attr($pdo, $id, (int)($_POST['window'] ?? 30)); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['stats' => mkt_stats($pdo), 'campaigns' => mkt_campaigns($pdo, 100)]);
}
case 'mkt_rule_save': {
    require_perm('mkt_edit');
    try { $r = mkt_rule_save($pdo, $_POST); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r);
}
case 'mkt_auto': {
    require_perm('mkt_edit');
    $u = current_user();
    ok(['result' => mkt_auto_scan($pdo, $u['uid'], $u['username']), 'stats' => mkt_stats($pdo), 'campaigns' => mkt_campaigns($pdo, 100)]);
}
/* 导出待发队列 CSV：短信/微信交给服务商（导出即视为交付，目标标记已发并写明由服务商发送） */
case 'mkt_export': {
    require_perm('mkt_view');
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) fail('缺活动 id');
    $st = $pdo->prepare('SELECT * FROM mkt_campaigns WHERE id=?');
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) fail('活动不存在', 404);
    $rows = mkt_export_rows($pdo, $id, true);
    /* 走统一 CSV 通道（csv_stream_*）：与就诊/患者/收费导出同一份转义实现。
       原先这里用 fputcsv，只在必要时加引号，而其它导出逐格都加引号——同一批数据两套字节，
       审计底稿逐字节比对时对不上。 */
    csv_stream_start('mkt_' . $id . '_' . date('Ymd_His') . '.csv');
    csv_stream_row(['手机号', '姓名', '正文', '渠道', '活动']);
    foreach ($rows as $r) csv_stream_row([$r['phone'], $r['name'], $r['content'], mkt_channel_cn((string)$c['channel']), $c['name']]);
    csv_stream_end();
}

/* ---------- 业绩提成（规则 → 月度核算 → 审核发放） ---------- */
case 'comm_stats': {
    require_perm('comm_view');
    ok(['stats' => comm_stats($pdo), 'settlements' => comm_list($pdo, 60), 'rules' => comm_rules($pdo),
        'kinds' => comm_kinds()]);
}
case 'comm_rules': {
    require_perm('comm_view');
    ok(['rules' => comm_rules($pdo), 'kinds' => comm_kinds()]);
}
case 'comm_rule_save': {
    require_perm('comm_edit');
    $u = current_user();
    try { $r = comm_rule_save($pdo, $_POST, $u['uid'], $u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r);
}
case 'comm_calc': {
    require_perm('comm_edit');
    $u = current_user();
    $period = trim((string)($_POST['period'] ?? ''));
    $force = !empty($_POST['force']);
    $st = $pdo->prepare('SELECT status, basis_total, refund_total, amount_total, detail_cnt, paid_at FROM comm_settlements WHERE period=?');
    $st->execute([$period]);
    $old = $st->fetch() ?: null;
    try { $r = comm_calc($pdo, $period, $u['uid'], $u['username'], $force); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    /* 提成核算留痕：发钱的动作不能不留痕迹。已发放的期间被 force 重算时，重算会把状态打回草稿、
     * 清掉 paid_at——原合计若不写进审计，发过的钱就再也对不上凭据了。 */
    if ($old && (string)$old['status'] === 'paid' && $force) {
        audit_write('comm_recalc_paid', 'comm', $period, ['summary' => '已发放提成重算：原合计 ' . $old['amount_total'] . ' 元（基数 ' . $old['basis_total']
            . ' / 冲减 ' . $old['refund_total'] . ' / 明细 ' . $old['detail_cnt'] . ' 条，发放于 ' . $old['paid_at'] . '）→ 新合计 ' . $r['amount_total'] . ' 元']);
    } else {
        audit_write('comm_calc', 'comm', $period, ['summary' => '提成核算 ' . $period . '：' . $r['detail_cnt'] . ' 条明细，合计 ' . $r['amount_total'] . ' 元']);
    }
    ok($r + ['stats' => comm_stats($pdo), 'settlements' => comm_list($pdo, 60)]);
}
case 'comm_list': {
    require_perm('comm_view');
    ok(['settlements' => comm_list($pdo, 60), 'stats' => comm_stats($pdo)]);
}
/* 结算单合计对明细的复算（第七十九章）：合计是明细的汇总结果，明细被删改之后合计不会自己跟着变 */
case 'comm_selfcheck': {
    require_perm('comm_view');
    ok(comm_selfcheck($pdo, (int)($_GET['sample'] ?? $_POST['sample'] ?? 30)));
}
/* 修复：未发放的按明细重算合计（合计由明细算出，双向），已发放的只报不动 */
case 'comm_recon_fix': {
    require_perm('comm_edit');
    $dry = (string)($_POST['dry'] ?? $_GET['dry'] ?? '1') !== '0';
    $u = current_user();
    $r = comm_recon_fix($pdo, $dry, (int)$u['uid'], (string)$u['username']);
    if (!$dry && $r['fixed'] > 0) {
        audit_write('comm_recon_fix', 'comm', '0', ['summary' => '提成结算单合计重算 ' . $r['fixed'] . ' 张（按明细算出；已发放的 ' . $r['skipped'] . ' 张只报不动）']);
    }
    ok($r);
}
case 'comm_get': {
    require_perm('comm_view');
    $period = trim((string)($_GET['period'] ?? ''));
    try { $r = comm_get($pdo, $period); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    ok($r);
}
case 'comm_status': {
    require_perm('comm_edit');
    $u = current_user();
    $period = trim((string)($_POST['period'] ?? ''));
    $to = trim((string)($_POST['to'] ?? ''));
    try { $r = comm_status($pdo, $period, $to, $u['uid'], $u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    /* 状态流转留痕：发放是把钱定下来的动作，不写审计等于没人知道谁发的、发了多少 */
    $amt = 0.0;
    if ($to === 'paid') {
        $st2 = $pdo->prepare('SELECT amount_total FROM comm_settlements WHERE period=?');
        $st2->execute([$period]);
        $amt = round((float)($st2->fetchColumn() ?: 0), 2);
    }
    audit_write('comm_status', 'comm', $period, ['summary' => '提成结算单 ' . $period . '：' . comm_status_cn($r['from']) . ' → ' . comm_status_cn($r['to'])
        . ($to === 'paid' ? '（发放 ' . $amt . ' 元）' : '')]);
    ok($r + ['stats' => comm_stats($pdo), 'settlements' => comm_list($pdo, 60)]);
}
/* 导出提成明细 CSV（给财务/工资表用）：只读，不改状态 */
case 'comm_export': {
    require_perm('comm_view');
    $period = trim((string)($_GET['period'] ?? ''));
    try { [$s1, $s2] = comm_period_range($period); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    $st = $pdo->prepare('SELECT * FROM comm_settlements WHERE period=?');
    $st->execute([$period]);
    if (!$st->fetch()) fail('该期间还没有核算记录', 404);
    $rows = comm_export_rows($pdo, $period);
    /* 与其它导出同一份 CSV 转义实现（原先是 fputcsv，字节口径不同） */
    csv_stream_start('comm_' . $period . '_' . date('Ymd_His') . '.csv');
    csv_stream_row(['期间', '角色', '姓名', '项目', '基数', '退费冲减', '比例%', '提成金额', '涉及笔数', '说明']);
    foreach ($rows as $r) {
        csv_stream_row([$period, $r['role'] === 'doctor' ? '医生' : '收费员', $r['person_name'], comm_kind_cn((string)$r['kind']),
            $r['basis'], $r['refund_basis'], $r['rate'], $r['amount'], $r['cnt'], $r['note']]);
    }
    csv_stream_end();
}

/* ===== 微诊所微信端（患者自助门户，公开）=====
 * 与 patient_self_query 的差别：这里换一次凭证就能长期用，不用每次填三要素。
 * wx_login 是公开接口（患者没有诊所账号），三要素验证通过当场发凭证；
 * wx_my 凭凭证读自己的记录——凭证只授权"读自己"，不授权改任何东西。 */
case 'wx_login': {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $idc = preg_replace('/\s+/', '', trim($_POST['id_card'] ?? ''));
    if ($name === '' || $phone === '' || $idc === '') fail('请填写姓名、电话和身份证号');
    /* 三要素全走盲索引：姓名/身份证加密后 `WHERE name=?`、`WHERE id_card=?` 一条都命中不了
     * （AES-GCM 每次 IV 不同，同一个人同一天输两次也是不同密文）。口径见 lib/name.php。 */
    $st = $pdo->prepare('SELECT id FROM patients WHERE name_h=? AND phone_h=? AND id_h=? AND is_deleted=0 ORDER BY id DESC');
    $st->execute([name_h($name), phone_h($phone), id_h($idc)]);
    $pids = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$pids) fail('未查询到匹配的就诊记录，请核对姓名/电话/身份证号');
    /* 同人可能有多条档案（历史重复建档）：凭证挂最新那条，wx_my 只按这一条取，
     * 避免把"同名的另一个人"的记录混进来。 */
    try { $r = wx_token_new($pdo, (int)$pids[0], '自助绑定（三要素验证）', 0, '自助', 180); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['token' => $r['token'], 'expires_at' => $r['expires_at'], 'days' => $r['days'],
        'patient' => wx_patient_brief($pdo, (int)$pids[0])]);
}
case 'wx_my': {
    $t = trim((string)($_POST['token'] ?? ($_GET['token'] ?? '')));
    try { $r = wx_my($pdo, $t, 365); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 401); }
    ok($r);
}
case 'wx_token_make': {
    require_perm('wx_token');
    $u = current_user();
    $pid = (int)($_POST['patient_id'] ?? 0);
    $days = (int)($_POST['days'] ?? 180);
    $label = trim((string)($_POST['label'] ?? ''));
    try { $r = wx_token_new($pdo, $pid, $label === '' ? '诊所发放' : $label, $u['uid'], $u['username'], $days); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r + ['patient' => wx_patient_brief($pdo, $pid), 'tokens' => wx_token_list($pdo, $pid)]);
}
case 'wx_token_list': {
    require_perm('wx_token');
    $pid = (int)($_GET['patient_id'] ?? ($_POST['patient_id'] ?? 0));
    ok(['tokens' => wx_token_list($pdo, $pid), 'stats' => wx_stats($pdo)]);
}
case 'wx_token_revoke': {
    require_perm('wx_token');
    $id = (int)($_POST['id'] ?? 0);
    $pid = (int)($_POST['patient_id'] ?? 0);
    try { wx_token_revoke($pdo, $id, $pid); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['tokens' => wx_token_list($pdo, $pid), 'stats' => wx_stats($pdo)]);
}
case 'wx_stats': {
    require_perm('wx_token');
    ok(['stats' => wx_stats($pdo)]);
}

/* ---------- 导出打印版式（A4，OFD-H 2027 国标过渡方案） ---------- */
case 'export': {
    $cid = (int)($_GET['case_id'] ?? 0);
    check_owner($cid);
    $st = $pdo->prepare('SELECT * FROM cases WHERE id=?'); $st->execute([$cid]);
    $c = $st->fetch(); if (!$c) fail('医案不存在', 404);
    $st = $pdo->prepare('SELECT * FROM records WHERE case_id=?'); $st->execute([$cid]);
    $rec = $st->fetch() ?: [];
    $emr = $pdo->prepare('SELECT * FROM emr_records WHERE case_id=? ORDER BY id DESC LIMIT 1');
    $emr->execute([$cid]); $emr = $emr->fetch() ?: [];
    $parsed = parse_record(crypt_dec_or((string)($rec['content_md'] ?? ''), ''));
    $res = validate_record($parsed);
    /* 打印/导出也是"使用"，必须留痕——病历被谁导出过，监管和患者追问时都要能答 */
    $u = current_user();
    emr_access($pdo, $cid, 'export', $u['uid'], $u['username'], true, 'A4 打印版');
    header('Content-Type: text/html; charset=utf-8');
    echo export_html($c, $rec, $emr, $parsed, $res);
    exit;
}

/* ---------- 导出 OFD-H 病历版式文档（GB/T 48666-2026） ----------
 * 单文档 OFD 容器 + OFD-H 类型标识 + 机读信息附件 + 国密签名（SM2-SM3，
 * 签名覆盖内容文件摘要，见 lib/ofd_sign.php）；字体引用系统字体（未嵌入字形）。 */
case 'export_ofd': {
    require_once __DIR__ . '/lib/ofd.php';
    $vid = (int)($_GET['visit_id'] ?? 0);
    $v = check_visit($vid);
    $st = $pdo->prepare('SELECT * FROM patients WHERE id=?'); $st->execute([(int)$v['patient_id']]);
    $p = $st->fetch() ?: [];
    $st = $pdo->prepare('SELECT * FROM opd_records WHERE visit_id=?'); $st->execute([$vid]);
    $rec = clinical_dec_row($st->fetch() ?: []);
    $st = $pdo->prepare('SELECT type, items, doses FROM prescriptions WHERE visit_id=? ORDER BY id');
    $st->execute([$vid]); $rxs = $st->fetchAll();

    /* ---- 版式内容（人读） ---- */
    $lines = [];
    $lines[] = ['text' => '门诊病历（OFD-H）', 'size' => 7, 'bold' => true];
    $lines[] = ['text' => '文档类型标识：OFD-H　依据 GB/T 48666-2026 / GB/T 33190-2016', 'size' => 3.2];
    $lines[] = ['text' => ''];
    $lines[] = ['text' => '医疗机构：' . ((string)($v['clinic_name'] ?? '') ?: '有医帮'), 'size' => 4];
    $lines[] = ['text' => '就诊号：' . $vid . '　　挂号时间：' . (string)($v['registered_at'] ?? ''), 'size' => 4];
    $lines[] = ['text' => '患者：' . (string)($p['name'] ?? '') . '　性别：' . (string)($p['gender'] ?? '')
        . '　年龄：' . (string)($p['age'] ?? '') . '　建档号：' . (string)($p['archive_no'] ?? ''), 'size' => 4];
    $lines[] = ['text' => '联系电话：' . ((string)($p['phone'] ?? '') ?: '—') . '　过敏史：' . ((string)($p['allergy'] ?? '') ?: '—'), 'size' => 4];
    $lines[] = ['text' => ''];

    $section = function (string $title, string $body) use (&$lines) {
        $lines[] = ['text' => $title, 'size' => 4.6, 'bold' => true];
        $body = trim($body);
        if ($body === '') { $lines[] = ['text' => '（未填写）', 'size' => 3.6]; $lines[] = ['text' => '']; return; }
        foreach (ofd_wrap($body, 3.8, 170) as $ln) $lines[] = ['text' => $ln, 'size' => 3.8];
        $lines[] = ['text' => ''];
    };
    $section('主诉', (string)($rec['chief_complaint'] ?? ''));
    $section('现病史', (string)($rec['present_illness'] ?? ''));
    $section('体格检查', (string)($rec['physical_exam'] ?? ''));
    $section('诊断', (string)($rec['diagnosis'] ?? ''));

    /* 牙位（FDI） */
    $dentalTxt = '';
    $dc = json_decode((string)($rec['dental_chart'] ?? ''), true);
    if (is_array($dc) && !empty($dc['teeth'])) {
        $LAB = ['caries' => '龋齿', 'missing' => '缺失', 'filled' => '充填', 'crown' => '冠修复',
                'rct' => '根管', 'extracted' => '拔除', 'mobile' => '松动', 'impacted' => '阻生'];
        $ks = array_keys($dc['teeth']); sort($ks);
        $parts = [];
        foreach ($ks as $k) $parts[] = '牙位' . $k . '（' . ((int)$k >= 51 ? '乳' : '恒') . '）' . ($LAB[$dc['teeth'][$k]] ?? '');
        $dentalTxt = implode('；', $parts);
    }
    $section('牙位记录（FDI）', $dentalTxt);

    /* 处方 */
    $lines[] = ['text' => '处方', 'size' => 4.6, 'bold' => true];
    $rxCnt = 0;
    foreach ($rxs as $r) {
        $items = json_decode((string)$r['items'], true) ?: [];
        $typeCn = ['western' => '西药', 'chinese' => '中药', 'infusion' => '输液'][$r['type']] ?? $r['type'];
        foreach ($items as $it) {
            $rxCnt++;
            $lines[] = ['text' => $rxCnt . '. [' . $typeCn . '] ' . (string)($it['name'] ?? '') . ' '
                . (string)($it['spec'] ?? '') . '　单次' . (string)($it['dose'] ?? '') . '　'
                . (string)($it['freq'] ?? '') . '　' . (string)($it['usage'] ?? '') . '　'
                . (string)($it['days'] ?? '') . '天', 'size' => 3.6];
        }
        if ($r['type'] === 'chinese' && (int)$r['doses'] > 0) $lines[] = ['text' => '　共 ' . (int)$r['doses'] . ' 剂', 'size' => 3.6];
    }
    if (!$rxCnt) $lines[] = ['text' => '（本次未开处方）', 'size' => 3.6];
    $lines[] = ['text' => ''];

    /* 签名区与归档信息 */
    $hashSrc = json_encode([$rec, $p['id'] ?? 0, $vid], JSON_UNESCAPED_UNICODE);
    $contentHash = hash('sha256', (string)$hashSrc);
    $lines[] = ['text' => '接诊医生：' . labels_doctor_row($v, labels_doctor_map($pdo))
        . '　　归档时间：' . date('Y-m-d H:i:s'), 'size' => 4];
    $lines[] = ['text' => '内容哈希（SHA-256 前 16 位）：' . substr($contentHash, 0, 16), 'size' => 3.2];
    $lines[] = ['text' => '国密签名：SM2-SM3（签名见包内 Signatures/Signature_0.xml，摘要清单见其 References）', 'size' => 3.2];
    $lines[] = ['text' => ''];
    $lines[] = ['text' => '免责声明：本病历由 AI 辅助整理并经执业医师审核确认，仅供参考，不构成对任何人的诊疗指令。', 'size' => 3.0];
    $lines[] = ['text' => '有医帮 youyibang.com', 'size' => 3.0];

    /* ---- 机读信息（结构化字段，随包以 XML 附件分发） ---- */
    $machine = [
        'visit_id' => $vid,
        'patient_id' => (string)($p['id'] ?? ''),
        'patient_name' => (string)($p['name'] ?? ''),
        'gender' => (string)($p['gender'] ?? ''),
        'age' => (string)($p['age'] ?? ''),
        'archive_no' => (string)($p['archive_no'] ?? ''),
        'allergy' => (string)($p['allergy'] ?? ''),
        'registered_at' => (string)($v['registered_at'] ?? ''),
        'chief_complaint' => (string)($rec['chief_complaint'] ?? ''),
        'present_illness' => (string)($rec['present_illness'] ?? ''),
        'physical_exam' => (string)($rec['physical_exam'] ?? ''),
        'diagnosis' => (string)($rec['diagnosis'] ?? ''),
        'dental_chart' => (string)($rec['dental_chart'] ?? ''),
        'prescriptions' => json_encode($rxs, JSON_UNESCAPED_UNICODE),
        'content_hash' => $contentHash,
        'doc_type' => 'OFD-H',
        'standard' => 'GB/T 48666-2026',
    ];

    $tmp = sys_get_temp_dir() . '/yyb_ofd_' . $vid . '_' . getmypid() . '.ofd';
    $res = ofd_build($lines, [
        'doc_id' => 'EMR-' . $vid . '-' . $contentHash,
        'creator' => '有医帮 youyibang.com',
        'title' => '门诊病历 ' . (string)($p['name'] ?? ''),
    ], $machine, $tmp);
    if (!$res['ok']) fail('OFD 生成失败：' . $res['error'], 500);

    $fname = 'EMR_' . $vid . '_' . date('YmdHis') . '.ofd';
    header('Content-Type: application/ofd');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

/* ---------- 校验 OFD 包签名 ----------
 * 场景：文件交出去再拿回来（医保报送、患者索取、审计抽检），要能就地判断"这份文件
 * 还是不是我们当初签的那份"。验的是包内摘要与 SM2 签名，不看库——换台机器、换个
 * 环境也能验。签名无效不是接口错误，故 HTTP 200 + verified=false（别让前端把
 * "验不过"读成"请求失败"）。 */
case 'ofd_verify': {
    require_perm('export_data');
    if (empty($_FILES['file']) || (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        fail('没有收到文件（选一个 .ofd）');
    }
    $f = $_FILES['file'];
    if ((int)$f['size'] <= 0) fail('文件是空的');
    if ((int)$f['size'] > 64 * 1024 * 1024) fail('文件超过 64MB');
    require_once __DIR__ . '/lib/ofd_sign.php';
    $r = ofd_verify_package((string)$f['tmp_name']);
    ok([
        'verified' => (bool)$r['ok'],
        'reason' => (string)($r['reason'] ?? ''),
        'files' => (int)($r['files'] ?? 0),
        'signer' => (string)($r['signer'] ?? ''),
        'signed_at' => (string)($r['at'] ?? ''),
        'sm2_id' => (string)($r['id'] ?? ''),
        'bad' => (array)($r['bad'] ?? []),
        'filename' => (string)($f['name'] ?? ''),
    ]);
}

/* ---------- 追问：推荐诊断与方剂依据 ---------- */
case 'ask': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $q = trim($_POST['q'] ?? '');
    if ($q === '') fail('问题为空');
    $st = $pdo->prepare('SELECT content_md FROM records WHERE case_id=?'); $st->execute([$cid]);
    $rec = crypt_dec_or((string)($st->fetchColumn() ?: ''), '');
    $msgs = $pdo->prepare('SELECT role, content FROM messages WHERE case_id=? AND role<>"system" ORDER BY id DESC LIMIT 40');
    $msgs->execute([$cid]);
    $ctx = array_reverse($msgs->fetchAll());
    $ctx[] = ['role' => 'system', 'content' => '当前病案整理结果：' . ($rec ?: '（尚未生成）') . "\n请引用医案上下文回答医生追问，给出推荐诊断与方剂的依据。"];
    $ctx[] = ['role' => 'user', 'content' => $q];
    $r = llm_chat($ctx, 180);
    if ($r === null) fail('AI 服务暂不可用（上游模型离线中，数据已保留；恢复后功能自动生效）', 502);
    $pdo->prepare('INSERT INTO messages (case_id, role, content) VALUES (?,?,?)')->execute([$cid, 'assistant', $r]);
    ok(['reply' => $r]);
}

/* ==================== 门诊接诊工作台（OPD）==================== */

/* 快速接诊：新建患者并挂号（waiting visit） */
case 'create_patient': {
    require_perm('patient_edit');
    $name = trim($_POST['name'] ?? '');
    if ($name === '') fail('患者姓名为空');
    $gender = in_array($_POST['gender'] ?? '', ['男', '女', '未知']) ? $_POST['gender'] : '未知';
    $uid = (int)($_SESSION['uid'] ?? 1);
    $pdo->beginTransaction();
    /* 建档门店=当前门店：患者是门店的资产，跨店就诊时才知道是谁的客户 */
    $cid = chain_current_id($pdo);
    $pf = phone_fields(trim($_POST['phone'] ?? '')); /* 号码本体与盲索引同一次写入（见 lib/phone.php） */
    $nf = name_fields($name);                        /* 姓名本体与盲索引同一次写入（见 lib/name.php） */
    $idf = id_fields(trim($_POST['id_card'] ?? '')); /* 证件号同理 */
    $st = $pdo->prepare('INSERT INTO patients (name, name_h, gender, age, birthdate, phone, phone_h, id_card, id_h, allergy, py_abbr, clinic_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$nf['name'], $nf['name_h'], $gender, trim($_POST['age'] ?? ''), ($_POST['birthdate'] ?? '') ?: null,
                  $pf['phone'], $pf['phone_h'], $idf['id_card'], $idf['id_h'],
                  crypt_enc(trim($_POST['allergy'] ?? '')),   /* 过敏史入库加密（见 lib/crypt.php crypt_text_cols） */
                  py_abbr($name), $cid]);
    $pid = (int)$pdo->lastInsertId();
    phone_index_sync($pdo, $pid, trim($_POST['phone'] ?? ''));
    name_index_sync($pdo, $pid, $name);
    id_index_sync($pdo, $pid, trim($_POST['id_card'] ?? ''));
    $arc = archive_assign($pdo, $pid); /* 建档号生成单点（三处导入共用同一规则） */
    $regFee = (float)($_POST['reg_fee'] ?? 10);
    /* 姓名快照：此刻谁接诊就冻在记录上，医生日后改名不改写已出单据（见 lib/labels.php） */
    $pdo->prepare('INSERT INTO visits (patient_id, doctor_id, status, reg_fee, clinic_id, doctor_name_snap) VALUES (?,?,?,?,?,?)')
        ->execute([$pid, $uid, 'waiting', $regFee, $cid, labels_doctor_now($pdo, (int)$uid)]);
    $vid = (int)$pdo->lastInsertId();
    /* 建就诊即写合计（挂号费进 total_fee）：三处 INSERT 原先都不写合计，挂号费在报表里消失，
     * 于是出现「合计比挂号费还小」的行。口径与接诊保存同一式子（lib/fee.php fee_visit_apply）。 */
    fee_visit_apply($pdo, $vid, $regFee);
    $pdo->commit();
    /* 旁路事件：第三方（短信/CRM）靠这条建档通知做欢迎与随访 */
    webhook_emit_safe($pdo, 'patient.created', ['patient_id' => $pid, 'visit_id' => $vid, 'name' => $name, 'clinic_id' => $cid]);
    ok(['patient_id' => $pid, 'visit_id' => $vid, 'archive_no' => $arc]);
}

/* 为已有患者开一次就诊（老患者复诊挂号）。今日已有待诊/就诊中的就诊则复用，避免重复开单 */
case 'visit_start': {
    $pid = (int)($_POST['patient_id'] ?? $_GET['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者 ID');
    $st = $pdo->prepare('SELECT id, name FROM patients WHERE id=? AND is_deleted=0'); $st->execute([$pid]);
    $p = $st->fetch(); if (!$p) fail('患者不存在', 404);
    $uid = (int)($_SESSION['uid'] ?? 1);
    $reuse = $pdo->prepare("SELECT id FROM visits WHERE patient_id=? AND DATE(registered_at)=CURDATE() AND status IN ('waiting','in_visit') ORDER BY id DESC LIMIT 1");
    $reuse->execute([$pid]);
    $vid = (int)$reuse->fetchColumn();
    $created = false;
    if (!$vid) {
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM visits WHERE patient_id=?'); $cnt->execute([$pid]);
        $vt = ((int)$cnt->fetchColumn() > 0) ? '复诊' : '初诊';
        $regFee = (float)($_POST['reg_fee'] ?? 10);
        if ($regFee <= 0) $regFee = 10;
        $pdo->prepare('INSERT INTO visits (patient_id, doctor_id, status, reg_fee, visit_type, clinic_id, doctor_name_snap) VALUES (?,?,?,?,?,?,?)')
            ->execute([$pid, $uid, 'waiting', $regFee, $vt, chain_current_id($pdo), labels_doctor_now($pdo, (int)$uid)]);
        $vid = (int)$pdo->lastInsertId();
        fee_visit_apply($pdo, $vid, $regFee); /* 建就诊即写合计，挂号费不许在合计里消失 */
        $created = true;
    }
    /* 到诊即闭环：新建就诊说明这位患者来了，把他所有未关闭的随访任务自动标为已到诊。
       放在 ok() 之前、$created 之内——复用当天已有就诊时不重复查。 */
    if ($created) {
        try { fu_close_on_arrive($pdo, $pid, $uid); } catch (Throwable $e) { /* 闭环失败不影响接诊 */ }
    }
    ok(['visit_id' => $vid, 'patient_id' => $pid, 'name' => $p['name'], 'created' => $created]);
}

/* 编辑患者档案（经 visit 归属校验，仅本人接诊中的患者可改） */
case 'update_patient': {
    require_perm('patient_edit');
    /* 校验患者是否属于当前医生的就诊 */
    $pid = (int)($_POST['patient_id'] ?? 0);
    $uid = (int)($_SESSION['uid'] ?? 1);
    $st = $pdo->prepare('SELECT COUNT(*) FROM visits WHERE patient_id=? AND doctor_id=?');
    $st->execute([$pid, $uid]);
    if (!$st->fetchColumn()) fail('无权修改该患者', 403);
    $name = trim($_POST['name'] ?? '');
    if ($name === '') fail('患者姓名为空');
    $gender = in_array($_POST['gender'] ?? '', ['男', '女', '未知']) ? $_POST['gender'] : '未知';
    $pf = phone_fields(trim($_POST['phone'] ?? ''));
    $nf = name_fields($name);
    $idf = id_fields(trim($_POST['id_card'] ?? ''));
    $pdo->prepare('UPDATE patients SET name=?, name_h=?, gender=?, age=?, phone=?, phone_h=?, id_card=?, id_h=?, allergy=? WHERE id=?')
        ->execute([$nf['name'], $nf['name_h'], $gender, trim($_POST['age'] ?? ''), $pf['phone'], $pf['phone_h'],
                   $idf['id_card'], $idf['id_h'], crypt_enc(trim($_POST['allergy'] ?? '')), $pid]);
    phone_index_sync($pdo, $pid, trim($_POST['phone'] ?? ''));
    name_index_sync($pdo, $pid, $name);
    id_index_sync($pdo, $pid, trim($_POST['id_card'] ?? ''));
    ok(['patient_id' => $pid]);
}

/* 患者自助查询（公开）：姓名+电话+身份证号 三要素匹配，仅返回最近 7 日就诊 */
case 'patient_self_query': {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $idc = trim($_POST['id_card'] ?? '');
    if ($name === '' || $phone === '' || $idc === '') fail('请填写姓名、电话和身份证号');
    /* 三要素走盲索引（理由同 wx_login：加密后等值比较永不命中） */
    $st = $pdo->prepare('SELECT id FROM patients WHERE name_h=? AND phone_h=? AND id_h=? AND is_deleted=0');
    $st->execute([name_h($name), phone_h($phone), id_h($idc)]);
    $pids = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$pids) fail('未查询到匹配的就诊记录，请核对姓名/电话/身份证号');
    /* 组装统一走 lib/patient_view.php（微信端 wx.php 用同一份实现，只是回看天数更长） */
    $out = patient_visits_brief($pdo, $pids, 7);
    $msgs = patient_inbox_brief($pdo, $pids, 20, true);
    ok(['patient' => $name, 'visits' => $out, 'messages' => $msgs]);
}

/* ===== 药材价格源（如：福俭堂国医馆） ===== */
case 'herb_suppliers': {
    $rows = $pdo->query('SELECT DISTINCT supplier FROM herb_prices WHERE supplier != "" ORDER BY supplier')->fetchAll(PDO::FETCH_COLUMN);
    ok(['suppliers' => $rows]);
}
case 'herb_price_batch': {
    /* 批量取价走 lib/herb.php 的单一实现。原先这里只按 supplier+name 精确匹配 herb_prices，
     * 供应商为空就直接返回空对象，前端于是把整方价格归零——「没选价格源」被当成「这味药没价」。
     * 现在 supplier 为空按字典价兜底、兜不到再退最新报价；每味都回报 src，页面能看出价从哪本账来。
     * 返回 prices（名称→价，兼容旧调用）与 meta（名称→{src,supplier,norm,matched}）。 */
    $supplier = trim($_POST['supplier'] ?? '');
    $names = json_decode($_POST['names'] ?? '[]', true);
    if (!is_array($names) || !$names) ok(['prices' => new stdClass(), 'meta' => new stdClass()]);
    $names = array_slice(array_map('trim', $names), 0, 300);
    $prices = []; $meta = []; $none = [];
    foreach ($names as $n) {
        if ($n === '') continue;
        $lk = herb_price_lookup($pdo, $n, $supplier);
        if ($lk['price'] > 0) {
            $prices[$n] = $lk['price'];
            $meta[$n] = ['src' => $lk['src'], 'supplier' => $lk['supplier'], 'norm' => $lk['norm'], 'matched' => $lk['matched']];
        } else {
            $none[] = $n;
        }
    }
    ok(['prices' => $prices ?: new stdClass(), 'meta' => $meta ?: new stdClass(),
        'none' => $none, 'supplier' => $supplier]);
}

/* 药材报价表：分页浏览 + 覆盖对照（有价无药 / 有药无价 / 两本账价差）。
 * 原先报价表只有 herb_price_batch 一个读点，548 味药在页面上根本看不见，
 * 「有价无药 527 味」这种结构性问题只能靠连库查才发现。 */
case 'herb_price_list': {
    $kw = trim($_GET['kw'] ?? '');
    $sup = trim($_GET['supplier'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per = min(200, max(20, (int)($_GET['per'] ?? 50)));
    $w = '1=1'; $args = [];
    if ($kw !== '') { $w .= ' AND (h.name LIKE ? OR h.supplier LIKE ?)'; $args[] = '%' . $kw . '%'; $args[] = '%' . $kw . '%'; }
    if ($sup !== '') { $w .= ' AND h.supplier = ?'; $args[] = $sup; }
    $stc = $pdo->prepare("SELECT COUNT(*) FROM herb_prices h WHERE $w");
    $stc->execute($args);
    $total = (int)$stc->fetchColumn();
    $off = ($page - 1) * $per;
    $st = $pdo->prepare("SELECT h.id, h.supplier, h.name, h.price, h.unit, h.updated_at,
            (SELECT d.id FROM drug_dict d WHERE d.name=h.name AND d.type='chinese' LIMIT 1) dict_id
        FROM herb_prices h WHERE $w ORDER BY h.name, h.supplier LIMIT $per OFFSET $off");
    $st->execute($args);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['price'] = (float)$r['price'];
        $r['archived'] = (bool)$r['dict_id'];
        $r['no_archive'] = !$r['dict_id'];
    }
    unset($r);
    ok(['rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per,
        'suppliers' => $pdo->query('SELECT DISTINCT supplier FROM herb_prices WHERE supplier<>"" ORDER BY supplier')->fetchAll(PDO::FETCH_COLUMN)]);
}

/* 报价改价：按 supplier+name 定位，没有就新增（报价表原先只能靠导库维护）。
 * 改价不回头改已有处方——处方存的是开方当时的价格快照，这是对的，但要在结果里说清楚。 */
case 'herb_price_save': {
    require_perm('drug_master');
    $name = trim((string)($_POST['name'] ?? ''));
    $sup = trim((string)($_POST['supplier'] ?? ''));
    $price = round((float)($_POST['price'] ?? 0), 4);
    $unit = mb_substr(trim((string)($_POST['unit'] ?? '克')), 0, 10);
    if ($name === '') fail('药名必填');
    if ($sup === '') fail('供应商必填');
    if ($price < 0) fail('价格不能为负');
    $st = $pdo->prepare('SELECT id FROM herb_prices WHERE supplier=? AND name=? LIMIT 1');
    $st->execute([$sup, $name]);
    $id = (int)$st->fetchColumn();
    if ($id > 0) {
        $pdo->prepare('UPDATE herb_prices SET price=?, unit=?, updated_at=NOW() WHERE id=?')->execute([$price, $unit, $id]);
    } else {
        $pdo->prepare('INSERT INTO herb_prices (supplier, name, price, unit, updated_at) VALUES (?,?,?,?,NOW())')
            ->execute([$sup, $name, $price, $unit]);
        $id = (int)$pdo->lastInsertId();
    }
    audit_write('herb_price_save', 'herb', (string)$id, ['summary' => $sup . ' ' . $name . ' 报价改为 ' . $price . ' 元/' . $unit]);
    ok(['id' => $id, 'price' => $price]);
}

/* 饮片档案补建：报价表里有、字典里没有的批量建档（dry 默认只看不写）。
 * 不建档案，中药条目在发药页永远是「无档案」，一条都发不出去。 */
case 'herb_archive_sync': {
    require_perm('drug_master');
    $dry = (string)($_POST['dry'] ?? $_GET['dry'] ?? '1') !== '0';
    /* scope=rx 只补建处方里用过的饮片（默认），scope=all 才按整张报价表建。
     * 默认取 rx 的理由：报价表 548 味里绝大多数还没开过方，全建进去会让库存页多出五百多条
     * 「未入库」噪音行，而真正卡住发药的只是方子上出现过的那几十味。 */
    $scope = (string)($_POST['scope'] ?? $_GET['scope'] ?? 'rx');
    $only = $scope === 'all' ? [] : herb_rx_archive_names($pdo);
    $r = herb_archive_sync($pdo, $dry, 0, $only);
    $r['scope'] = $scope === 'all' ? 'all' : 'rx';
    $r['scope_names'] = count($only);
    if (!$dry) audit_write('herb_archive_sync', 'drug', '0', ['summary' => '补建饮片档案 ' . count($r['created']) . ' 味（' . $r['scope'] . '）']);
    ok($r);
}

/* 药材两本账自检：中药条目的计价与建档覆盖率 + 两本账覆盖差。
 * 与页面卡片同一份实现（lib/herb.php herb_ledger_scan），verify.sh 线上复算也走这里。 */
case 'herb_ledger': {
    ok(herb_ledger_scan($pdo, (int)($_GET['sample'] ?? 5)));
}

case 'appt_doctors': {
    $ck = appt_clinic_code();
    $cfg = json_decode((string)$pdo->query("SELECT v FROM appt_settings WHERE k='" . appt_doctors_key($ck) . "'")->fetchColumn() ?: "[]", true) ?: [];
    ok(['doctors' => $cfg]);
}
case 'appt_slots_view': {
    /* 按医生星期出诊表生成 30 分钟格子（含容量/占用/预留） */
    $doctor = trim($_POST['doctor'] ?? $_GET['doctor'] ?? '');
    $date = trim($_POST['date'] ?? $_GET['date'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $ck = appt_clinic_code();
    if (!$doctor || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('参数错误');
    $cfg = json_decode((string)$pdo->query("SELECT v FROM appt_settings WHERE k='" . appt_doctors_key($ck) . "'")->fetchColumn() ?: "[]", true) ?: [];
    $doc = null;
    foreach ($cfg as $d0) if (($d0['name'] ?? '') === $doctor) { $doc = $d0; break; }
    if (!$doc) fail('医生不存在');
    $wd = (int)date('w', strtotime($date));
    $daySessions = $doc['week'][(string)$wd] ?? [];
    if (!$daySessions) { ok(['slots' => [], 'sessions' => [], 'noweek' => true, 'wd' => $wd]); }
    $reserve = (int)($pdo->query("SELECT v FROM appt_settings WHERE k='reserve_slots'")->fetchColumn() ?: 0);
    $qAll = $pdo->prepare("SELECT time_period, time_slot, name, phone FROM appointments WHERE clinic=? AND doctor=? AND visit_date=? AND status NOT IN ('cancelled','noshow')");
    $qAll->execute([$ck, $doctor, $date]);
    $rowsAll = $qAll->fetchAll();
    $out = []; $sessions = [];
    foreach ($daySessions as $ses) {
        $period = $ses['p'];
        $s0 = ((int)substr($ses['s'], 0, 2)) * 60 + (int)substr($ses['s'], 3, 2);
        $s1 = ((int)substr($ses['e'], 0, 2)) * 60 + (int)substr($ses['e'], 3, 2);
        /* 固定 10 分钟一格，号源数由时长自动决定（不写死容量） */
        $slotMin = 10;
        $nSlots = max(1, intdiv($s1 - $s0, $slotMin));
        $cap = $nSlots;
        $booked = 0;
        foreach ($rowsAll as $r0) if ($r0['time_period'] === $period) $booked++;
        $bookable = ['period' => $period, 'start' => $ses['s'], 'end' => $ses['e'], 'cap' => $cap, 'booked' => $booked, 'left' => 0];
        $idx = 0;
        while ($idx < $nSlots) {
            $tCur = $s0 + $idx * $slotMin;
            $slot = sprintf('%02d:%02d', intdiv($tCur, 60), $tCur % 60);
            $capacity = 1;
            $usedCnt = 0; $mine = false;
            foreach ($rowsAll as $r1) {
                if ($r1['time_period'] === $period && $r1['time_slot'] === $slot) {
                    $usedCnt++;
                    if ($phone !== '' && $r1['phone'] === $phone) $mine = true;
                }
            }
            $isReserved = false; /* 已取消预留号机制，全部格子开放预约 */
            if (!$isReserved && $usedCnt < $capacity) $bookable['left'] += $capacity - $usedCnt;
            $out[] = ['period' => $period, 'slot' => $slot, 'taken' => $usedCnt, 'capacity' => $capacity, 'full' => $usedCnt >= $capacity, 'reserved' => $isReserved, 'mine' => $mine];
            $idx++;
        }
        $sessions[] = $bookable;
    }
    ok(['slots' => $out, 'sessions' => $sessions, 'wd' => $wd, 'reserve' => $reserve]);
}
case 'appt_book': {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $idc = preg_replace('/\s+/', '', trim($_POST['id_card'] ?? ''));
    $doctor = trim($_POST['doctor'] ?? '');
    $date = trim($_POST['date'] ?? '');
    $period = trim($_POST['period'] ?? '上午');
    $slot = trim($_POST['time_slot'] ?? '');
    if ($name === '' || $phone === '') fail('请填写姓名和电话');
    if (strlen($idc) < 15) fail('请填写正确的身份证号');
    if (!$doctor || $slot === '') fail('请选择医生和时间段');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    if ($date < date('Y-m-d') || $date > date('Y-m-d', strtotime('+14 days'))) fail('仅可预约今明起 14 天内');
    if ($date === date('Y-m-d') && $slot <= date('H:i')) fail('该时间段已过，请选择更晚的时间');
    $cfg = json_decode((string)$pdo->query("SELECT v FROM appt_settings WHERE k='" . appt_doctors_key(appt_clinic_code()) . "'")->fetchColumn() ?: "[]", true) ?: [];
    $doc = null;
    foreach ($cfg as $d0) if (($d0['name'] ?? '') === $doctor) { $doc = $d0; break; }
    if (!$doc) fail('医生不存在');
    $wd = (int)date('w', strtotime($date));
    $daySessions = $doc['week'][(string)$wd] ?? [];
    if (!$daySessions) { $wcn = ['日','一','二','三','四','五','六'][$wd]; fail(($doc['name'] ?? '该医生') . '周' . $wcn . '无门诊，请选择出诊日期'); }
    $ses = null;
    foreach ($daySessions as $s0) if (($s0['p'] ?? '') === $period) { $ses = $s0; break; }
    if (!$ses) fail('请选择该医生当日的门诊时段');
    $cap = max(1, (int)($ses['cap'] ?? 15)); /* 兼容读取，实际容量按时长自动算 */
    if ($slot < $ses['s'] || $slot >= $ses['e']) fail('所选时间不在 ' . $ses['s'] . '-' . $ses['e'] . ' 内');
    $dur = ((int)substr($ses['e'], 0, 2)) * 60 + (int)substr($ses['e'], 3, 2) - (((int)substr($ses['s'], 0, 2)) * 60 + (int)substr($ses['s'], 3, 2));
    $nSlots = max(1, intdiv($dur, 10)); /* 固定 10 分钟一格，号源数由时长决定 */
    $cap = $nSlots;
    $perSlotCap = 1;
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor=? AND visit_date=? AND time_period=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$doctor, $date, $period]);
    if ((int)$st->fetchColumn() >= $cap) fail($period . '号已约满（共 ' . $cap . ' 个），请选择其他时段');
    /* 该格子容量校验 */
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor=? AND visit_date=? AND time_period=? AND time_slot=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$doctor, $date, $period, $slot]);
    if ((int)$st->fetchColumn() >= $perSlotCap) fail('该时间段已约满，请选择相邻时间');
    /* 同人同日去重：加密后必须按盲索引比对——密文等值永不命中（AES-GCM 每次 IV 不同），
     * 拿 name=? AND phone=? 去比会让"同一个人当天能约 N 次"而且不报错。 */
    $nf = name_fields($name); $pf = phone_fields($phone);
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE name_h=? AND phone_h=? AND visit_date=? AND clinic=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$nf['name_h'], $pf['phone_h'], $date, $ck]);
    if ((int)$st->fetchColumn()) fail('您当天已有预约，请先取消后再改约');
    /* 排号 */
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor=? AND visit_date=? AND time_period=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$doctor, $date, $period]);
    $queue = (int)$st->fetchColumn() + 1;
    $idf = id_fields((string)$idc);
    $st = $pdo->prepare("INSERT INTO appointments (clinic, name, name_h, gender, age, phone, phone_h, id_card, id_h, dept, doctor, visit_date, time_period, time_slot, queue_no, source) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $st->execute([$ck, $nf['name'], $nf['name_h'], ($_POST['gender'] ?? '未知') ?: '未知', trim($_POST['age'] ?? ''), $pf['phone'], $pf['phone_h'], $idf['id_card'], $idf['id_h'], ($doc['dept'] ?? '中医科'), $doctor, $date, $period, $slot, $queue, trim($_POST['source'] ?? '网上')]);
    $aid = (int)$pdo->lastInsertId();
    webhook_emit_safe($pdo, 'appt.changed', ['appt_id' => $aid, 'action' => 'create', 'queue_no' => $queue,
        'visit_date' => $date, 'period' => $period, 'doctor' => $doctor, 'source' => trim($_POST['source'] ?? '网上')]);
    ok(['id' => $aid, 'queue_no' => $queue, 'date' => $date, 'period' => $period, 'slot' => $slot, 'doctor' => $doctor]);
}
case 'appt_mine': {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    if ($name === '' || $phone === '') fail('请填写姓名和电话');
    appt_expire_lazy($pdo);   /* 患者端翻前几天的预约时，没来的显示"过号"而不是一直"待诊" */
    $nf = name_fields($name); $pf = phone_fields($phone);
    $st = $pdo->prepare("SELECT id, clinic, visit_date, time_period, time_slot, queue_no, status, dept, doctor, called_at, finished_at FROM appointments WHERE name_h=? AND phone_h=? AND status != 'cancelled' AND visit_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) ORDER BY visit_date DESC, id DESC LIMIT 20");
    $st->execute([$nf['name_h'], $pf['phone_h']]);
    $rows = $st->fetchAll();
    /* 脱敏统一走 queue_mask_name，不再另写一套（原实现用 *，与叫号台 ● 口径不一） */
    foreach ($rows as &$r) $r['name_masked'] = queue_mask_name($name);
    unset($r);
    ok(['appointments' => $rows]);
}
case 'appt_now': {
    /* 当前叫号大屏：今天最新被叫/就诊中的号。
       本动作在公开白名单内（候诊大屏、患者端都能匿名调），因此姓名一律脱敏，
       与 appt_queue_board 保持同一口径；登录态额外给 name_full，供叫号台看全名。 */
    $st = $pdo->query("SELECT queue_no, time_period, status, name FROM appointments WHERE visit_date=CURDATE() AND status IN ('called','in_visit') ORDER BY FIELD(status,'called','in_visit'), called_at DESC LIMIT 1");
    $cur = $st->fetch();
    if ($cur) {
        $cur['name_full'] = !empty($_SESSION['login']) ? (string)$cur['name'] : '';
        $cur['name'] = queue_mask_name((string)$cur['name']);
    }
    $st2 = $pdo->query("SELECT
        SUM(time_period='上午' AND status='pending') AS am_wait,
        SUM(time_period='下午' AND status='pending') AS pm_wait,
        SUM(time_period='上午' AND status IN ('called','in_visit','done')) AS am_done,
        SUM(time_period='下午' AND status IN ('called','in_visit','done')) AS pm_done
        FROM appointments WHERE visit_date=CURDATE()");
    ok(['current' => $cur ?: null, 'stats' => $st2->fetch() ?: []]);
}
/* AI 识别预约打印表：图片 → [{name, phone, period, slot}]（不落库，预览用） */
case 'appt_import_parse': {
    $doctor = trim($_POST['doctor'] ?? '');
    if (empty($_FILES['img']) || $_FILES['img']['error'] !== UPLOAD_ERR_OK) fail('缺少图片');
    $abs = $_FILES['img']['tmp_name'];
    if (@getimagesize($abs) === false) fail('不是有效图片');
    $data = base64_encode(file_get_contents($abs));
    $ext = strtolower(pathinfo($_FILES['img']['name'], PATHINFO_EXTENSION));
    $mime = $ext === 'png' ? 'image/png' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg');
    $prompt = "这是一张诊所预约登记表（纸质打印或手写）。请识别表格中每一位预约患者，输出严格 JSON：{\"list\":[{\"name\":\"会员姓名\",\"phone\":\"手机号\",\"period\":\"上午或下午\",\"time\":\"该患者时间段列的起始时间，如 09:00\"}]}。"
        . "要求：1) 表格通常分【上午】【下午】两个区块，区块标题决定 period；若无法判断区块，按时间列判断（<12:00 为上午，>=12:00 为下午）。2) time 取时间段列（如 09:00-09:12）的开始时间，格式 HH:MM。3) 跳过划掉/涂黑的行。4) 手机号按 11 位数字识别，若模糊则按最可能的数字输出。5) 只输出 JSON，不要解释。";
    $result = null; $err = '';
    foreach ($LLM_ENDPOINTS as $ep) {
        $ch = curl_init(rtrim($ep['base'], '/') . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $ep['key']],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $ep['model'],
                'messages' => [['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,$data"]],
                ]]],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $res = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($res !== false) {
            $j = json_decode($res, true);
            if (!empty($j['choices'][0]['message']['content'])) { $result = $j['choices'][0]['message']['content']; break; }
        }
    }
    if ($result === null) fail('AI 识别失败：' . ($err ?: '模型不可用'), 502);
    $s = strpos($result, '{'); $e = strrpos($result, '}');
    $j = ($s !== false && $e !== false) ? json_decode(substr($result, $s, $e - $s + 1), true) : null;
    if (!is_array($j) || empty($j['list'])) fail('AI 未能识别出预约行，请拍照清晰后重试');
    $list = [];
    foreach ($j['list'] as $r) {
        $nm = trim((string)($r['name'] ?? ''));
        $ph = preg_replace('/\D/', '', (string)($r['phone'] ?? ''));
        $per = (($r['period'] ?? '') === '下午' || ($r['period'] ?? '') === '晚上') ? '下午' : '上午';
        $tm = (string)($r['time'] ?? '');
        if ($nm === '' || strlen($ph) < 7 || !preg_match('/^\d{1,2}:\d{2}$/', $tm)) continue;
        $list[] = ['name' => $nm, 'phone' => substr($ph, 0, 11), 'period' => $per, 'time_slot' => sprintf('%02d:%02d', (int)substr($tm, 0, strpos($tm, ':')), (int)substr($tm, strpos($tm, ':') + 1))];
    }
    if (!$list) fail('AI 未能识别出有效预约行');
    ok(['list' => $list]);
}
/* 导入确认落库：date+doctor+list（name/phone/period/time_slot），排号按时段顺序，重复跳过 */
case 'appt_import_commit': {
    require_perm('queue_manage');
    $doctor = trim($_POST['doctor'] ?? '');
    $date = trim($_POST['date'] ?? '');
    $list = json_decode($_POST['list'] ?? '[]', true);
    if (!$doctor || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($list) || !$list) fail('参数错误');
    /* 读医生出诊配置：校验时段合法性（非法/超出时段的行跳过并提示） */
    $cfg = json_decode((string)$pdo->query("SELECT v FROM appt_settings WHERE k='" . appt_doctors_key(appt_clinic_code()) . "'")->fetchColumn() ?: "[]", true) ?: [];
    $docSes = [];
    foreach ($cfg as $d0) if (($d0['name'] ?? '') === $doctor) {
        $wd = (int)date('w', strtotime($date));
        foreach (($d0['week'][(string)$wd] ?? []) as $s0) $docSes[$s0['p']] = [$s0['s'], $s0['e']];
        break;
    }
    /* 先收集有效行（按识别时间排序），再依次分配空闲 10 分钟格：导入时间无论什么粒度都自动对齐，顺序不变 */
    $valid = []; $skip = [];
    foreach ($list as $r) {
        $nm = trim((string)($r['name'] ?? ''));
        $ph = trim((string)($r['phone'] ?? ''));
        $per = (($r['period'] ?? '') === '下午' || ($r['period'] ?? '') === '晚上') ? '下午' : '上午';
        $slot = trim((string)($r['time_slot'] ?? ''));
        if ($nm === '' || $ph === '' || $slot === '') { $skip[] = ($nm ?: '未知名') . '（信息不完整）'; continue; }
        if (!preg_match('/^\d{1,2}:\d{2}$/', $slot)) { $skip[] = $nm . '（时间格式无效）'; continue; }
        $slot = sprintf('%02d:%02d', (int)substr($slot, 0, strpos($slot, ':')), (int)substr($slot, strpos($slot, ':') + 1));
        $valid[] = ['name' => $nm, 'phone' => $ph, 'period' => $per, 'time' => $slot];
    }
    usort($valid, fn($a, $b) => strcmp($a['period'] . $a['time'], $b['period'] . $b['time']));
    /* 每时段生成 10 分钟格序列，并标记已被占用的时间 */
    /* 去重比对走盲索引（name_h/phone_h）：本表姓名与号码是密文，拿明文去比永远不命中，
     * 结果就是"同一个人当天能被导入 N 次"——而且不报错，只是多出几行看着像重复录入。 */
    $stChk = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE name_h=? AND phone_h=? AND visit_date=? AND status NOT IN ('cancelled','noshow')");
    $stMax = $pdo->prepare("SELECT IFNULL(MAX(queue_no),0) FROM appointments WHERE doctor=? AND visit_date=? AND time_period=?");
    $stIns = $pdo->prepare("INSERT INTO appointments (name, name_h, gender, age, phone, phone_h, id_card, id_h, dept, doctor, visit_date, time_period, time_slot, queue_no, source) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $slotCache = []; $okN = 0; $queues = [];
    foreach ($valid as $v) {
        $per = $v['period']; $dateP = $date . '|' . $per;
        if (!isset($slotCache[$dateP])) {
            if (!isset($docSes[$per])) { $slotCache[$dateP] = null; }
            else {
                list($ss, $se) = $docSes[$per];
                $s0m = ((int)substr($ss, 0, 2)) * 60 + (int)substr($ss, 3, 2);
                $s1m = ((int)substr($se, 0, 2)) * 60 + (int)substr($se, 3, 2);
                $slots = [];
                for ($t = $s0m; $t < $s1m && count($slots) < 200; $t += 10) $slots[sprintf('%02d:%02d', intdiv($t, 60), $t % 60)] = false;
                $stOcc = $pdo->prepare("SELECT time_slot, COUNT(*) c FROM appointments WHERE doctor=? AND visit_date=? AND time_period=? AND status NOT IN ('cancelled','noshow') GROUP BY time_slot");
                $stOcc->execute([$doctor, $date, $per]);
                foreach ($stOcc->fetchAll() as $o) if (isset($slots[$o['time_slot']])) $slots[$o['time_slot']] = true;
                $slotCache[$dateP] = $slots;
            }
        }
        $slots = $slotCache[$dateP];
        if ($slots === null) { $skip[] = $v['name'] . '（' . $per . '无门诊）'; continue; }
        $nf = name_fields($v['name']); $pf = phone_fields($v['phone']);
        $stChk->execute([$nf['name_h'], $pf['phone_h'], $date]);
        if ((int)$stChk->fetchColumn()) { $skip[] = $v['name'] . '（当天已存在）'; continue; }
        /* 分配下一个空闲格（识别时间越晚越靠后；预留格允许导入占用） */
        $assigned = null;
        $startIdx = array_search($v['time'], array_keys($slots));
        if ($startIdx === false) { /* 识别时间不在格网内（如 12 分钟粒度）：按大小找首个不早于它的格，否则取第一个空格 */
            foreach ($slots as $s => $used) if (!$used && $s >= $v['time']) { $assigned = $s; break; }
        }
        if ($assigned === null) {
            foreach ($slots as $s => $used) if (!$used) { $assigned = $s; break; }
        }
        if ($assigned === null) { $skip[] = $v['name'] . '（' . $per . '号已满）'; continue; }
        $slots[$assigned] = true; $slotCache[$dateP] = $slots;
        $stMax->execute([$doctor, $date, $per]);
        $q = (int)$stMax->fetchColumn() + 1; $queues[$per] = $q;
        $idf = id_fields('');
        $stIns->execute([$nf['name'], $nf['name_h'], '未知', '', $pf['phone'], $pf['phone_h'], $idf['id_card'], $idf['id_h'], '中医科', $doctor, $date, $per, $assigned, $q, '导入']);
        $okN++;
    }
    ok(['imported' => $okN, 'skipped' => $skip]);
}

/* 预约一键转接诊：复用/新建患者档案 + 建 waiting visit + 预约标记 in_visit */
case 'appt_walkin': {
    $id = (int)($_POST['id'] ?? 0);
    $uid = (int)($_SESSION['uid'] ?? 1);
    $st = $pdo->prepare("SELECT * FROM appointments WHERE id=? AND status IN ('pending','called')");
    $st->execute([$id]);
    $ap = $st->fetch();
    if (!$ap) fail('预约不存在或已接诊');
    $pdo->beginTransaction();
    $pid = phone_lookup_id($pdo, (string)$ap['phone'], (string)$ap['name']); /* 等值对档走盲索引，加密后 WHERE phone=? 一条都命中不了 */
    if (!$pid) {
        $pf = phone_fields((string)$ap['phone']);
        $nf = name_fields((string)$ap['name']);
        $idf = id_fields((string)($ap['id_card'] ?? ''));
        $ins = $pdo->prepare('INSERT INTO patients (name, name_h, gender, age, phone, phone_h, id_card, id_h, py_abbr, clinic_id) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $ins->execute([$nf['name'], $nf['name_h'], '未知', (string)($ap['age'] ?? ''), $pf['phone'], $pf['phone_h'],
                       $idf['id_card'], $idf['id_h'], py_abbr((string)$ap['name']), chain_current_id($pdo)]);
        $pid = (int)$pdo->lastInsertId();
        phone_index_sync($pdo, $pid, (string)$ap['phone']);
        name_index_sync($pdo, $pid, (string)$ap['name']);
        id_index_sync($pdo, $pid, (string)($ap['id_card'] ?? ''));
        $pdo->prepare('UPDATE patients SET archive_no=? WHERE id=?')->execute(['OPD' . str_pad((string)$pid, 6, '0', STR_PAD_LEFT), $pid]);
    }
    $apptReg = max(0, (float)($ap['reg_fee'] ?? 10));
    $pdo->prepare('INSERT INTO visits (patient_id, doctor_id, status, reg_fee, clinic_id, doctor_name_snap) VALUES (?,?,?,?,?,?)')
        ->execute([$pid, $uid, 'waiting', $apptReg, chain_current_id($pdo), labels_doctor_now($pdo, (int)$uid)]); /* 沿用预约上的挂号费 */
    $vid = (int)$pdo->lastInsertId();
    fee_visit_apply($pdo, $vid, $apptReg); /* 建就诊即写合计 */
    /* 写回 visit_id：面板「完成」据此走 finish_visit，避免只改预约留下悬空 waiting 就诊 */
    $pdo->prepare("UPDATE appointments SET status='in_visit', visit_id=? WHERE id=?")->execute([$vid, $id]);
    $pdo->commit();
    ok(['visit_id' => $vid, 'patient_id' => $pid]);
}

/* 医生端代录预约（现场挂号/电话/复诊），可占用预留号 */
case 'appt_admin_book': {
    require_perm('queue_manage');
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $idc = preg_replace('/\s+/', '', trim($_POST['id_card'] ?? ''));
    $doctor = trim($_POST['doctor'] ?? '');
    $date = trim($_POST['date'] ?? '');
    $period = ($_POST['period'] ?? '上午') === '下午' ? '下午' : '上午';
    $slot = trim($_POST['time_slot'] ?? '');
    $source = in_array($_POST['source'] ?? '', ['现场', '电话', '复诊']) ? $_POST['source'] : '现场';
    if ($name === '' || $phone === '' || !$doctor || $slot === '') fail('缺少必要信息');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    /* 容量校验：与患者端 appt_slots_view 规则一致（时段总容量 + 单格容量，预留格可占） */
    $cfg = json_decode((string)$pdo->query("SELECT v FROM appt_settings WHERE k='" . appt_doctors_key(appt_clinic_code()) . "'")->fetchColumn() ?: "[]", true) ?: [];
    $doc = null;
    foreach ($cfg as $d0) if (($d0['name'] ?? '') === $doctor) { $doc = $d0; break; }
    if (!$doc) fail('医生不存在');
    $wd = (int)date('w', strtotime($date));
    $daySessions = $doc['week'][(string)$wd] ?? [];
    $ses = null;
    foreach ($daySessions as $s0) if (($s0['p'] ?? '') === $period) { $ses = $s0; break; }
    if (!$ses) fail($doctor . ' 当日' . $period . '无门诊');
    if ($slot < $ses['s'] || $slot >= $ses['e']) fail('所选时间不在 ' . $ses['s'] . '-' . $ses['e'] . ' 内');
    $cap = max(1, (int)($ses['cap'] ?? 15));
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor=? AND visit_date=? AND time_period=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$doctor, $date, $period]);
    if ((int)$st->fetchColumn() >= $cap) fail($period . '号已约满（共 ' . $cap . ' 个）');
    $dur = ((int)substr($ses['e'], 0, 2)) * 60 + (int)substr($ses['e'], 3, 2) - (((int)substr($ses['s'], 0, 2)) * 60 + (int)substr($ses['s'], 3, 2));
    $nSlots = max(1, intdiv($dur, 10)); /* 固定 10 分钟一格 */
    $cap = $nSlots;
    $perSlotCap = 1;
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor=? AND visit_date=? AND time_period=? AND time_slot=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$doctor, $date, $period, $slot]);
    if ((int)$st->fetchColumn() >= $perSlotCap) fail('该时间段已约满（容量 ' . $perSlotCap . '），请选相邻时间');
    $nf = name_fields($name); $pf = phone_fields($phone);
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE name_h=? AND phone_h=? AND visit_date=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$nf['name_h'], $pf['phone_h'], $date]);
    if ((int)$st->fetchColumn()) fail('该患者当天已有预约');
    $st = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor=? AND visit_date=? AND time_period=? AND status NOT IN ('cancelled','noshow')");
    $st->execute([$doctor, $date, $period]);
    $queue = (int)$st->fetchColumn() + 1;
    $idf = id_fields((string)$idc);
    $st = $pdo->prepare("INSERT INTO appointments (name, name_h, gender, age, phone, phone_h, id_card, id_h, dept, doctor, visit_date, time_period, time_slot, queue_no, source, reg_fee) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $st->execute([$nf['name'], $nf['name_h'], ($_POST['gender'] ?? '未知') ?: '未知', trim($_POST['age'] ?? ''), $pf['phone'], $pf['phone_h'], $idf['id_card'], $idf['id_h'], '中医科', $doctor, $date, $period, $slot, $queue, $source, max(0, (float)($_POST['reg_fee'] ?? 10))]);
    ok(['id' => (int)$pdo->lastInsertId(), 'queue_no' => $queue]);
}

/* ==================== 叫号排队台（阶段二第 3 项） ====================
 * 口径：
 *  - 队列次序 = 时段（上午/下午）+ queue_no + id；priority 只作「加急」标记，不参与排序，
 *    加急通过置顶（把号换到该时段最前）实现，避免优先级与号序两套口径互相打架；
 *  - 「过号」不改 queue_no，状态置 noshow 并记 noshow_at/noshow_cnt，仍留在队列里，
 *    可「重新排队」拿到该时段末尾新号，符合门诊过号后重新排队的实际做法；
 *  - 「调序」只交换同日期同时段两条活跃号的 queue_no（活跃 = pending/called/noshow），
 *    不引入小数号，避免与历史整数号冲突；
 *  - 「叫号超时」判定：called 且 called_at 距今 ≥ 10 分钟 → suggest_noshow，只提示不自动过号
 *    （患者可能只是走开，自动过号会误伤）。
 */
case 'appt_admin_list': {
    $d = $_GET['date'] ?? date('Y-m-d');
    $ck = appt_clinic_code();   /* 管理端也按门店看（?clinic=），缺省福俭堂 */
    appt_expire_lazy($pdo);   /* 翻到昨天的排期时，没来的必须已显示为过号 */
    /* 挂起就诊惰性收口：跨天 ≥14 天的，有病历/处方的补完成、三样全空的作废。原先这类只在
     * 联动自检里报一个数字、没有任何入口去处理，未结算挂号费就一直挂着（线上 22 条、1540 元）。
     * 收口是事实修正，不写审计；写审计的是人工的 visit_close_stale / visit_void。 */
    $sweep = visit_stale_sweep($pdo);
    $st = $pdo->prepare("SELECT * FROM appointments WHERE clinic=? AND visit_date=? ORDER BY " . queue_rank());
    $st->execute([$ck, $d]);
    $rows = array_map('queue_row_ext', $st->fetchAll());
    /* 当日到诊口径：到诊=真的来了（就诊中/完成），爽约=没来（过号）。
     * 取消不进分母——提前说过的取消与"约了不来"是两件事，混在一起会让到诊率失真。
     * 叫号中（called）两边都不算：人可能正走进来，也可能走开了。 */
    $stc = $pdo->prepare("SELECT COUNT(*) total,
        IFNULL(SUM(status='pending'),0) pending, IFNULL(SUM(status='called'),0) called,
        IFNULL(SUM(status='in_visit'),0) in_visit, IFNULL(SUM(status='done'),0) done,
        IFNULL(SUM(status='noshow'),0) noshow, IFNULL(SUM(status='cancelled'),0) cancelled
        FROM appointments WHERE clinic=? AND visit_date=?");
    $stc->execute([$ck, $d]);
    $ds = $stc->fetch() ?: [];
    foreach ($ds as $k => $v) $ds[$k] = (int)$v;
    $arrived = $ds['in_visit'] + $ds['done'];
    $due = $arrived + $ds['noshow'];
    $ds['arrived'] = $arrived;
    $ds['due'] = $due;
    $ds['show_rate'] = $due > 0 ? round($arrived / $due, 4) : 0.0;
    $ds['is_past'] = ($d < date('Y-m-d')) ? 1 : 0;
    ok(['list' => $rows, 'timeout_min' => queue_timeout_min(), 'day_stats' => $ds, 'stale_swept' => $sweep]);
}

/* 屏显数据：公开接口（诊室外大屏无需登录），姓名脱敏；只给号、时段、状态与等待时长 */
case 'appt_queue_board': {
    $d = date('Y-m-d');
    $st = $pdo->prepare("SELECT id, name, time_period, queue_no, status, priority, called_at, visit_date
        FROM appointments WHERE visit_date=? AND status IN ('pending','called','in_visit','noshow') ORDER BY " . queue_rank());
    $st->execute([$d]);
    $all = $st->fetchAll();
    $now = null; $next = null; $queue = [];
    foreach ($all as $r) {
        $row = queue_row_ext($r);
        if ($r['status'] === 'in_visit' || ($r['status'] === 'called' && $now === null)) { if ($now === null) $now = $row; }
        $queue[] = [
            'queue_no' => (int)$r['queue_no'], 'name' => queue_mask_name((string)$r['name']),
            'time_period' => $r['time_period'], 'status' => $r['status'],
            'priority' => (int)$r['priority'], 'elapsed_min' => $row['elapsed_min'],
        ];
    }
    foreach ($all as $r) { if ($r['status'] === 'pending') { $next = queue_row_ext($r); break; } }
    $cnt = [];
    foreach ($all as $r) $cnt[$r['status']] = ($cnt[$r['status']] ?? 0) + 1;
    $stats = [
        'waiting' => (int)($cnt['pending'] ?? 0), 'called' => (int)($cnt['called'] ?? 0),
        'in_visit' => (int)($cnt['in_visit'] ?? 0), 'noshow' => (int)($cnt['noshow'] ?? 0),
        'done' => (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE visit_date=CURDATE() AND status='done'")->fetchColumn(),
    ];
    ok([
        'now' => $now ? ['queue_no' => (int)$now['queue_no'], 'name' => $now['name_mask'],
            'status' => $now['status'], 'elapsed_min' => $now['elapsed_min']] : null,
        'next' => $next ? ['queue_no' => (int)$next['queue_no'], 'name' => $next['name_mask']] : null,
        'queue' => $queue, 'stats' => $stats, 'updated_at' => date('Y-m-d H:i:s'),
    ]);
}

/* 叫号：pending→called；called 状态再点即「重复叫号」，累计 call_cnt 供屏显/播报使用 */
case 'appt_call': {
    require_perm('queue_manage');
    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare("SELECT id, name, queue_no, doctor, time_period, status, call_cnt FROM appointments WHERE id=?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) fail('预约不存在', 404);
    $cur = (string)$row['status'];
    if (!in_array($cur, ['pending', 'called'], true)) fail('该预约当前为「' . $cur . '」，不能叫号');
    $repeat = ($cur === 'called');
    $pdo->prepare("UPDATE appointments SET status='called', called_at=NOW(), call_cnt=call_cnt+1 WHERE id=?")->execute([$id]);
    $cnt = (int)$row['call_cnt'] + 1;
    $speak = '请 ' . (int)$row['queue_no'] . ' 号 ' . (string)$row['name'] . ' 到'
        . (trim((string)$row['doctor']) !== '' ? (string)$row['doctor'] : '诊室') . '就诊';
    audit_write('appt_call', 'appointment', (string)$id, [
        'summary' => ($repeat ? '重复叫号（第 ' . $cnt . ' 次）' : '叫号') . '：' . (int)$row['queue_no'] . ' 号',
        'before' => ['status' => $cur], 'after' => ['status' => 'called', 'call_cnt' => $cnt],
    ]);
    webhook_emit_safe($pdo, 'appt.changed', ['appt_id' => $id, 'action' => 'called', 'queue_no' => (int)$row['queue_no'],
        'call_cnt' => $cnt, 'repeat' => $repeat]);
    ok(['called' => $id, 'repeat' => $repeat, 'call_cnt' => $cnt, 'speak' => $speak]);
}

/* 调序：up/down 与相邻活跃号交换号序，top/bottom 与该时段首/末活跃号交换，并打加急标记 */
case 'appt_reorder': {
    require_perm('queue_manage');
    $id = (int)($_POST['id'] ?? 0);
    $dir = (string)($_POST['dir'] ?? '');
    if (!in_array($dir, ['up', 'down', 'top', 'bottom'], true)) fail('调序方向错误');
    $st = $pdo->prepare("SELECT id, visit_date, time_period, queue_no, status, priority FROM appointments WHERE id=?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) fail('预约不存在', 404);
    if (!in_array((string)$row['status'], ['pending', 'called', 'noshow'], true)) fail('仅待诊/叫号中/过号的号可调序');
    $st = $pdo->prepare("SELECT id, queue_no, status FROM appointments
        WHERE visit_date=? AND time_period=? AND status IN ('pending','called','noshow')
        ORDER BY queue_no ASC, id ASC");
    $st->execute([$row['visit_date'], $row['time_period']]);
    $list = $st->fetchAll();
    $idx = -1;
    foreach ($list as $i => $x) if ((int)$x['id'] === $id) { $idx = $i; break; }
    if ($idx < 0) fail('该号不在当前队列中');
    $target = null;
    if ($dir === 'up') { if ($idx === 0) fail('已是该时段最前一位'); $target = $list[$idx - 1]; }
    if ($dir === 'down') { if ($idx === count($list) - 1) fail('已是该时段最后一位'); $target = $list[$idx + 1]; }
    if ($dir === 'top') { if ($idx === 0) fail('已是该时段最前一位'); $target = $list[0]; }
    if ($dir === 'bottom') { if ($idx === count($list) - 1) fail('已是该时段最后一位'); $target = $list[count($list) - 1]; }
    /* 交换号序（事务内两条同时改，避免中途出现重号） */
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE appointments SET queue_no=? WHERE id=?')->execute([(int)$target['queue_no'], $id]);
        $pdo->prepare('UPDATE appointments SET queue_no=? WHERE id=?')->execute([(int)$row['queue_no'], (int)$target['id']]);
        /* 加急标记：置顶打标，其余方向清掉（否则屏显一直显示「加急」） */
        if ($dir === 'top') $pdo->prepare('UPDATE appointments SET priority=1 WHERE id=?')->execute([$id]);
        if ($dir === 'bottom') $pdo->prepare('UPDATE appointments SET priority=0 WHERE id=?')->execute([$id]);
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        fail('调序失败：' . $e->getMessage());
    } catch (Exception $e) {
        $pdo->rollBack();
        fail('调序失败');
    }
    audit_write('appt_reorder', 'appointment', (string)$id, [
        'summary' => '调序（' . ['up' => '上移', 'down' => '下移', 'top' => '置顶', 'bottom' => '置末'][$dir] . '）',
        'before' => ['queue_no' => (int)$row['queue_no']], 'after' => ['queue_no' => (int)$target['queue_no']],
    ]);
    ok(['id' => $id, 'dir' => $dir, 'queue_no' => (int)$target['queue_no']]);
}

/* 重新排队：过号/取消/待诊都可重排到该时段末尾拿新号；过号次数与重排次数分别累计 */
case 'appt_requeue': {
    require_perm('queue_manage');
    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare("SELECT id, name, visit_date, time_period, queue_no, status, noshow_cnt, requeue_cnt FROM appointments WHERE id=?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) fail('预约不存在', 404);
    if (!in_array((string)$row['status'], ['noshow', 'cancelled', 'pending', 'called'], true)) fail('该预约当前为「' . $row['status'] . '」，不能重新排队');
    $st = $pdo->prepare("SELECT IFNULL(MAX(queue_no),0) FROM appointments WHERE visit_date=? AND time_period=?");
    $st->execute([$row['visit_date'], $row['time_period']]);
    $new = (int)$st->fetchColumn() + 1;
    $pdo->prepare("UPDATE appointments SET status='pending', queue_no=?, called_at=NULL, noshow_at=NULL, finished_at=NULL,
        priority=0, requeue_cnt=requeue_cnt+1 WHERE id=?")->execute([$new, $id]);
    $rc = (int)$row['requeue_cnt'] + 1;
    audit_write('appt_requeue', 'appointment', (string)$id, [
        'summary' => '重新排队：新号 ' . $new . '（原 ' . (int)$row['queue_no'] . ' 号，今日过号 ' . (int)$row['noshow_cnt'] . ' 次）',
        'before' => ['status' => (string)$row['status'], 'queue_no' => (int)$row['queue_no']],
        'after' => ['status' => 'pending', 'queue_no' => $new, 'requeue_cnt' => $rc],
    ]);
    ok(['id' => $id, 'queue_no' => $new, 'requeue_cnt' => $rc, 'noshow_cnt' => (int)$row['noshow_cnt']]);
}

case 'appt_set_status': {
    require_perm('queue_manage');
    $id = (int)($_POST['id'] ?? 0);
    $s = $_POST['status'] ?? '';
    $map = ['in_visit' => 'in_visit', 'done' => 'done', 'cancelled' => 'cancelled', 'noshow' => 'noshow', 'pending' => 'pending'];
    if (!isset($map[$s])) fail('状态错误');
    /* 单医生同时只看一位：开始新就诊时，其他「就诊中」自动回退待诊（防误点多开导致横幅残留） */
    if ($s === 'in_visit') $pdo->prepare("UPDATE appointments SET status='pending', called_at=NULL WHERE status='in_visit' AND visit_date=CURDATE() AND id != ?")->execute([$id]);
    /* 过号：记过号时间与次数，供重新排队与屏显统计使用 */
    if ($s === 'noshow') {
        $pdo->prepare("UPDATE appointments SET status='noshow', noshow_at=NOW(), noshow_cnt=noshow_cnt+1,
            finished_at=NOW() WHERE id=?")->execute([$id]);
    } else {
        $pdo->prepare("UPDATE appointments SET status=?, finished_at=IF(? IN ('done','cancelled'), NOW(), finished_at) WHERE id=?")->execute([$s, $s, $id]);
    }
    webhook_emit_safe($pdo, 'appt.changed', ['appt_id' => $id, 'action' => 'status', 'status' => $s]);
    ok(['updated' => $id, 'status' => $s]);
}
/* 工作汇总：门诊当日经营/接诊真实数据（口径与 analytics_overview 一致：收入=visits.total_fee；全部数字来自库，无写死值） */
case 'work_summary': {
    $d = trim($_GET['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $d = (string)$pdo->query("SELECT CURDATE()")->fetchColumn();
    $d0 = $d . ' 00:00:00'; $d1 = $d . ' 23:59:59';

    /* 就诊：人次 / 已完成 / 收入合计 / 挂号时段（按挂号小时切分上午下午） */
    $st = $pdo->prepare("SELECT COUNT(*) total, SUM(status='done') done_cnt, COALESCE(SUM(total_fee),0) revenue,
        SUM(HOUR(registered_at)<12) am_cnt, SUM(HOUR(registered_at)>=12) pm_cnt
        FROM visits WHERE registered_at BETWEEN ? AND ?");
    $st->execute([$d0, $d1]); $v = $st->fetch() ?: [];

    /* 预约：当日各状态计数 */
    $st = $pdo->prepare("SELECT COUNT(*) total, SUM(status='pending') pending, SUM(status='called') called,
        SUM(status='in_visit') in_visit, SUM(status='done') done_cnt, SUM(status='cancelled') cancelled,
        SUM(status='noshow') noshow FROM appointments WHERE visit_date=?");
    $st->execute([$d]); $a = $st->fetch() ?: [];

    /* 当日新增患者（未删除档案） */
    $st = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE created_at BETWEEN ? AND ? AND is_deleted=0");
    $st->execute([$d0, $d1]); $newPts = (int)$st->fetchColumn();

    /* 近7日趋势（截至所选日期，按日人次/收入）：骨架日期用数据库日期函数生成，避免 PHP/MySQL 时区不一致 */
    $st = $pdo->prepare("SELECT DATE(registered_at) d, COUNT(*) c, COALESCE(SUM(total_fee),0) f
        FROM visits WHERE registered_at >= DATE_SUB(?, INTERVAL 6 DAY) AND registered_at <= ? GROUP BY DATE(registered_at)");
    $st->execute([$d, $d1]);
    $map = [];
    foreach ($st->fetchAll() as $r) $map[(string)$r['d']] = $r;
    $st = $pdo->prepare("SELECT DATE_SUB(?, INTERVAL n DAY) d FROM (SELECT 6 n UNION SELECT 5 UNION SELECT 4 UNION SELECT 3 UNION SELECT 2 UNION SELECT 1 UNION SELECT 0) t ORDER BY d");
    $st->execute([$d]);
    $trend = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dd) {
        $r = $map[(string)$dd] ?? null;
        $trend[] = ['date' => (string)$dd, 'visits' => (int)($r['c'] ?? 0), 'revenue' => round((float)($r['f'] ?? 0), 2)];
    }

    /* 按医生分布（当日就诊）：users 表只有 username 无 name，取 username；
       若就诊仅一个医生且预约表仅一个医生名（单医生诊所），用该名；否则回退「医生#id」，不编造姓名 */
    $names = [];
    foreach ($pdo->query("SELECT id, username FROM users")->fetchAll() as $u) {
        $u = trim((string)$u['username']);
        if ($u !== '') $names[(int)$u['id']] = $u;
    }
    $apptDocs = $pdo->query("SELECT DISTINCT doctor FROM appointments WHERE doctor IS NOT NULL AND doctor<>''")->fetchAll(PDO::FETCH_COLUMN);
    $st = $pdo->prepare("SELECT doctor_id, COUNT(*) c, COALESCE(SUM(total_fee),0) f
        FROM visits WHERE registered_at BETWEEN ? AND ? GROUP BY doctor_id ORDER BY c DESC");
    $st->execute([$d0, $d1]);
    $byDoctor = [];
    foreach ($st->fetchAll() as $r) {
        $uid = (int)$r['doctor_id'];
        $nm = isset($names[$uid]) && (string)$names[$uid] !== '' ? (string)$names[$uid]
            : (count($apptDocs) === 1 ? (string)$apptDocs[0] : labels_doctor($uid, []));
        $byDoctor[] = ['doctor' => $nm, 'visits' => (int)$r['c'], 'revenue' => round((float)$r['f'], 2)];
    }

    /* 时段分布：就诊按挂号时间（上午<12:00 / 下午≥12:00）+ 预约按 time_period */
    $period = ['上午' => ['visits' => 0, 'appts' => 0], '下午' => ['visits' => 0, 'appts' => 0]];
    $period['上午']['visits'] = (int)($v['am_cnt'] ?? 0);
    $period['下午']['visits'] = (int)($v['pm_cnt'] ?? 0);
    $st = $pdo->prepare("SELECT time_period, COUNT(*) c FROM appointments WHERE visit_date=? GROUP BY time_period");
    $st->execute([$d]);
    foreach ($st->fetchAll() as $r) {
        $p0 = trim((string)$r['time_period']) ?: '未知';
        if (!isset($period[$p0])) $period[$p0] = ['visits' => 0, 'appts' => 0];
        $period[$p0]['appts'] = (int)$r['c'];
    }
    $byPeriod = [];
    foreach ($period as $k => $x) $byPeriod[] = ['period' => $k, 'visits' => (int)$x['visits'], 'appts' => (int)$x['appts']];

    ok([
        'date' => $d,
        'visits' => ['total' => (int)($v['total'] ?? 0), 'done' => (int)($v['done_cnt'] ?? 0),
            'revenue' => round((float)($v['revenue'] ?? 0), 2), 'new_patients' => $newPts],
        'appts' => ['total' => (int)($a['total'] ?? 0), 'pending' => (int)($a['pending'] ?? 0), 'called' => (int)($a['called'] ?? 0),
            'in_visit' => (int)($a['in_visit'] ?? 0), 'done' => (int)($a['done_cnt'] ?? 0),
            'cancelled' => (int)($a['cancelled'] ?? 0), 'noshow' => (int)($a['noshow'] ?? 0)],
        'trend7' => $trend,
        'by_doctor' => $byDoctor,
        'by_period' => $byPeriod,
    ]);
}
/* 诊前提醒：某日期的预约清单（默认明天），供短信/微信提醒 */
case 'appt_remind_list': {
    require_perm('queue_manage');
    $d = $_GET['date'] ?? date('Y-m-d', strtotime('+1 day'));
    $st = $pdo->prepare("SELECT name, gender, age, phone, visit_date, time_period, time_slot, doctor, queue_no FROM appointments WHERE visit_date=? AND status='pending' ORDER BY time_period, time_slot, queue_no");
    $st->execute([$d]);
    ok(['date' => $d, 'list' => $st->fetchAll()]);
}

case 'appt_slots_get': {
    ok(['am_slots' => (int)($pdo->query("SELECT v FROM appt_settings WHERE k='am_slots'")->fetchColumn() ?: 10),
        'pm_slots' => (int)($pdo->query("SELECT v FROM appt_settings WHERE k='pm_slots'")->fetchColumn() ?: 10),
        'reserve' => (int)($pdo->query("SELECT v FROM appt_settings WHERE k='reserve_slots'")->fetchColumn() ?: 0)]);
}
case 'appt_slots_set': {
    require_perm('queue_manage');
    $am = max(1, min(50, (int)($_POST['am_slots'] ?? 10)));
    $pm = max(1, min(50, (int)($_POST['pm_slots'] ?? 10)));
    $rv = max(0, min(20, (int)($_POST['reserve_slots'] ?? 0)));
    $pdo->prepare("INSERT INTO appt_settings (k, v) VALUES ('am_slots', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)")->execute([$am]);
    $pdo->prepare("INSERT INTO appt_settings (k, v) VALUES ('pm_slots', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)")->execute([$pm]);
    $pdo->prepare("INSERT INTO appt_settings (k, v) VALUES ('reserve_slots', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)")->execute([$rv]);
    ok(['am_slots' => $am, 'pm_slots' => $pm, 'reserve' => $rv]);
}

/* 今日队列 + 患者列表 + 历史就诊 */
/* 删除患者（软删除：病历/处方数据保留，仅从列表隐藏） */
case 'del_patient': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者 ID');
    $pdo->prepare('UPDATE patients SET is_deleted = 1 WHERE id = ?')->execute([$pid]);
    ok(['deleted' => $pid]);
}

/* ===== 医生后台患者管理：列表/详情/全字段保存/恢复 ===== */
case 'patient_list': {
    $q = trim($_GET['q'] ?? $_POST['q'] ?? '');
    $showDel = ($_GET['show_deleted'] ?? $_POST['show_deleted'] ?? '') === '1';
    $gender = trim($_GET['gender'] ?? '');
    $ageMin = (int)($_GET['age_min'] ?? 0);
    $ageMax = (int)($_GET['age_max'] ?? 0);
    $vmin = (int)($_GET['vmin'] ?? 0);
    $days = (int)($_GET['days'] ?? 0);
    $sort = trim($_GET['sort'] ?? '');
    $sql = "SELECT p.*, (SELECT COUNT(*) FROM visits v WHERE v.patient_id = p.id) AS visit_cnt,
            (SELECT MAX(v.registered_at) FROM visits v WHERE v.patient_id = p.id) AS last_visit,
            (SELECT COALESCE(SUM(v.total_fee),0) FROM visits v WHERE v.patient_id = p.id) AS total_fee
            FROM patients p WHERE 1";
    $params = [];
    /* 患者查询按当前门店过滤；总部要横着看时传 all_clinics=1（只对 admin 放开，避免店员误看别店客户） */
    $allStore = ((int)($_GET['all_clinics'] ?? 0) === 1) && (current_user()['role'] === 'admin');
    if (!$allStore) { $sql .= ' AND p.clinic_id = ?'; $params[] = chain_current_id($pdo); }
    if (!$showDel) { $sql .= ' AND p.is_deleted = 0'; }
    if ($q !== '') {
        $sql .= ' AND (p.archive_no LIKE ? OR p.member_card LIKE ?';
        $like = '%' . $q . '%';
        array_push($params, $like, $like);
        /* 姓名与身份证加密后不能 LIKE（密文里根本没有原文片段，一条都命中不了），
         * 改走子串盲索引取患者 id 清单，口径见 lib/name.php。
         * null=这一路不参与（查询串为空）；空数组=有串但谁都不命中——两者不能混。 */
        $nids = name_search_ids($pdo, $q);
        if ($nids) {
            $sql .= ' OR p.id IN (' . implode(',', array_fill(0, count($nids), '?')) . ')';
            array_push($params, ...$nids);
        }
        $iids = id_search_ids($pdo, $q);
        if ($iids) {
            $sql .= ' OR p.id IN (' . implode(',', array_fill(0, count($iids), '?')) . ')';
            array_push($params, ...$iids);
        }
        /* 手机号加密后不能 LIKE，改走盲索引取患者 id 清单（口径见 lib/phone.php）。
         * null=查询串里没有数字（电话这一路不参与）；空数组=有数字但谁都不命中。 */
        $pids = phone_search_ids($pdo, $q);
        if ($pids) {
            $sql .= ' OR p.id IN (' . implode(',', array_fill(0, count($pids), '?')) . ')';
            array_push($params, ...$pids);
        }
        /* 简拼：查询串含拉丁字母时按 py_abbr 匹配（lcx → 李晨曦），中文查询不加此条件 */
        if (preg_match('/[A-Za-z]/', $q)) {
            $sql .= ' OR p.py_abbr LIKE ?';
            $params[] = '%' . strtolower(preg_replace('/[^A-Za-z0-9]/', '', $q)) . '%';
        }
        $sql .= ')';
    }
    if (in_array($gender, ['男','女','未知'], true)) { $sql .= ' AND p.gender=?'; $params[] = $gender; }
    if ($ageMin > 0) { $sql .= ' AND CAST(p.age AS UNSIGNED)>=?'; $params[] = $ageMin; }
    if ($ageMax > 0) { $sql .= ' AND CAST(p.age AS UNSIGNED)<=?'; $params[] = $ageMax; }
    if ($vmin > 0) {
        $sql .= ' AND (SELECT COUNT(*) FROM visits v2 WHERE v2.patient_id=p.id)>=?'; $params[] = $vmin;
    }
    if ($days > 0) {
        $sql .= ' AND EXISTS (SELECT 1 FROM visits v3 WHERE v3.patient_id=p.id AND v3.registered_at>=DATE_SUB(NOW(), INTERVAL ? DAY))';
        $params[] = $days;
    }
    switch ($sort) {
        case 'fee':   $sql .= ' ORDER BY total_fee DESC'; break;
        case 'visits':$sql .= ' ORDER BY visit_cnt DESC'; break;
        case 'last':  $sql .= ' ORDER BY last_visit DESC'; break;
        /* 按姓名排序：密文排序等于随机序，改按简拼 py_abbr（拼音库只给简拼，没有全拼）。
         * 同简拼的人再按 id 兜底，避免每次刷新顺序乱跳。 */
        case 'name':  $sql .= ' ORDER BY p.py_abbr ASC, p.id ASC'; break;
        default:      $sql .= ' ORDER BY p.id DESC';
    }
    $sql .= ' LIMIT 1000';
    $st = $pdo->prepare($sql); $st->execute($params);
    $patients = $st->fetchAll();

    /* 头部统计：患者总数 / 30日活跃 / 30日新增 / 复诊率 */
    $stat = $pdo->query("SELECT
        (SELECT COUNT(*) FROM patients WHERE is_deleted=0) AS total,
        (SELECT COUNT(DISTINCT v.patient_id) FROM visits v JOIN patients px ON px.id=v.patient_id WHERE px.is_deleted=0 AND v.registered_at>=DATE_SUB(NOW(), INTERVAL 30 DAY)) AS active30,
        (SELECT COUNT(*) FROM patients WHERE is_deleted=0 AND created_at>=DATE_SUB(NOW(), INTERVAL 30 DAY)) AS new30,
        (SELECT COUNT(*) FROM visits WHERE visit_type='复诊') AS revisit_cnt,
        (SELECT COUNT(*) FROM visits WHERE visit_type IN ('初诊','复诊')) AS typed_cnt")->fetch();
    $revisitRate = ((int)$stat['typed_cnt'] > 0) ? round((int)$stat['revisit_cnt'] / (int)$stat['typed_cnt'] * 100, 1) : 0;
    ok(['patients' => $patients, 'stat' => [
        'total' => (int)$stat['total'], 'active30' => (int)$stat['active30'],
        'new30' => (int)$stat['new30'], 'revisit_rate' => $revisitRate,
    ]]);
}
case 'patient_get': {
    $pid = (int)($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者 ID');
    $st = $pdo->prepare('SELECT * FROM patients WHERE id=?'); $st->execute([$pid]);
    $p = $st->fetch(); if (!$p) fail('患者不存在', 404);
    ok(['patient' => $p]);
}
case 'patient_admin_save': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    if ($name === '') fail('姓名必填');
    $gender = in_array($_POST['gender'] ?? '', ['男', '女', '未知']) ? $_POST['gender'] : '未知';
    $pf = phone_fields(trim($_POST['phone'] ?? ''));
    $nf = name_fields($name);                        /* 姓名/证件号加密与盲索引同一次写入 */
    $idf = id_fields(trim($_POST['id_card'] ?? ''));
    $fields = [$nf['name'], $nf['name_h'], $gender, trim($_POST['age'] ?? ''), ($_POST['birthdate'] ?? '') ?: null,
               $pf['phone'], $pf['phone_h'], $idf['id_card'], $idf['id_h'],
               /* 住址/过敏史/备注三列入库加密（见 lib/crypt.php crypt_text_cols）；
                  空串原样返回，所以"清空该字段"照样能用（crypt_enc 不把空串加密成密文） */
               crypt_enc(trim($_POST['address'] ?? '')),
               crypt_enc(trim($_POST['allergy'] ?? '')),
               crypt_enc(trim($_POST['note'] ?? ''))];
    if ($pid > 0) {
        $st = $pdo->prepare('SELECT id FROM patients WHERE id=?'); $st->execute([$pid]);
        if (!$st->fetch()) fail('患者不存在', 404);
        $st = $pdo->prepare('UPDATE patients SET name=?, name_h=?, gender=?, age=?, birthdate=?, phone=?, phone_h=?, id_card=?, id_h=?, address=?, allergy=?, note=?, py_abbr=? WHERE id=?');
        $fields[] = py_abbr($name); /* 改名后简拼必须同步，否则搜旧简拼仍命中 */
        $fields[] = $pid;
        $st->execute($fields);
        phone_index_sync($pdo, $pid, trim($_POST['phone'] ?? ''));
        name_index_sync($pdo, $pid, $name);         /* 改名后子串索引必须重建，否则搜新名命中不了 */
        id_index_sync($pdo, $pid, trim($_POST['id_card'] ?? ''));
        ok(['patient_id' => $pid]);
    }
    $st = $pdo->prepare('INSERT INTO patients (name, name_h, gender, age, birthdate, phone, phone_h, id_card, id_h, address, allergy, note, py_abbr, clinic_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $fields[] = py_abbr($name);
    $fields[] = chain_current_id($pdo);
    $st->execute($fields);
    $newId = (int)$pdo->lastInsertId();
    phone_index_sync($pdo, $newId, trim($_POST['phone'] ?? ''));
    name_index_sync($pdo, $newId, $name);
    id_index_sync($pdo, $newId, trim($_POST['id_card'] ?? ''));
    $pdo->prepare('UPDATE patients SET archive_no=? WHERE id=?')->execute(['OPD' . str_pad((string)$newId, 6, '0', STR_PAD_LEFT), $newId]);
    ok(['patient_id' => $newId]);
}
case 'patient_restore': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者 ID');
    $pdo->prepare('UPDATE patients SET is_deleted = 0 WHERE id = ?')->execute([$pid]);
    ok(['restored' => $pid]);
}

/* ===== 患者重复建档：扫描候选 / 合并 =====
 * 建档没有强约束（手写建档、历史导入、微信自助三条路都能落新档案），同一个人落成两份档案后，
 * 就诊记录被拆到两边：患者自己在微诊所看到半截病史，医生翻到的是两个"陌生人"。
 * 口径见 lib/merge.php 文件头——手机号不能单独作判据（一家人共用一个号），所以只给候选不自动合。 */
case 'patient_dup_scan': {
    require_perm('patient_view');
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 200)));
    try { ok(patient_dup_scan($pdo, $limit)); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
}
case 'patient_merge': {
    require_perm('patient_edit');
    $keep = (int)($_POST['keep_id'] ?? 0);
    $src  = (int)($_POST['merge_id'] ?? 0);
    try { $r = patient_merge($pdo, $keep, $src); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    catch (Throwable $e) { fail('合并失败，已整体回滚：' . $e->getMessage()); }
    $mv = [];
    foreach ($r['moved'] as $t => $n) $mv[] = $t . ' ' . $n;
    audit_write('patient_merge', 'patient', (string)$keep, [
        'patient_id' => $keep,
        'summary' => '合并重复档案：#'.$src.' 并入 #'.$keep
            . '（改挂 ' . ($mv ? implode('、', $mv) : '无业务记录') . '；源档案已软删除'
            . ($r['sealed_card'] ? '；源会员卡封存，余额 ' . $r['sealed_card']['balance'] . ' 未相加' : '') . '）',
        'before' => $r['before'], 'after' => $r['after'],
    ]);
    ok($r);
}

/* 接口鉴权覆盖面：把「漏角色闸」变成一条可查的数字。
 * 登录闸不等于角色闸——除公开接口外所有登录角色都能进，角色闸才决定谁能写。
 * 漏一个不报错，只是「本来该拦住的人也能改」，没有任何运行时症状。 */
case 'auth_matrix': {
    require_perm('sec_view');
    $r = api_auth_scan();
    ok(['total' => $r['total'], 'exempt' => $r['exempt'], 'missing' => $r['missing'], 'ok' => $r['ok'],
        'public' => api_public_acts()]);
}

/* 引用完整性：孤儿行扫描 + 改挂清单漏项 + 无归属记录清理。
 * 挂空引用（指向已删父行）不报错、不崩，症状是判据看不见（IS NULL 判据漏掉它）、
 * 内容看不见（按父行查不到）、统计偏少（JOIN 直接漏行）。 */
case 'ref_check': {
    require_perm('patient_view');
    $scan = ref_orphan_scan($pdo);
    $pm = patient_ref_missing($pdo);
    $pg = ref_purge_unowned($pdo, true);
    ok(['scan' => $scan, 'missing' => $pm['missing'], 'have' => $pm['have'],
        'clean' => $pm['ok'], 'purgeable' => $pg,
        'whitelist' => ref_orphan_whitelist()]);
}

/* 清理无归属内容（病历/审核留痕这类只有 visit 一条父链的记录）。
 * 只删「内容无处可归」的表；有钱在里面的（收费/发药/处方）只报不删。留痕写审计。 */
case 'ref_purge': {
    require_perm('patient_edit');
    $r = ref_purge_unowned($pdo, false);
    if ($r['total'] > 0) {
        $mv = [];
        foreach ($r['tables'] as $t => $n) $mv[] = $t . ' ' . $n;
        audit_write('ref_purge', 'ref', 'orphan', ['summary' => '清理无归属记录 ' . $r['total'] . ' 条（' . implode('、', $mv) . '）']);
    }
    ok($r);
}

/* 医案更新（index.php 编辑） */
case 'case_update': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $pdo->prepare('UPDATE cases SET patient_name=?, gender=?, age=?, chief_complaint=? WHERE id=?')
        ->execute([trim($_POST['patient_name'] ?? ''), ($_POST['gender'] ?? '未知') ?: '未知',
                   trim($_POST['age'] ?? ''), trim($_POST['chief_complaint'] ?? ''), $cid]);
    ok(['updated' => $cid]);
}

/* 删除医案（软删除） */
case 'case_del': {
    $cid = (int)($_POST['case_id'] ?? 0);
    check_owner($cid);
    $pdo->prepare('UPDATE cases SET is_deleted = 1 WHERE id = ?')->execute([$cid]);
    ok(['deleted' => $cid]);
}

case 'queue': {
    $uid = (int)($_SESSION['uid'] ?? 1);
    /* 按当前门店过滤：多店环境下不串店——否则 A 店医生会在队列里看到 B 店的病人 */
    $cid = chain_current_id($pdo);
    $today = $pdo->prepare("SELECT v.id, v.status, v.reg_fee, v.registered_at, v.case_id, p.id AS patient_id, p.name, p.gender, p.age, p.phone
        FROM visits v JOIN patients p ON p.id = v.patient_id
        WHERE v.doctor_id = ? AND DATE(v.registered_at) = CURDATE() AND p.is_deleted = 0 AND v.clinic_id = ?
        ORDER BY FIELD(v.status,'waiting','in_visit','done'), v.id DESC");
    $today->execute([$uid, $cid]);
    $hist = $pdo->prepare("SELECT v.id, v.finished_at, r.diagnosis, p.name, v.doctor_id AS uid, v.doctor_name_snap
        FROM visits v JOIN patients p ON p.id = v.patient_id
        LEFT JOIN opd_records r ON r.visit_id = v.id
        WHERE v.doctor_id = ? AND v.status = 'done' AND DATE(v.registered_at) < CURDATE() AND p.is_deleted = 0 AND v.clinic_id = ?
        ORDER BY v.finished_at DESC LIMIT 30");
    $hist->execute([$uid, $cid]);
    /* 历史就诊的接诊医生显示真名：前端原先直接拼「医生#uid」，患者/医生看到的是一串编号。
     * 解析走 lib/labels.php 唯一实现（真名→账号名→医生#id），不在这里再写一份。 */
    $histRows = clinical_dec_rows($hist->fetchAll()); /* 诊断列密文入库 */
    $dn = labels_doctor_map($pdo);
    foreach ($histRows as &$h) {
        $h['doctor_name'] = labels_doctor_row($h, $dn);
    }
    unset($h);
    $apt = $pdo->query("SELECT id, name, phone, time_period, time_slot, queue_no, status
        FROM appointments WHERE visit_date = CURDATE() AND status IN ('pending','called')
        ORDER BY FIELD(time_period,'上午','下午'), time_slot");
    ok(['today' => $today->fetchAll(), 'history' => $histRows, 'appt_today' => $apt->fetchAll()]);
}

/* ==================== 患者标签与家庭档案（阶段二第 4 项） ====================
 * 口径：
 *  - 标签是字典 + 关联两张表，不做「逗号串」直改：串无法统计、无法去重、改名要全表扫。
 *    patients.tags 保留为展示缓存，打标/去标后由关联表整体重写，保证两边不打架；
 *  - 家庭关系一条记录表示「甲 的 某关系 是 乙」，查询时双向取并做反向关系映射
 *    （甲的父亲是乙 ⇒ 乙的子女含甲），这样家庭树不用存两份对称记录；
 *  - 家庭合计口径：成员的就诊次数与 total_fee 直接求和，不按人次去重。
 */
case 'tag_list': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    $cat = trim((string)($_GET['category'] ?? ''));
    $w = '1'; $args = [];
    if ($kw !== '') { $w .= ' AND t.name LIKE ?'; $args[] = '%' . $kw . '%'; }
    if ($cat !== '') { $w .= ' AND t.category=?'; $args[] = $cat; }
    $st = $pdo->prepare("SELECT t.*, (SELECT COUNT(*) FROM patient_tag_links l WHERE l.tag_id=t.id) patient_cnt
        FROM patient_tags t WHERE $w ORDER BY t.category, t.name");
    $st->execute($args);
    $cats = $pdo->query('SELECT category, COUNT(*) c FROM patient_tags GROUP BY category ORDER BY c DESC')->fetchAll();
    ok(['rows' => $st->fetchAll(), 'categories' => $cats]);
}
case 'tag_save': {
    require_perm('patient_edit');
    $id = (int)($_POST['id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $cat = trim((string)($_POST['category'] ?? '')) ?: '自定义';
    $color = trim((string)($_POST['color'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    if ($name === '') fail('标签名不能为空');
    if (mb_strlen($name) > 30) fail('标签名过长（≤30 字）');
    /* 同名唯一：改名撞已有标签直接拒绝，避免关联表被拆成两个同名标签 */
    $st = $pdo->prepare('SELECT id FROM patient_tags WHERE name=? AND id<>?');
    $st->execute([$name, $id]);
    if ($st->fetchColumn()) fail('已存在同名标签「' . $name . '」');
    if ($id > 0) {
        $pdo->prepare('UPDATE patient_tags SET name=?, category=?, color=?, note=? WHERE id=?')
            ->execute([$name, $cat, $color, $note, $id]);
        ok(['id' => $id, 'updated' => true]);
    }
    $pdo->prepare('INSERT INTO patient_tags (name, category, color, note) VALUES (?,?,?,?)')
        ->execute([$name, $cat, $color, $note]);
    ok(['id' => (int)$pdo->lastInsertId(), 'created' => true]);
}
case 'tag_del': {
    require_perm('patient_edit');
    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT COUNT(*) FROM patient_tag_links WHERE tag_id=?');
    $st->execute([$id]);
    $cnt = (int)$st->fetchColumn();
    $pdo->prepare('DELETE FROM patient_tag_links WHERE tag_id=?')->execute([$id]);
    $pdo->prepare('DELETE FROM patient_tags WHERE id=?')->execute([$id]);
    ok(['id' => $id, 'unlinked' => $cnt]);
}
/* 给患者打标/去标：写关联表并重写 patients.tags 展示缓存 */
case 'tag_set': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $tid = (int)($_POST['tag_id'] ?? 0);
    $on = (int)($_POST['on'] ?? 1);
    $st = $pdo->prepare('SELECT name FROM patient_tags WHERE id=?');
    $st->execute([$tid]);
    $tag = (string)$st->fetchColumn();
    if ($tag === '') fail('标签不存在', 404);
    $st = $pdo->prepare('SELECT name FROM patients WHERE id=?');
    $st->execute([$pid]);
    if ($st->fetchColumn() === false) fail('患者不存在', 404);
    if ($on) {
        $pdo->prepare('INSERT INTO patient_tag_links (patient_id, tag_id, uid) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE created_at=created_at')->execute([$pid, $tid, (int)($_SESSION['uid'] ?? 1)]);
    } else {
        $pdo->prepare('DELETE FROM patient_tag_links WHERE patient_id=? AND tag_id=?')->execute([$pid, $tid]);
    }
    tag_sync_cache($pid);
    $st = $pdo->prepare("SELECT t.id, t.name, t.category, t.color FROM patient_tag_links l
        JOIN patient_tags t ON t.id=l.tag_id WHERE l.patient_id=? ORDER BY t.category, t.name");
    $st->execute([$pid]);
    ok(['patient_id' => $pid, 'tags' => $st->fetchAll()]);
}
case 'tag_of': {
    $pid = (int)($_GET['patient_id'] ?? 0);
    $st = $pdo->prepare("SELECT t.id, t.name, t.category, t.color, l.created_at FROM patient_tag_links l
        JOIN patient_tags t ON t.id=l.tag_id WHERE l.patient_id=? ORDER BY t.category, t.name");
    $st->execute([$pid]);
    ok(['patient_id' => $pid, 'tags' => $st->fetchAll()]);
}
/* 标签经营口径：每个标签下的人数、就诊次数、消费合计 */
case 'tag_stats': {
    $rows = $pdo->query("SELECT t.id, t.name, t.category, t.color,
        COUNT(DISTINCT l.patient_id) patient_cnt,
        COALESCE((SELECT COUNT(*) FROM visits v JOIN patient_tag_links l2 ON l2.patient_id=v.patient_id WHERE l2.tag_id=t.id),0) visit_cnt,
        COALESCE((SELECT SUM(v.total_fee) FROM visits v JOIN patient_tag_links l2 ON l2.patient_id=v.patient_id WHERE l2.tag_id=t.id),0) revenue
        FROM patient_tags t LEFT JOIN patient_tag_links l ON l.tag_id=t.id
        GROUP BY t.id ORDER BY patient_cnt DESC, revenue DESC")->fetchAll();
    foreach ($rows as &$r) { $r['revenue'] = round((float)$r['revenue'], 2); }
    ok(['rows' => $rows]);
}

/* 家庭成员：双向取关系并做反向映射，成员带标签与就诊/消费概况 */
case 'family_get': {
    $pid = (int)($_GET['patient_id'] ?? 0);
    $st = $pdo->prepare('SELECT id, name, gender, age, phone, tags, member_level, last_visit_at, allergy FROM patients WHERE id=?');
    $st->execute([$pid]);
    $self = $st->fetch();
    if (!$self) fail('患者不存在', 404);
    $st = $pdo->prepare("SELECT f.relation, f.is_primary, f.note, p.id, p.name, p.gender, p.age, p.phone, p.tags,
        p.last_visit_at, p.is_deleted,
        (SELECT COUNT(*) FROM visits v WHERE v.patient_id=p.id) visit_cnt,
        (SELECT COALESCE(SUM(v.total_fee),0) FROM visits v WHERE v.patient_id=p.id) total_fee
        FROM patient_family f JOIN patients p ON p.id = f.member_id
        WHERE f.patient_id=? AND p.is_deleted=0 ORDER BY f.is_primary DESC, f.relation, p.py_abbr, p.id");
    $st->execute([$pid]);
    $fwd = $st->fetchAll();
    $st = $pdo->prepare("SELECT f.relation, f.is_primary, f.note, p.id, p.name, p.gender, p.age, p.phone, p.tags,
        p.last_visit_at, p.is_deleted,
        (SELECT COUNT(*) FROM visits v WHERE v.patient_id=p.id) visit_cnt,
        (SELECT COALESCE(SUM(v.total_fee),0) FROM visits v WHERE v.patient_id=p.id) total_fee
        FROM patient_family f JOIN patients p ON p.id = f.patient_id
        WHERE f.member_id=? AND p.is_deleted=0 ORDER BY f.is_primary DESC, f.relation, p.py_abbr, p.id");
    $st->execute([$pid]);
    $rev = $st->fetchAll();
    $members = [];
    foreach ($fwd as $r) { $members[] = ['patient_id' => (int)$r['id'], 'name' => $r['name'], 'relation' => $r['relation'],
        'gender' => $r['gender'], 'age' => $r['age'], 'phone' => $r['phone'], 'tags' => $r['tags'],
        'last_visit_at' => $r['last_visit_at'], 'visit_cnt' => (int)$r['visit_cnt'],
        'total_fee' => round((float)$r['total_fee'], 2), 'is_primary' => (int)$r['is_primary'], 'note' => $r['note']]; }
    foreach ($rev as $r) {
        /* 反向关系：对方记录里我是「甲」，则对方是我的 family_inv(relation) */
        $seen = false;
        foreach ($members as $m) if ($m['patient_id'] === (int)$r['id']) { $seen = true; break; }
        if ($seen) continue;
        $members[] = ['patient_id' => (int)$r['id'], 'name' => $r['name'], 'relation' => family_inv((string)$r['relation']),
            'gender' => $r['gender'], 'age' => $r['age'], 'phone' => $r['phone'], 'tags' => $r['tags'],
            'last_visit_at' => $r['last_visit_at'], 'visit_cnt' => (int)$r['visit_cnt'],
            'total_fee' => round((float)$r['total_fee'], 2), 'is_primary' => (int)$r['is_primary'], 'note' => $r['note']];
    }
    /* 家庭合计：本人 + 成员（成员数已去重，同一人不会因双向关系被计两次） */
    $vst = $pdo->prepare('SELECT COUNT(*) c, COALESCE(SUM(total_fee),0) s FROM visits WHERE patient_id=?');
    $vst->execute([$pid]);
    $selfv = $vst->fetch() ?: ['c' => 0, 's' => 0];
    $sumVisit = (int)$selfv['c']; $sumFee = (float)$selfv['s'];
    foreach ($members as $m) { $sumVisit += (int)$m['visit_cnt']; $sumFee += (float)$m['total_fee']; }
    ok(['self' => ['patient_id' => (int)$self['id'], 'name' => $self['name'], 'gender' => $self['gender'],
        'age' => $self['age'], 'phone' => $self['phone'], 'tags' => $self['tags'],
        'visit_cnt' => (int)$selfv['c'], 'total_fee' => round((float)$selfv['s'], 2)],
        'members' => $members,
        'family_stats' => ['member_cnt' => count($members), 'visit_cnt' => $sumVisit, 'total_fee' => round($sumFee, 2)]]);
}
case 'family_link': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $mid = (int)($_POST['member_id'] ?? 0);
    $rel = trim((string)($_POST['relation'] ?? ''));
    $allow = ['配偶', '父', '母', '子', '女', '兄弟姐妹', '其他'];
    if (!in_array($rel, $allow, true)) fail('关系类型错误');
    if ($pid === $mid) fail('不能与自己建立家庭关系');
    $st = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE id IN (?,?) AND is_deleted=0');
    $st->execute([$pid, $mid]);
    if ((int)$st->fetchColumn() < 2) fail('患者不存在', 404);
    $pdo->prepare('INSERT INTO patient_family (patient_id, member_id, relation, is_primary, note, uid)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE relation=VALUES(relation), is_primary=VALUES(is_primary), note=VALUES(note)')
        ->execute([$pid, $mid, $rel, (int)($_POST['is_primary'] ?? 0), crypt_enc(mb_substr(trim((string)($_POST['note'] ?? '')), 0, 200)), (int)($_SESSION['uid'] ?? 1)]);
    audit_write('family_link', 'patient', (string)$pid, [
        'summary' => '建立家庭关系：' . $rel . ' → 患者 #' . $mid,
        'before' => null, 'after' => ['relation' => $rel, 'member_id' => $mid],
    ]);
    ok(['patient_id' => $pid, 'member_id' => $mid, 'relation' => $rel]);
}
case 'family_unlink': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $mid = (int)($_POST['member_id'] ?? 0);
    $st = $pdo->prepare('DELETE FROM patient_family WHERE (patient_id=? AND member_id=?) OR (patient_id=? AND member_id=?)');
    $st->execute([$pid, $mid, $mid, $pid]);
    audit_write('family_unlink', 'patient', (string)$pid, [
        'summary' => '解除家庭关系：患者 #' . $mid, 'before' => ['member_id' => $mid], 'after' => null,
    ]);
    ok(['patient_id' => $pid, 'member_id' => $mid, 'deleted' => $st->rowCount()]);
}

/* 保存结构化病历（opd_records + 可选处方批量保存） */
/* 处方审核预检（规则库）：只读，返回命中项供前端提示；保存时后端会再次硬校验 */
case 'rx_review': {
    $raw = (string)($_POST['items'] ?? $_GET['items'] ?? '');
    $items = json_decode($raw, true);
    if (!is_array($items)) fail('items 需为 JSON 数组');
    $age = (int)($_POST['age'] ?? $_GET['age'] ?? 0);
    $gender = (string)($_POST['gender'] ?? $_GET['gender'] ?? '');
    $dx = (string)($_POST['diagnosis'] ?? $_GET['diagnosis'] ?? '');
    /* 妊娠判定：显式 pregnant=1，或女性且诊断含孕产字样（避免额外改患者表结构） */
    $pregnant = !empty($_POST['pregnant']) || !empty($_GET['pregnant']);
    if (!$pregnant && $gender === '女' && preg_match('/孕|妊娠|怀|胎|产前|产后/u', $dx)) $pregnant = true;
    /* 过敏史由前端带上（预检时还没落库，只能靠页面传患者档案里的那一行） */
    $allergy = trim((string)($_POST['allergy'] ?? $_GET['allergy'] ?? ''));
    $hits = rx_rule_hits($items, ['age' => $age, 'gender' => $gender, 'pregnant' => $pregnant, 'allergy' => $allergy]);
    $block = array_values(array_filter($hits, fn($h) => $h['level'] === 'block'));
    $warn = array_values(array_filter($hits, fn($h) => $h['level'] !== 'block'));
    ok(['hits' => $hits, 'block_cnt' => count($block), 'warn_cnt' => count($warn), 'pregnant' => $pregnant]);
}

/* 审方台账：留痕查询与统计。权限跟审计页一致（audit_view），
 * 因为这是「谁在什么时候被提示过什么」的审计类数据，不是临床数据。 */
case 'rx_logs': {
    require_perm('audit_view');
    $from = trim((string)($_GET['from'] ?? date('Y-m-d', strtotime('-7 days'))));
    $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) fail('日期格式错误');
    ok(['from' => $from, 'to' => $to, 'rows' => rx_logs($pdo, $from, $to, (int)($_GET['limit'] ?? 200)),
        'stats' => rx_stats($pdo, $from, $to)]);
}
case 'rx_stats': {
    require_perm('audit_view');
    $from = trim((string)($_GET['from'] ?? date('Y-m-d', strtotime('-30 days'))));
    $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) fail('日期格式错误');
    ok(['from' => $from, 'to' => $to, 'stats' => rx_stats($pdo, $from, $to)]);
}

/* ============ 审计查询（阶段二第 5 项） ============ */
case 'perm_info': {
    $u = current_user();
    ok(['user' => $u, 'caps' => perm_matrix()[$u['role']] ?? [], 'labels' => perm_labels(), 'matrix' => perm_matrix()]);
}

case 'audit_list': {
    require_perm('audit_view');
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $action = trim((string)($_GET['action'] ?? ''));
    $ttype = trim((string)($_GET['target_type'] ?? ''));
    $uidF = (int)($_GET['uid'] ?? 0);
    $vidF = (int)($_GET['visit_id'] ?? 0);
    $pidF = (int)($_GET['patient_id'] ?? 0);
    $kw = trim((string)($_GET['kw'] ?? ''));
    $limit = min(500, max(1, (int)($_GET['limit'] ?? 100)));
    $w = '1=1';
    $args = [];
    foreach ([[$from, '>='], [$to, '<=']] as [$d, $op]) {
        if ($d === '') continue;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) fail('日期格式错误');
        $w .= " AND DATE(a.created_at) $op ?";
        $args[] = $d;
    }
    if ($action !== '') { $w .= ' AND a.action=?'; $args[] = $action; }
    if ($ttype !== '') { $w .= ' AND a.target_type=?'; $args[] = $ttype; }
    if ($uidF > 0) { $w .= ' AND a.uid=?'; $args[] = $uidF; }
    if ($vidF > 0) { $w .= ' AND a.visit_id=?'; $args[] = $vidF; }
    if ($pidF > 0) { $w .= ' AND a.patient_id=?'; $args[] = $pidF; }
    if ($kw !== '') {
        $w .= ' AND (a.summary LIKE ? OR a.username LIKE ? OR a.target_id LIKE ?)';
        $like = '%' . $kw . '%';
        array_push($args, $like, $like, $like);
    }
    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs a WHERE $w");
    $cntSt->execute($args);
    $sql = "SELECT a.id, a.created_at, a.uid, a.username, a.role, a.action, a.target_type, a.target_id, a.visit_id, a.patient_id,
                   a.summary, a.ip, p.name AS patient_name,
                   CASE WHEN a.diff_json IS NULL THEN 0 ELSE 1 END AS has_diff
            FROM audit_logs a LEFT JOIN patients p ON p.id = a.patient_id
            WHERE $w ORDER BY a.id DESC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    ok(['rows' => $st->fetchAll(), 'cnt' => (int)$cntSt->fetchColumn()]);
}

case 'audit_get': {
    require_perm('audit_view');
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT a.*, p.name AS patient_name, p.gender, p.age, v.registered_at
        FROM audit_logs a LEFT JOIN patients p ON p.id = a.patient_id LEFT JOIN visits v ON v.id = a.visit_id WHERE a.id=?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) fail('日志不存在', 404);
    foreach (['before_json', 'after_json', 'diff_json'] as $k) {
        $r[$k] = $r[$k] === null || $r[$k] === '' ? null : json_decode((string)$r[$k], true);
    }
    ok(['log' => $r]);
}

case 'audit_meta': {
    require_perm('audit_view');
    $acts = $pdo->query('SELECT action, COUNT(*) c FROM audit_logs GROUP BY action ORDER BY c DESC')->fetchAll();
    $users = $pdo->query('SELECT uid, username, role, COUNT(*) c FROM audit_logs GROUP BY uid, username, role ORDER BY c DESC')->fetchAll();
    $ttypes = $pdo->query('SELECT target_type, COUNT(*) c FROM audit_logs GROUP BY target_type ORDER BY c DESC')->fetchAll();
    ok(['actions' => $acts, 'users' => $users, 'target_types' => $ttypes]);
}

/* ==================== 账号管理（仅管理员）====================
 * 设计取舍：账号只停用不删除。audit_logs 记录的是 uid+username，删除账号会让历史
 * 审计失去可追溯对象；停用即可阻止登录，同时保留归属关系。
 * 两条防锁死：不能停用/降级自己；不能把最后一个启用中的管理员降级或停用。 */
case 'user_list': {
    require_perm('user_manage');
    $rows = $pdo->query('SELECT id, username, real_name, role, active, created_at, last_login_at FROM users ORDER BY id')->fetchAll();
    ok([
        'users' => $rows,
        'roles' => [
            ['k' => 'admin', 'n' => '管理员'], ['k' => 'doctor', 'n' => '医生'],
            ['k' => 'cashier', 'n' => '收费员'], ['k' => 'pharmacy', 'n' => '药房'],
            ['k' => 'assistant', 'n' => '前台'],
        ],
        'builtin_admin' => defined('ADMIN_USER') ? (string)ADMIN_USER : '',
        'me' => current_user(),
    ]);
}
case 'user_save': {
    require_perm('user_manage');
    $id = (int)($_POST['id'] ?? 0);
    $uname = trim((string)($_POST['username'] ?? ''));
    $real = trim((string)($_POST['real_name'] ?? ''));
    $role = trim((string)($_POST['role'] ?? ''));
    $active = ((int)($_POST['active'] ?? 1) === 1) ? 1 : 0;
    $pwd = (string)($_POST['password'] ?? '');
    $ROLES = ['admin', 'doctor', 'cashier', 'pharmacy', 'assistant'];
    if (!in_array($role, $ROLES, true)) fail('角色不合法');
    if ($uname === '') fail('账号不能为空');
    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $uname)) fail('账号需 3-50 位字母、数字或 _ . -');
    $st = $pdo->prepare('SELECT id FROM users WHERE username=?'); $st->execute([$uname]);
    $dup = (int)$st->fetchColumn();
    if ($dup && $dup !== $id) fail('账号「' . $uname . '」已存在');

    $me = current_user();
    if ($id > 0) {
        $st = $pdo->prepare('SELECT * FROM users WHERE id=?'); $st->execute([$id]);
        $old = $st->fetch(); if (!$old) fail('账号不存在', 404);
        if ($id === (int)$me['uid']) {
            if (!$active) fail('不能停用当前登录的账号');
            if ($role !== 'admin') fail('不能把当前登录的管理员降级为其他角色');
        }
        if ($old['role'] === 'admin' && ($role !== 'admin' || !$active)) {
            $n = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1")->fetchColumn();
            if ($n <= 1) fail('至少要保留一个启用中的管理员');
        }
        if ($pwd !== '') {
            $ck = sec_pw_check($pdo, $pwd, $uname, $id);
            if (!$ck['ok']) fail($ck['error']);
        }
        $pdo->prepare('UPDATE users SET username=?, real_name=?, role=?, active=? WHERE id=?')
            ->execute([$uname, $real, $role, $active, $id]);
        if ($pwd !== '') {
            $h = password_hash($pwd, PASSWORD_BCRYPT);
            $pdo->prepare('UPDATE users SET password=?, password_changed_at=NOW() WHERE id=?')->execute([$h, $id]);
            sec_pw_remember($pdo, $id, $h);
        }
        audit_write('user_update', 'user', (string)$id, [
            'summary' => '修改账号 ' . $uname . '（角色 ' . $old['role'] . '→' . $role . '，'
                . ($active ? '启用' : '停用') . ($pwd !== '' ? '，重置密码' : '') . '）',
            'before' => ['username' => $old['username'], 'role' => $old['role'], 'active' => (int)$old['active'], 'real_name' => $old['real_name']],
            'after' => ['username' => $uname, 'role' => $role, 'active' => $active, 'real_name' => $real],
        ]);
        ok(['id' => $id, 'created' => false]);
    }
    if ($pwd === '') fail('新建账号必须设置初始密码');
    $ck = sec_pw_check($pdo, $pwd, $uname, 0);
    if (!$ck['ok']) fail($ck['error']);
    $h0 = password_hash($pwd, PASSWORD_BCRYPT);
    $pdo->prepare('INSERT INTO users (username, password, password_changed_at, role, real_name, active, created_at) VALUES (?,?,NOW(),?,?,?,NOW())')
        ->execute([$uname, $h0, $role, $real, $active]);
    $nid = (int)$pdo->lastInsertId();
    sec_pw_remember($pdo, $nid, $h0);
    audit_write('user_create', 'user', (string)$nid, [
        'summary' => '新建账号 ' . $uname . '（角色 ' . $role . '）',
        'after' => ['username' => $uname, 'role' => $role, 'active' => $active, 'real_name' => $real],
    ]);
    ok(['id' => $nid, 'created' => true]);
}
case 'user_reset_pw': {
    require_perm('user_manage');
    $id = (int)($_POST['id'] ?? 0);
    $pwd = (string)($_POST['password'] ?? '');
    if ($id <= 0) fail('缺少账号 ID');
    $st = $pdo->prepare('SELECT username FROM users WHERE id=?'); $st->execute([$id]);
    $uname = (string)$st->fetchColumn();
    if ($uname === '') fail('账号不存在', 404);
    /* 管理员重置也走同一套口令策略（等保：口令复杂度对所有入口一致，不能只有自助改密管） */
    $ck = sec_pw_check($pdo, $pwd, $uname, $id);
    if (!$ck['ok']) fail($ck['error']);
    $h = password_hash($pwd, PASSWORD_BCRYPT);
    $pdo->prepare('UPDATE users SET password=?, password_changed_at=NOW(), session_ver=session_ver+1 WHERE id=?')
        ->execute([$h, $id]);
    sec_pw_remember($pdo, $id, $h);
    /* 重置到自己头上时别把自己也踢了：同步本会话的版本号 */
    if ($id === (int)current_user()['uid']) {
        $sv = $pdo->prepare('SELECT session_ver FROM users WHERE id=?');
        $sv->execute([$id]);
        $_SESSION['sver'] = (int)$sv->fetchColumn();
    }
    audit_write('user_reset_pw', 'user', (string)$id, ['summary' => '重置账号 ' . $uname . ' 的密码（既有会话已失效）']);
    ok(['id' => $id]);
}


case 'user_kick': {
    /* 强制下线：递增 session_ver 让该账号所有既有会话作废，不用改密码也能把人请出去。
     * 典型场景：员工离职当天收回权限、账号疑似在别处登录、密码没泄露但想清一遍登录态。 */
    require_perm('user_manage');
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) fail('缺少账号 ID');
    $st = $pdo->prepare('SELECT username FROM users WHERE id=?'); $st->execute([$id]);
    $uname = (string)$st->fetchColumn();
    if ($uname === '') fail('账号不存在', 404);
    $pdo->prepare('UPDATE users SET session_ver=session_ver+1 WHERE id=?')->execute([$id]);
    if ($id === (int)current_user()['uid']) {
        $sv = $pdo->prepare('SELECT session_ver FROM users WHERE id=?');
        $sv->execute([$id]);
        $_SESSION['sver'] = (int)$sv->fetchColumn();
    }
    audit_write('user_kick', 'user', (string)$id, ['summary' => '强制下线账号 ' . $uname]);
    ok(['id' => $id]);
}

case 'user_change_pw': {
    /* 自助改密：任何登录角色都能改自己的密码，必须验证当前密码（防止会话被劫持后
     * 直接换掉密码把原主挡在外面）。内置管理员不在 users 表，密码由 config.php 常量
     * 控制，此处拒绝并提示去改配置文件——否则改了库也无效，只会让人困惑。 */
    $me = current_user();
    if ($me['username'] !== '' && defined('ADMIN_USER') && $me['username'] === (string)ADMIN_USER)
        fail('内置管理员的密码由配置文件控制，请修改 config.php 的 ADMIN_PASS');
    $cur = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    if ($new === $cur) fail('新密码不能与当前密码相同');
    $ck = sec_pw_check($pdo, $new, (string)$me['username'], (int)$me['uid']);
    if (!$ck['ok']) fail($ck['error']);
    $st = $pdo->prepare('SELECT password FROM users WHERE id=?');
    $st->execute([(int)$me['uid']]);
    $hash = (string)$st->fetchColumn();
    if ($hash === '') fail('账号不存在', 404);
    if (!password_verify($cur, $hash) && $hash !== $cur) fail('当前密码不正确');
    /* 改密同时递增会话版本号：其他设备上的旧会话随即失效（否则旧 cookie 能一直用到
     * 自己过期，改密等于没改）。当前会话要保住，所以把新版本号写回自己的 session。 */
    $h = password_hash($new, PASSWORD_BCRYPT);
    $pdo->prepare('UPDATE users SET password=?, password_changed_at=NOW(), session_ver=session_ver+1 WHERE id=?')
        ->execute([$h, (int)$me['uid']]);
    sec_pw_remember($pdo, (int)$me['uid'], $h);
    unset($_SESSION['pw_expired_days']);
    $sv = $pdo->prepare('SELECT session_ver FROM users WHERE id=?');
    $sv->execute([(int)$me['uid']]);
    $_SESSION['sver'] = (int)$sv->fetchColumn();
    audit_write('user_chpwd', 'user', (string)$me['uid'], ['summary' => '账号 ' . $me['username'] . ' 自助修改密码（其他设备会话已失效）']);
    ok(['username' => $me['username'], 'other_sessions_killed' => true]);
}

/* ===== 等保（安全中心）：登录审计 / 安全基线 / 自评清单 =====
 * 定位：业务审计（audit_logs）管"谁改了什么"，这里管"谁进来了、谁没进来、口令还合规吗"。
 * 自评清单按等保 2.0 二级技术要求逐项给结论与证据，不把"部分满足"写成"满足"。 */
case 'sec_stats': {
    require_perm('sec_view');
    $s = sec_stats($pdo);
    $s['selfcheck'] = sec_check_summary(sec_selfcheck());
    /* 证据与实况一致性：加密覆盖面推进了、自评文案没跟上，就在这里报缺项 */
    $s['evidence'] = sec_evidence_check();
    $s['backup'] = sec_backup_status();
    $s['offsite'] = sec_offsite_status($pdo);
    $s['exposure'] = sec_exposure();
    $s['patch'] = sec_patch_status();
    $s['me_expired'] = sec_pw_expired($pdo, (int)current_user()['uid']);
    $s['me'] = current_user();
    ok($s);
}
case 'sec_evidence_check': {
    require_perm('sec_view');
    ok(sec_evidence_check());
}
case 'sec_exposure': {
    /* 单独入口：盘点监听面与补丁状态（不掺在 sec_stats 的大对象里，便于直接核对） */
    require_perm('sec_view');
    ok(['exposure' => sec_exposure(), 'patch' => sec_patch_status()]);
}
case 'sec_selfcheck': {
    require_perm('sec_view');
    $items = sec_selfcheck();
    ok(['items' => $items, 'summary' => sec_check_summary($items)]);
}
case 'sec_policy': {
    require_perm('sec_view');
    ok(['cfg' => sec_cfg($pdo)]);
}
case 'sec_policy_save': {
    require_perm('sec_edit');
    $r = sec_cfg_save($pdo, $_POST);
    if (!$r['ok']) fail($r['error']);
    audit_write('sec_policy', 'sec', 'cfg', ['summary' => '调整安全基线（' . count($r['saved']) . ' 项）', 'after' => $r['saved']]);
    ok(['cfg' => sec_cfg($pdo)]);
}
case 'sec_login_list': {
    require_perm('sec_view');
    $r = sec_login_list($pdo, $_GET);
    ok($r);
}
case 'sec_login_export': {
    require_perm('sec_view');
    /* 流式导出（与其它导出同一份转义实现，原先这里用 fputcsv 字节口径不同） */
    csv_stream_start('login_logs_' . date('Ymd_His') . '.csv');
    csv_stream_row(['时间', '账号', '角色', '结果', '原因', '来源IP', '浏览器']);
    $w = []; $a = [];
    if (($_GET['username'] ?? '') !== '') { $w[] = 'username LIKE ?'; $a[] = '%' . $_GET['username'] . '%'; }
    if (($_GET['ok'] ?? '') !== '') { $w[] = 'ok=?'; $a[] = (int)$_GET['ok']; }
    if (($_GET['from'] ?? '') !== '') { $w[] = 'created_at >= ?'; $a[] = $_GET['from'] . ' 00:00:00'; }
    if (($_GET['to'] ?? '') !== '') { $w[] = 'created_at <= ?'; $a[] = $_GET['to'] . ' 23:59:59'; }
    $sql = 'SELECT * FROM login_logs' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($a);
    $roleCn = labels_role_map(); /* 角色文案单点，不再在导出里再写一份 */
    while ($r = $st->fetch()) {
        csv_stream_row([$r['created_at'], $r['username'], $roleCn[$r['role']] ?? $r['role'],
            $r['ok'] ? '成功' : '失败', $r['reason'], $r['ip'], $r['ua']]);
    }
    csv_stream_end();
}
/* 金额一致性自检：报表按 total_fee 求和、提成按费用构成求和，两条口径必须能对上。
 * 公式已抽到 lib/fee.php，但历史/半路失败的写入仍可能留不一致行，这里直接暴露出来。 */
case 'fee_selfcheck': {
    require_perm('report_view');
    $r = fee_selfcheck($pdo, 20);
    ok($r);
}
/* 费用合计修复：把「合计小于构成和」的就诊按构成重算（只补不削）。
 * 只补不削的理由：合计大于构成和多半是构成列被后续动作清空了，削合计等于把已收款改小。
 * dry 默认 1（只看不写），改完写一条汇总审计。 */
case 'fee_total_fix': {
    require_perm('report_view');
    $dry = (string)($_POST['dry'] ?? $_GET['dry'] ?? '1') !== '0';
    $r = fee_total_fix($pdo, $dry);
    if (!$dry && $r['cnt'] > 0) audit_write('fee_total_fix', 'visit', '0', ['summary' => '按构成重算合计 ' . $r['cnt'] . ' 条，增加 ' . $r['delta'] . ' 元']);
    ok($r);
}
/* 建档号自检：空号/重号/与规则不符（说明有人绕过 archive_assign 手写过编号） */
case 'archive_check': {
    require_perm('patient_view');
    ok(archive_check($pdo, 20));
}
/* 时钟源自检：PHP 与 SQL 的当前时间差必须为 0（连接已钉会话时区）。
 * 非 0 说明服务器 OS 时区与 PHP 不同源，跨天取数/日结/超时判断会按错的那一半算。 */
case 'clock_check': {
    require_perm('sec_view');
    ok(clock_check($pdo));
}
/* 收费单快照自检：收款侧应收/明细/实收三者必须自洽（业务侧金额另由 fee_selfcheck 查）。
 * 收费单是收了多少的唯一凭据，这里对不上就意味着打印件与明细各说一套。
 * 五类：应收≠明细、明细金额≠单价×数量、已收单实收−找零≠应收、缺收款时间、缺退费时间。 */
case 'charge_check': {
    require_perm('report_view');
    ok(charge_check($pdo, 20));
}
/* 收费单修复：只动未收款单的应收（报价可以按明细重算）；已收款/已退费的应收是收款凭据，
 * 明细金额是凭据，缺时间戳的不能猜——三类一律只报不动。 */
case 'charge_recon_fix': {
    require_perm('charge_void');
    $dry = (string)($_POST['dry'] ?? $_GET['dry'] ?? '1') !== '0';
    $u = current_user();
    $r = charge_recon_fix($pdo, $dry, (int)$u['uid'], (string)$u['username']);
    if (!$dry && $r['fixed'] > 0) {
        audit_write('charge_recon_fix', 'charge_order', '0', ['summary' => '收费单应收按明细重算 ' . $r['fixed']
            . ' 张（合计差额 ' . $r['delta'] . ' 元；已收款/已退费、明细金额错、缺时间戳 ' . $r['skipped'] . ' 项只报不动）']);
    }
    ok($r);
}
/* 预约联动自检：预约是"接诊→完成"这条链的收尾，漏一步预约就永远悬着——横幅一直显示有人正在
 * 就诊、预约完成率算错、队列板上永远占一个位。四类分开报（就诊已完成但预约未完成 / 日期已过
 * 仍挂就诊中 / 状态已变但没有 visit_id 的旧数据 / 挂号日期已过就诊仍未完成）。fix=1 只修
 * "能证明"的那批（关联就诊确实已完成），其余照报——把没点完成的强行标完成会让完成率虚高。 */
case 'appt_check': {
    require_perm('report_view');
    $fix = (string)($_GET['fix'] ?? $_POST['fix'] ?? '') === '1';
    $fixed = $fix ? appt_fix($pdo) : 0;
    $r = appt_check($pdo, 20);
    /* 第 ④ 类不再只给一个数字：按判据分档（有病历/处方=能证明看过、三样全空=能证明没看、
     * 收了钱没写病历=判不了），带未结算挂号费合计。处置走下面两条通道，不是"得人看"三个字
     * 打发掉——22 条挂起就诊推给人，等于没人看。 */
    $r['stale'] = visit_stale_report($pdo, 30);
    if ($fix) {
        $r['fixed'] = $fixed;
        /* 修复改了业务数据就必须留痕：谁在什么时候把哪几条预约标成完成，事后要能查 */
        if ($fixed > 0) audit_write('appt_fix', 'appointment', 'batch', ['summary' => "修复 $fixed 条悬空预约（关联就诊已完成）"]);
    }
    ok($r);
}
/* 挂起就诊补完成：只收「有诊疗事实」的那批（病历或处方存在＝医生确实看过，缺的只是那一下点击）。
 * 与人工点完成走同一条联动（visit_done_sync_appts），不会留下「就诊已诊、预约还挂在就诊中」。
 * 不收的那批在 skipped 里逐条给理由——补完还得知道为什么没补。 */
case 'visit_close_stale': {
    require_perm('opd_edit');
    $raw = (string)($_POST['ids'] ?? '');
    $ids = [];
    foreach (preg_split('/[,\s]+/', $raw) as $x) { $x = (int)$x; if ($x > 0) $ids[] = $x; }
    if (!$ids) fail('没有指定要补完成就诊');
    $r = visit_close_stale($pdo, $ids);
    if ($r['closed'] > 0) {
        audit_write('visit_close', 'visit', implode(',', $ids), [
            'summary' => '补完成 ' . $r['closed'] . ' 条挂起就诊（有病历/处方为凭，跳过 ' . count($r['skipped']) . ' 条）',
            'after' => ['closed' => $r['closed'], 'skipped' => $r['skipped']],
        ]);
    }
    ok($r);
}
/* 作废挂起就诊：挂号了没看的那批。作废表示这次挂号没有形成就诊事实——既不算完成也不算
 * 未完成，挂号费从账上抹掉，所以理由必填、必须留痕。有诊疗事实或已结算收费单的拒绝作废。 */
case 'visit_void': {
    require_perm('opd_edit');
    $vid = (int)($_POST['visit_id'] ?? 0);
    $reason = (string)($_POST['reason'] ?? '');
    if ($vid <= 0) fail('缺少 visit_id');
    try { $r = visit_void($pdo, $vid, $reason); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('visit_void', 'visit', (string)$vid, [
        'visit_id' => $vid,
        'summary' => '作废挂起就诊（放弃挂号费 ¥' . number_format($r['reg_fee'], 2, '.', '') . '）：' . $r['reason'],
    ]);
    ok($r);
}
/* 审计链自检：审计表是"谁在什么时候改了什么"的唯一凭据。此前它是普通表——直接 UPDATE 一行改掉摘要、
 * 或删掉中间一行，谁也看不出来。加链后三类篡改分别报：改内容=篡改(tampered)、删中间行=断链(broken)、
 * 改链接=断链。链头被 sec_purge 按留存期清理属于合法操作，报 head_trimmed 但不算错。 */
case 'audit_chain_check': {
    require_perm('sec_view');
    ok(audit_chain_check($pdo, 20));
}
/* 安全响应头自检：读本次响应真正发出的头（headers_list），逐条比对期望口径。
 * 头被删、CSP 被放宽成 *、XFO 被改成 ALLOWALL，都会让 ok 变 false。 */
case 'sec_headers_check': {
    require_perm('sec_view');
    $have = [];
    foreach (headers_list() as $h) {
        $p = strpos($h, ':');
        if ($p !== false) $have[strtolower(substr($h, 0, $p))] = trim(substr($h, $p + 1));
    }
    $rows = []; $allOk = true;
    foreach (sec_headers_expect() as $k => $needle) {
        $got = (string)($have[$k] ?? '');
        $hit = $got !== '' && stripos($got, $needle) !== false;
        if (!$hit) $allOk = false;
        $rows[] = ['头' => $k, '期望含' => $needle, '实际' => $got, '通过' => $hit];
    }
    ok(['headers' => $rows, 'sent_count' => count($have), 'ok' => $allOk]);
}
/* CSV 防护自检：把「哪些首字符该加前缀、哪些必须原样保留」变成可复核的固定样本，
 * 同时扫一遍库里真实存在的危险开头值（说明暴露面到底有多大）。
 * 判定标准是策略本身——前缀规则被改动、或把数字误判成文本，都会让 ok 变 false。 */
case 'csv_guard_check': {
    require_perm('sec_view');
    /* 样本分两组：must=必须加前缀，keep=必须原样（数字不能被前缀，否则金额变文本） */
    $must = ['=1+1', '+86 138', '-青霉素', '@朝阳区', "\t制表符开头", "\r回车开头", '=', '-'];
    $keep = ['-12.50', '0.00', '35', '张三', '', '"引号"', ' 55 '];
    $rows = [];
    $okPolicy = true;
    foreach ($must as $v) {
        $out = csv_cell_guard($v);
        $hit = strncmp($out, "'", 1) === 0;
        if (!$hit) $okPolicy = false;
        $rows[] = ['样本' => $v, '期望' => '加前缀', '实际' => $out, '通过' => $hit];
    }
    foreach ($keep as $v) {
        $out = csv_cell_guard($v);
        $hit = $out === $v;
        if (!$hit) $okPolicy = false;
        $rows[] = ['样本' => $v, '期望' => '原样', '实际' => $out, '通过' => $hit];
    }
    /* 真实暴露面：库里已有多少自由文本以危险字符开头（这些行导出后本来会被 Excel 吃掉）。
     * 判据必须在 PHP 侧按**解密后**的值算，不能写成 SQL LIKE：name/address/allergy 三列
     * 现在都是密文，密文以 enc:v1: 开头，SQL 里 LIKE '=%' 永远不命中——这个计数会静默归零，
     * 看上去"没有风险"，实际只是"看不见"。同理，判据用的是导出时真正会执行的那份规则
     * （csv_cell_guard），不是另写一套近似规则，否则"检查通过"与"导出加前缀"会各说各话。 */
    $risk = 0;
    $st = $pdo->query('SELECT id, name, address, allergy FROM patients WHERE is_deleted = 0');
    foreach ($st->fetchAll() as $r) {
        foreach (['name', 'address', 'allergy'] as $c) {
            $v = (string)($r[$c] ?? '');
            if ($v === '') continue;
            if (strncmp(csv_cell_guard($v), "'", 1) === 0) $risk++;
        }
    }
    /* 纯数字开头（如「-12.50」这种摘要）本就不加前缀，不算暴露，这里排除掉以免虚报 */
    $sa = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE (summary LIKE '=%' OR summary LIKE '+%' OR summary LIKE '-%' OR summary LIKE '@%')
        AND summary NOT REGEXP '^-?[0-9.]+$'");
    $riskAudit = $sa ? (int)$sa->fetchColumn() : 0;
    ok([
        'policy_ok'  => $okPolicy,
        'cases'      => $rows,
        'risky_patients_cols' => $risk,
        'risky_audit_rows'    => $riskAudit,
        'ok'         => $okPolicy,
    ]);
}
/* ---------- 安全巡检台账（制度 4.1「巡检记录留存」） ---------- */
case 'sec_patrol_list': {
    require_perm('sec_view');
    ok(['rows' => patrol_list($pdo), 'gaps' => patrol_gaps($pdo, 7)]);
}
case 'sec_patrol_run': {
    require_perm('sec_edit');
    $kind = ($_POST['kind'] ?? 'daily') === 'weekly' ? 'weekly' : 'daily';
    $p = patrol_items($pdo, $kind);
    $r = patrol_save($pdo, $kind, $p, true, 0, 'cli');
    ok($r + ['patrol' => $p]);
}
case 'sec_patrol_sign': {
    require_perm('sec_edit');
    $u = current_user();
    $id = (int)($_POST['id'] ?? 0);
    $c = (string)($_POST['conclusion'] ?? '');
    try { $r = patrol_sign($pdo, $id, $c, (int)$u['uid'], (string)$u['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r);
}
case 'sec_purge': {
    require_perm('sec_edit');
    $n = sec_purge($pdo);
    audit_write('sec_purge', 'sec', 'login_logs', ['summary' => "按留存期清理登录日志 {$n} 条"]);
    ok(['deleted' => $n]);
}
case 'sec_backup_now': {
    require_perm('sec_edit');
    $r = sec_backup_now();
    if (!$r['ok']) fail($r['error'] ?: '备份失败');
    audit_write('sec_backup', 'sec', 'backup', ['summary' => '手动触发数据库备份', 'after' => ['file' => $r['latest']['name'] ?? '']]);
    ok($r);
}

case 'sec_restore_drill': {
    require_perm('sec_edit');
    $r = sec_restore_drill();
    audit_write('sec_restore_drill', 'sec', 'backup', ['summary' => $r['ok'] ? '恢复演练通过' : '恢复演练未通过']);
    if (!$r['ok']) { echo json_encode(['error' => $r['error'], 'lines' => $r['lines']] + ['ok' => false], JSON_UNESCAPED_UNICODE); exit; }
    ok(['lines' => $r['lines']]);
}

case 'save_opd': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    require_perm('opd_edit');
    /* 留痕前置：改动前快照（含病历字段与逐味处方），保存后比对差异 */
    $beforeSnap = opd_snapshot($vid);
    $stPid = $pdo->prepare('SELECT patient_id FROM visits WHERE id=?');
    $stPid->execute([$vid]);
    $auditPid = (int)($stPid->fetchColumn() ?: 0);
    $aux = $_POST['auxiliary_exam'] ?? '[]';
    $trt = $_POST['treatments'] ?? '[]';
    foreach ([$aux, $trt] as $raw) { json_decode($raw); if (json_last_error() !== JSON_ERROR_NONE) fail('JSON 格式错误'); }
    /* 规则库硬校验：配伍禁忌/用量上限命中即拒绝保存（规则优先于 AI 审方） */
    if (!empty($_POST['rx_items'])) {
        $rxChk = json_decode($_POST['rx_items'], true);
        if (is_array($rxChk)) {
            /* 过敏史一并取出：patients.allergy 原先只在患者页展示，开方时不参与判定 */
            $st = $pdo->prepare('SELECT p.id AS pid, p.gender, p.age, p.allergy FROM visits v JOIN patients p ON p.id=v.patient_id WHERE v.id=?');
            $st->execute([$vid]);
            $pt = $st->fetch() ?: [];
            $ageC = (int)preg_replace('/\D/', '', (string)($pt['age'] ?? ''));
            $genderC = (string)($pt['gender'] ?? '');
            $dxC = (string)($_POST['diagnosis'] ?? '');
            $pregC = ($genderC === '女' && preg_match('/孕|妊娠|怀|胎|产前|产后/u', $dxC)) || !empty($_POST['pregnant']);
            $hitsC = rx_rule_hits($rxChk, ['age' => $ageC, 'gender' => $genderC, 'pregnant' => $pregC,
                'allergy' => (string)($pt['allergy'] ?? '')]);
            $blockC = array_values(array_filter($hitsC, fn($h) => $h['level'] === 'block'));
            /* 先留痕再判：被拒的那次也要留痕，否则事后只看到「保存失败」，看不到被哪条规则挡了 */
            $uC = current_user();
            rx_log_write($pdo, $vid, (int)($pt['pid'] ?? 0), count($rxChk), $hitsC, (int)$uC['uid'], (string)$uC['username']);
            if ($blockC) {
                fail('处方审核未通过：' . implode('；', array_map(fn($h) => $h['title'] . '（' . $h['detail'] . '）', $blockC)));
            }
        }
    }
    /* 费用构成：分类累计与合计一律走 lib/fee.php（单一实现），此处只做入参校验。
       中药按「每克价×克数×剂数」、西药/输液按「单价×数量」、外治与检查治疗按「单价×次数」，
       分类写回 visits.herb_fee/drug_fee/treat_fee，使收费明细与库内口径一致。
       原先这里自己算一遍、处方落库再算一遍、收费单构造又算一遍，三份式子漏一处就会对不上账。 */
    $rx = [];
    if (!empty($_POST['rx_items'])) {
        $rx = json_decode($_POST['rx_items'], true);
        if (!is_array($rx)) fail('处方 JSON 格式错误');
        foreach ($rx as $it) { if (!isset($it['name'])) fail('处方条目缺药名'); }
    }
    /* 中药条目统一取价与建档（口径见 lib/herb.php）：饮片售价按供应商报价取，取不到就标 none，
     * 0 元条目在响应里点名。原先条目价由前端带着走，前端没选价格源时一律归零——保存成功、
     * 计价失败，91 条里 79 条 0 元、9/10 张处方中药费为 0，没有任何地方报错。
     * 已带价（price>0）的条目原样保留：手工改过的价不能被批量取价冲掉。 */
    $herbWarn = null;
    if ($rx) {
        $hn = herb_rx_normalize($pdo, $rx, trim((string)($_POST['herb_src'] ?? '')));
        $rx = $hn['items'];
        $herbWarn = ['filled' => $hn['filled'], 'kept' => $hn['kept'], 'blank' => $hn['blank'],
                     'zero' => $hn['zero'], 'no_archive' => $hn['no_archive'],
                     'norm' => $hn['norm'], 'src' => $hn['src']];
    }
    $auxArr = json_decode($aux, true);
    $trtArr = json_decode($trt, true);
    /* 费用构成该不该改，由 lib/fee.php 的 fee_opd_parts() 判（单一实现）：没有明细可依据时保留原值。
       原先这里无条件用提交值重算并写回，于是「保存病历」把历史导入的费用清零（线上 2680 条
       有构成但没有处方行的就诊，点一次保存中药费就归 0，且没有处方行可以重算回来）。 */
    $fp = fee_opd_parts($pdo, $vid, [
        'rx_posted' => isset($_POST['rx_items']),
        'rx_items' => $rx,
        'aux_posted' => isset($_POST['auxiliary_exam']),
        'aux_items' => is_array($auxArr) ? $auxArr : [],
        'trt_posted' => isset($_POST['treatments']),
        'trt_items' => is_array($trtArr) ? $trtArr : [],
        'pre' => ['had_rx' => $preRx, 'aux' => $preAux, 'trt' => $preTrt],
    ]);
    $fee = ['herb' => $fp['parts']['herb'], 'drug' => $fp['parts']['drug'], 'treat' => $fp['parts']['treat']];
    /* 中医四诊勾选（JSON，可选；非法 JSON 存 NULL 不阻断保存） */
    $tcmRaw = trim($_POST['tcm_checklist'] ?? '');
    $tcm = null;
    if ($tcmRaw !== '') { $tcmDec = json_decode($tcmRaw, true); if (is_array($tcmDec)) $tcm = json_encode($tcmDec, JSON_UNESCAPED_UNICODE); }
    /* 牙科牙位图（JSON，可选；只接受 FDI 编号键与已知状态值，脏数据整条丢弃而非写坏） */
    $dentalRaw = trim($_POST['dental_chart'] ?? '');
    $dental = null;
    if ($dentalRaw !== '') {
        $denDec = json_decode($dentalRaw, true);
        if (is_array($denDec)) {
            $VALID_DENTAL = ['caries', 'missing', 'filled', 'crown', 'rct', 'extracted', 'mobile', 'impacted'];
            $clean = [];
            foreach ((array)($denDec['teeth'] ?? []) as $pos => $st) {
                $pos = (string)$pos;
                if (preg_match('/^([1-4][1-8]|[5-8][1-5])$/', $pos) && in_array((string)$st, $VALID_DENTAL, true)) $clean[$pos] = (string)$st;
            }
            $dental = $clean ? json_encode(['teeth' => $clean], JSON_UNESCAPED_UNICODE) : null;
        }
    }
    /* 望诊（脸色/舌质/舌苔） */
    $insDec = json_decode($_POST['inspection'] ?? '', true);
    $ins = is_array($insDec) ? json_encode($insDec, JSON_UNESCAPED_UNICODE) : null;
    /* 写入段包事务：病历 + 处方（先 DELETE 后逐条 INSERT）+ 费用回写是四张表的连续动作，
       原先无事务，中途任何一条失败都会留下「处方删了一半」或「病历存了费用没回写」的半成品。
       校验与计算都在事务外完成，事务内只有写入，避免长事务。 */
    $pdo->beginTransaction();
    try {
    /* 写之前的费用明细状态：处方行数、检查项、治疗项。
       判据必须看写之前——处方行先被删掉再算，就永远判不出「本来有处方、这次清空」，
       于是把「清空」误判成「本来就没有」，费用该归零的留着（或反之）。 */
    $preRx = (int)$pdo->query('SELECT COUNT(*) FROM prescriptions WHERE visit_id=' . $vid)->fetchColumn();
    $stPre = $pdo->prepare('SELECT auxiliary_exam, treatments FROM opd_records WHERE visit_id=?');
    $stPre->execute([$vid]);
    $preRec = $stPre->fetch() ?: [];
    $preAux = json_decode((string)($preRec['auxiliary_exam'] ?? ''), true) ?: [];
    $preTrt = json_decode((string)($preRec['treatments'] ?? ''), true) ?: [];
    /* 自由文本临床字段密文入库：口径见 lib/clinical.php。dx_chronic 是派生列，必须与诊断
       同一次写入——改诊断而派生列不跟，lib/followup.php 的慢病失访人群会悄悄筛错人。
       结构化列（望诊/检查/治疗/四诊勾选/牙位图）同一趟过加密：这五列是"望诊结果、做了什么检查、
       扎了哪些牙"，同样是病情本身，只锁正文不锁它们等于把诊断贴了一半在门上。 */
    $cl = clinical_enc_fields([
        'chief_complaint' => trim($_POST['chief_complaint'] ?? ''),
        'present_illness' => trim($_POST['present_illness'] ?? ''),
        'allergy_history' => trim($_POST['allergy_history'] ?? ''),
        'physical_exam' => trim($_POST['physical_exam'] ?? ''),
        'diagnosis' => trim($_POST['diagnosis'] ?? ''),
        'notes' => trim($_POST['notes'] ?? ''),
        'inspection' => $ins,
        'auxiliary_exam' => $aux,
        'treatments' => $trt,
        'tcm_checklist' => $tcm,
        'dental_chart' => $dental,
    ]);
    $pdo->prepare('INSERT INTO opd_records (visit_id, chief_complaint, present_illness, allergy_history, physical_exam, diagnosis, auxiliary_exam, treatments, notes, tcm_checklist, inspection, dental_chart, dx_chronic)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE chief_complaint=VALUES(chief_complaint), present_illness=VALUES(present_illness),
        allergy_history=VALUES(allergy_history), physical_exam=VALUES(physical_exam), diagnosis=VALUES(diagnosis),
        auxiliary_exam=VALUES(auxiliary_exam), treatments=VALUES(treatments), notes=VALUES(notes), tcm_checklist=VALUES(tcm_checklist), inspection=VALUES(inspection), dental_chart=VALUES(dental_chart), dx_chronic=VALUES(dx_chronic)')
        ->execute([$vid, $cl['chief_complaint'], $cl['present_illness'],
                   $cl['allergy_history'], $cl['physical_exam'],
                   $cl['diagnosis'], $cl['auxiliary_exam'], $cl['treatments'], $cl['notes'],
                   $cl['tcm_checklist'], $cl['inspection'], $cl['dental_chart'], $cl['dx_chronic']]);
    if (!empty($_POST['rx_items'])) {
        $pdo->prepare('DELETE FROM prescriptions WHERE visit_id=?')->execute([$vid]);
        foreach (['western', 'chinese', 'infusion', 'external'] as $i => $t) {
            $items = array_values(array_filter($rx, fn($x) => ($x['type'] ?? 'western') === $t));
            if (!$items) continue;
            $doses = null;
            if ($t === 'chinese') {
                /* 中药剂数为整方属性：取首味携带的 doses，并从逐味 items 中剔除。
                 * 剂数缺失原先静默按 1 剂计（线上 5 张中药方就是这样），收费少算几倍也不报错，
                 * 现在把缺剂数的处方记进响应，让人在页面上看得见。 */
                $doses = isset($items[0]['doses']) ? max(1, (int)$items[0]['doses']) : null;
                if ($doses === null && $herbWarn !== null) $herbWarn['no_doses'][] = $t;
                foreach ($items as &$it) unset($it['doses']);
                unset($it);
            }
            $t_total = fee_rx_total($items, $t, (int)($doses ?: 1)); /* 与接诊合计同一式子 */
            /* 处方明细密文入库（第四十八章）：items 是 json 列，密文写不进去，列类型已换成 text；
               取数层会顺手解密，所以这里必须显式加密——把明文写回去库里就留一条明文。 */
            $pdo->prepare('INSERT INTO prescriptions (visit_id, type, items, doses, total) VALUES (?,?,?,?,?)')
                ->execute([$vid, $t, rx_items_enc(json_encode($items, JSON_UNESCAPED_UNICODE)), $doses, $t_total]);
        }
    }
    /* 费用合计写回就诊记录：走统一入口 fee_visit_apply（合计由构成算出，挂号费一并计入）。
       原先这里自己拼一条 UPDATE 写四列——那是第七条写路径：口径一旦在 fee_visit_apply 里改，
       这里不改就漂移（两处各算一次合计，谁也不报错，只是数字对不上）。 */
    $resFee = fee_visit_apply($pdo, (int)$vid, null, $fee);
    $total = (float)$resFee['total_fee'];
    $pdo->prepare("UPDATE visits SET status = IF(status='waiting','in_visit',status) WHERE id=?")->execute([$vid]);
    $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fail('保存失败：' . $e->getMessage(), 500);
    }
    /* 留痕：记录改动前后的差异（谁、何时、改了哪几个字段、前后值） */
    $afterSnap = opd_snapshot($vid);
    $diffCnt = count(audit_diff($beforeSnap, $afterSnap));
    audit_write('opd_save', 'visit', (string)$vid, [
        'visit_id' => $vid, 'patient_id' => $auditPid,
        'summary' => $diffCnt ? ('保存病历与处方，' . $diffCnt . ' 处字段变更') : '保存病历与处方（无字段变化）',
        'before' => $beforeSnap, 'after' => $afterSnap,
    ]);
    ok(['visit_id' => $vid, 'total' => round($total, 2), 'fee' => ['herb' => round($fee['herb'], 2), 'drug' => round($fee['drug'], 2), 'treat' => round($fee['treat'], 2)],
        /* 哪几列是「保留原值」、哪一列是「明确清空」要回报：保存成功不等于费用被重算过，
           页面上不写清楚，柜台会以为这次保存把费用按新处方重算了一遍。 */
        'fee_src' => $fp['src'], 'fee_kept' => $fp['kept'], 'rx_cleared' => $fp['rx_cleared'],
        'diff_cnt' => $diffCnt, 'herb' => $herbWarn]);
}

/* 读取接诊数据：患者 + 病历 + 处方 + 历史就诊 */
case 'get_opd': {
    $vid = (int)($_GET['visit_id'] ?? 0);
    check_visit($vid);
    $st = $pdo->prepare('SELECT p.*, v.status, v.reg_fee, v.registered_at, v.case_id, v.doctor_id
        FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id = ?');
    $st->execute([$vid]);
    $patient = $st->fetch();
    if (!$patient) fail('就诊不存在', 404);
    $st = $pdo->prepare('SELECT * FROM opd_records WHERE visit_id=?'); $st->execute([$vid]);
    $rec = $st->fetch() ?: null;
    if ($rec) $rec = clinical_dec_row($rec); /* 六列密文入库，读出来先解密 */
    $st = $pdo->prepare('SELECT id, type, items, total FROM prescriptions WHERE visit_id=? ORDER BY id'); $st->execute([$vid]);
    $rx = [];
    foreach ($st->fetchAll() as $r) { $r['items'] = json_decode($r['items'], true); $rx[$r['type']] = $r; }
    ok(['patient' => $patient, 'record' => $rec, 'prescriptions' => $rx,
        'history' => patient_history((int)$patient['id'], $vid)]);
}

/* 药品模糊搜索（名称 LIKE，支持拼音简拼可选） */
case 'search_drug': {
    $kw = trim($_GET['kw'] ?? '');
    if ($kw === '') ok(['drugs' => []]);
    /* 带上库存与预警：开方时就能看到缺货/低库存/近效期，避免开出无库存的药 */
    $st = $pdo->prepare("SELECT d.id, d.name, d.spec, d.manufacturer, d.type, d.unit, d.default_usage, d.default_freq, d.price,
        d.stock, d.min_stock,
        (SELECT MIN(b.expire_date) FROM stock_batches b WHERE b.drug_id=d.id AND b.remain>0) near_expire
        FROM drug_dict d WHERE d.name LIKE ? OR d.spec LIKE ? ORDER BY d.name LIMIT 15");
    $st->execute(["%$kw%", "%$kw%"]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['stock'] = round((float)$r['stock'], 2);
        $r['min_stock'] = round((float)$r['min_stock'], 2);
        $r['alerts'] = stock_alert_of($r);
    }
    unset($r);
    ok(['drugs' => $rows]);
}

/* 处方库存预检：按提交的药品与数量核对当前库存（只读，不落库）。
 * 中药按剂数展开（与收费/发药口径一致），用于接诊页开方即时告警。 */
case 'rx_stock_check': {
    $raw = (string)($_POST['items'] ?? $_GET['items'] ?? '');
    $items = json_decode($raw, true);
    if (!is_array($items)) fail('items 需为 JSON 数组');
    $out = [];
    foreach (array_slice($items, 0, 100) as $it) {
        $did = (int)($it['drug_id'] ?? 0);
        $nm = trim((string)($it['name'] ?? ''));
        /* 历史处方/模板可能只存药名没存 drug_id，按名称精确回查，避免漏检 */
        if ($did <= 0 && $nm !== '') {
            $st = $pdo->prepare('SELECT id FROM drug_dict WHERE name=? LIMIT 1');
            $st->execute([$nm]);
            $did = (int)($st->fetchColumn() ?: 0);
        }
        $qty = round((float)($it['qty'] ?? 0), 2);
        if ($did <= 0) {
            if ($nm !== '') $out[] = ['drug_id' => 0, 'name' => $nm, 'found' => false, 'enough' => false, 'alerts' => ['未建档']];
            continue;
        }
        $isTcm = ($it['type'] ?? '') === 'chinese';
        $need = $isTcm ? round($qty * max(1, (int)($it['doses'] ?? 1)), 2) : $qty;
        $st = $pdo->prepare("SELECT d.id, d.name, d.unit, d.stock, d.min_stock,
            (SELECT MIN(b.expire_date) FROM stock_batches b WHERE b.drug_id=d.id AND b.remain>0
                AND (b.expire_date IS NULL OR b.expire_date>=CURDATE())) near_expire
            FROM drug_dict d WHERE d.id=?");
        $st->execute([$did]);
        $d = $st->fetch();
        if (!$d) {
            $out[] = ['drug_id' => $did, 'name' => '', 'found' => false, 'enough' => false, 'alerts' => ['未建档']];
            continue;
        }
        /* 判据按可发量（未过期批次），与发药扣减同一本账：总账可能因漏记流水而与实物不符，
         * 拿总账判「不足」会让柜里有药的处方被拦下。告警也按可发量算，过期量单列不混进缺货。 */
        $av = stock_batch_avail($pdo, $did);
        $d['stock'] = $av['valid'];
        $alerts = stock_alert_of($d);
        if ($av['expired'] > 0) $alerts[] = '已过期' . $av['expired'];
        $enough = $av['valid'] >= $need;
        if (!$enough) $alerts[] = '不足';
        $out[] = ['drug_id' => $did, 'name' => $d['name'], 'unit' => $d['unit'],
            'stock' => round($av['valid'], 2), 'avail' => round($av['valid'], 2), 'expired' => round($av['expired'], 2),
            'min_stock' => round((float)$d['min_stock'], 2),
            'need' => $need, 'found' => true, 'enough' => $enough, 'alerts' => $alerts];
    }
    ok(['items' => $out, 'short_cnt' => count(array_filter($out, fn($x) => !$x['enough']))]);
}

/* 诊疗项目搜索 */
case 'search_proc': {
    $kw = trim($_GET['kw'] ?? '');
    if ($kw === '') ok(['procs' => []]);
    $st = $pdo->prepare('SELECT id, name, type, price FROM procedure_dict WHERE name LIKE ? ORDER BY name LIMIT 15');
    $st->execute(["%$kw%"]);
    ok(['procs' => $st->fetchAll()]);
}

/* AI 智能诊断：按 research-aidx.md 提示词（CliniQ 思路中文版）返回鉴别诊断；上游离线优雅降级 */
case 'ai_dx': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    $mode = ($_POST['mode'] ?? 'western') === 'tcm' ? 'tcm' : 'western';
    $st = $pdo->prepare('SELECT p.name, p.gender, p.age, r.chief_complaint, r.present_illness, r.physical_exam, r.allergy_history, r.diagnosis
        FROM visits v JOIN patients p ON p.id = v.patient_id LEFT JOIN opd_records r ON r.visit_id = v.id WHERE v.id = ?');
    $st->execute([$vid]);
    $c = clinical_dec_row($st->fetch() ?: []); /* 病历自由文本列密文入库，读出来先解密 */
    /* 优先采用前端传来的【实时采集病情】，未填的用数据库兜底 */
    $cc = trim($_POST['cc'] ?? '') ?: (string)($c['chief_complaint'] ?? '');
    $pi = trim($_POST['pi'] ?? '') ?: (string)($c['present_illness'] ?? '');
    $pe = trim($_POST['pe'] ?? '') ?: (string)($c['physical_exam'] ?? '');
    $al = trim($_POST['al'] ?? '') ?: (string)($c['allergy_history'] ?? '');
    $baseInfo = "【主诉】{$cc}\n【现病史】{$pi}\n【体格检查】{$pe}\n【既往史/过敏史】{$al}\n【年龄】{$c['age']} 【性别】{$c['gender']}";
    $ck = 'aidx_' . $mode . '_' . md5($baseInfo);
    $cached = ai_cache_get($ck);
    if ($cached !== null) ok($cached);
    if ($mode === 'tcm') {
        $task = <<<T
# 任务（中医辨证论治模式）
基于以上信息进行中医辨证：给出 3-5 个可能证型，按可能性从高到低排列。处方必须依据经典方剂（《方剂学》新世纪教材、《伤寒论》《金匮要略》等经典），证型判断依据《中医诊断学》《中医内科学》教材，并在字段中标注出处。严禁编造方剂、药物与出处。

# 输出要求（严格 JSON）
{"differentials":[{"diagnosis":"证型名（如：肝郁脾虚证）","supporting":"辨证依据（含舌脉要点）","against":"不符点（可空）","associated_symptoms":["伴随症状1","伴随症状2"],"physical_findings":"相关望闻切诊所见","suggested_tests":["建议检查1"],"confidence":"较可能/可能/需警惕但不能除外","red_flags":"须立即转诊的情况（可空）","formula":"推荐方剂名（如：逍遥散合四君子汤加减）","formula_source":"方剂出处（如：《方剂学》新世纪第5版／《伤寒论》）"}],"missing_info":["建议补充四诊信息"],"disclaimer":"本结果由 AI 依据教材与经典生成，仅供临床参考，不构成诊断或医疗建议，请以执业中医师面诊判断为准。"}
T;
    } else {
        $task = <<<T
# 任务（西医鉴别诊断模式）
基于以上信息，给出 3-5 个鉴别诊断，按可能性从高到低排列。诊断附 ICD-10 编码；治疗方案须依据《内科学》人卫版教材、相关临床诊疗指南、《中国药典》，并在 note 中标注出处；严禁编造药物与出处。

# 输出要求（严格 JSON）
{"differentials":[{"diagnosis":"诊断名称（规范中文病名，附 ICD-10 编码）","supporting":"诊断依据","against":"不符点（可空）","associated_symptoms":["伴随症状1","伴随症状2"],"physical_findings":"相关查体所见","suggested_tests":["建议检查1","建议检查2"],"confidence":"较可能/可能/需警惕但不能除外（禁止数字概率）","red_flags":"须立即转诊的情况（可空）"}],"missing_info":["建议补充采集的信息"],"disclaimer":"本结果由 AI 依据教材与指南生成，仅供临床参考，不构成诊断或医疗建议，请以医生面诊判断为准。"}
T;
    }
    $modeLabel = $mode === 'tcm' ? '中医' : '西医';
    $prompt = <<<P
# 角色
你是一名经验丰富的全科临床顾问（{$modeLabel}视角），为基层诊所医生提供诊疗参考。你的输出仅供参考，不构成诊断或医疗建议，最终诊疗决策由接诊医生做出。所有医学内容必须有明确依据（教材/经典/药典/指南），严禁编造。

# 输入
{$baseInfo}

{$task}

# 规则
1. 只依据输入信息推理，不得虚构；信息不足写进 missing_info。
2. 必须包含至少一条"需警惕但不能除外"的严重可治疾病（或急危重证型）。
3. 涉及急危重指征时在 red_flags 写出转诊建议。
4. associated_symptoms 为常见伴随症状词组（每条 2-6 字），供医生点击快捷写入病历。
5. 只输出 JSON 本体，不要 markdown 代码块包裹。disclaimer 字段原样保留。
P;
    $r = llm_chat([['role' => 'user', 'content' => $prompt]], 150);
    if ($r === null) ok(['differentials' => [], 'missing_info' => [], 'note' => 'AI 服务暂不可用（上游模型离线中，数据已保留；恢复后功能自动生效）']);
    $s = strpos($r, '{'); $e = strrpos($r, '}');
    $j = ($s !== false && $e !== false) ? json_decode(substr($r, $s, $e - $s + 1), true) : null;
    $dx = is_array($j) && isset($j['differentials']) && is_array($j['differentials']) ? array_slice($j['differentials'], 0, 5) : [];
    if (!$dx) ok(['differentials' => [], 'missing_info' => [], 'note' => 'AI 返回格式异常，请稍后重试']);
    $out = ['differentials' => $dx, 'missing_info' => (array)($j['missing_info'] ?? []),
        'disclaimer' => $j['disclaimer'] ?? '本结果由 AI 生成，仅供临床参考，不构成诊断或医疗建议，请以医生面诊判断为准。'];
    ai_cache_set($ck, $out);
    ok($out);
}

/* 采纳诊断时按需生成治疗方案（短输出，避免长响应截断） */
case 'ai_treatment': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    $dx = trim($_POST['diagnosis'] ?? '');
    if ($dx === '') fail('缺少诊断');
    $type = ($_POST['type'] ?? 'western') === 'tcm' ? 'tcm' : 'western';
    $st = $pdo->prepare('SELECT p.age, p.gender, r.allergy_history FROM visits v JOIN patients p ON p.id = v.patient_id LEFT JOIN opd_records r ON r.visit_id = v.id WHERE v.id = ?');
    $st->execute([$vid]);
    $c = clinical_dec_row($st->fetch() ?: []); /* 病历自由文本列密文入库，读出来先解密 */
    /* 优先采用前端传来的【实时采集病情】（最新主诉/现病史/查体/过敏史），数据库仅兜底 */
    $cc = trim($_POST['cc'] ?? '');
    $pi = trim($_POST['pi'] ?? '');
    $pe = trim($_POST['pe'] ?? '');
    $al = trim($_POST['al'] ?? '');
    if ($al === '') $al = (string)($c['allergy_history'] ?? '');
    if ($cc === '') $cc = '未填写';
    if ($pi === '') $pi = '未填写';
    if ($pe === '') $pe = '未填写';
    $ctxBlock = "【主诉】{$cc}\n【现病史】{$pi}\n【体格检查】{$pe}\n【过敏史】{$al}";
    if ($type === 'tcm') {
        $prompt = <<<P
# 角色
你是一名中医师，为下述诊断拟定【中药饮片处方模板】（辨证参考主诉症状），供接诊医师采纳后核对加减。输出仅供参考。处方必须出自经典方剂或《中医内科学》《方剂学》教材、《中国药典》2020版，严禁编造药味与剂量。

# 患者
【年龄】{$c['age']} 【性别】{$c['gender']}
{$ctxBlock}

# 诊断（西医病名，请按中医辨证思路拟定对应治法与方药）
{$dx}

# 输出要求（严格 JSON，只输出 JSON 本体不要代码块）
{"chinese_rx":[{"name":"饮片名","qty_g":10,"prep":"炮制（可空，如清炒/蜜炙）","decoct":"特殊煎法（可空，如先煎/后下/包煎）","note":"配伍用意","source":"出处（如：《方剂学》逍遥散／《中国药典》2020版）"}],"formula":"推荐方剂名（如：龙胆泻肝汤加减）","formula_source":"方剂出处（如：《方剂学》新世纪第5版／《太平惠民和剂局方》）","physio":[{"type":"针灸/艾灸/刮痧/拔罐/推拿","name":"方案名（如：针灸疏风散寒）","detail":"具体穴位或部位与操作（如：风池、风府、合谷、列缺，平补平泻，留针20分钟）","course":"疗程（如：每日1次×5天）","source":"出处（如：《针灸学》新世纪第5版）"}],"aux_tests":[{"name":"检查项目名","times":1}],"notes":"医嘱：忌口/煎服法等"}

# 规则
1. 6-12 味饮片，剂量以克为单位符合《中国药典》2020版常规用量；严守十八反十九畏；与过敏史冲突时换药并在 note 说明。
2. 每味药 source 标注出处；formula 与 formula_source 必填。note/source/医嘱等文本字段尽量精简（每处≤20字），加快生成。
3. aux_tests 为建议的辅助检查（0-3 项）。
4. physio 为该证的中医理疗方案（1-3 项，针灸须列具体穴位与手法，出处标《针灸学》等教材；与病情不符的理疗类型不要输出）。
P;
    } else {
        $prompt = <<<P
# 角色
你是一名基层诊所全科医生，为下述诊断制定【成人常规西医治疗方案模板】，供接诊医生采纳后核对修改。输出仅供参考。药物必须依据《内科学》人卫版教材、相关临床诊疗指南、《中国药典》2020版，严禁编造。

# 患者
【年龄】{$c['age']} 【性别】{$c['gender']}
{$ctxBlock}

# 诊断
{$dx}

# 输出要求（严格 JSON，只输出 JSON 本体不要代码块）
{"western_rx":[{"name":"通用药名","spec":"常见规格","usage":"口服","freq":"bid","dose":"1","dose_unit":"片","days":3,"qty":1,"qty_unit":"盒","note":"用药交代（可空）","source":"出处（如：《内科学》人卫第10版／相关指南名）"}],"aux_tests":[{"name":"检查项目名","times":1}],"notes":"注意事项，与过敏史冲突时在此提示"}

# 规则
1. 2-4 种常用药物，剂量符合成人常规；与过敏史冲突时换药并在 note 说明。
2. 每药 source 标注出处。note 等文本字段尽量精简（≤20字），加快生成。
3. aux_tests 为该诊断建议的辅助检查（0-3 项）。
P;
    }
    /* 缓存键：诊断+类型+实时病情（同一病情 15 分钟内秒回） */
    $ck = 'trt_' . $type . '_' . md5($dx . '|' . ($cc ?? '') . '|' . ($pi ?? '') . '|' . ($c['age'] ?? '') . ($c['gender'] ?? ''));
    $cached = ai_cache_get($ck);
    if ($cached !== null) ok($cached);
    $r = llm_chat([['role' => 'user', 'content' => $prompt]], 120);
    if ($r === null) fail('AI 服务暂不可用，请稍后重试');
    $s = strpos($r, '{'); $e = strrpos($r, '}');
    $j = ($s !== false && $e !== false) ? json_decode(substr($r, $s, $e - $s + 1), true) : null;
    if (!is_array($j)) fail('AI 返回格式异常，请重试');
    if ($type === 'tcm') {
        $out = ['chinese_rx' => (array)($j['chinese_rx'] ?? []), 'formula' => (string)($j['formula'] ?? ''),
            'physio' => (array)($j['physio'] ?? []),
            'aux_tests' => (array)($j['aux_tests'] ?? []), 'notes' => (string)($j['notes'] ?? ''), 'type' => 'tcm'];
        ai_cache_set($ck, $out);
        ok($out);
    }
    $out = ['western_rx' => (array)($j['western_rx'] ?? []), 'aux_tests' => (array)($j['aux_tests'] ?? []),
        'notes' => (string)($j['notes'] ?? ''), 'type' => 'western'];
    ai_cache_set($ck, $out);
    ok($out);
}

/* 问诊录音归档：上传保存（医疗录音留存，可回放/修正转写） */
case 'upload_recording': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    if (empty($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) fail('缺少音频');
    $dur = (int)($_POST['duration'] ?? 0);
    $dir = __DIR__ . '/uploads/audio/visit_' . $vid;
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $ext = pathinfo($_FILES['audio']['name'] ?? '', PATHINFO_EXTENSION) ?: 'webm';
    $ext = preg_replace('/[^a-z0-9]/i', '', strtolower($ext)) ?: 'webm';
    $fname = date('Ymd_His') . '_' . mt_rand(1000, 9999) . '.' . $ext;
    $rel = 'uploads/audio/visit_' . $vid . '/' . $fname;
    if (!move_uploaded_file($_FILES['audio']['tmp_name'], __DIR__ . '/' . $rel)) fail('保存音频失败');
    $st = $pdo->prepare('INSERT INTO visit_recordings (visit_id, file_path, duration_sec) VALUES (?,?,?)');
    $st->execute([$vid, $rel, $dur]);
    $rid = (int)$pdo->lastInsertId();
    ok(['rec_id' => $rid, 'url' => $rel]);
}

/* 录音列表（含转写，供回放/修正） */
case 'recording_list': {
    $vid = (int)($_GET['visit_id'] ?? $_POST['visit_id'] ?? 0);
    check_visit($vid);
    $st = $pdo->prepare('SELECT id, file_path, duration_sec, transcript, segments, created_at FROM visit_recordings WHERE visit_id = ? ORDER BY id DESC');
    $st->execute([$vid]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) { $r['url'] = $r['file_path']; unset($r['file_path']); }
    ok(['recordings' => $rows]);
}

/* 保存/修正归档转写 */
case 'save_recording_transcript': {
    $rid = (int)($_POST['rec_id'] ?? 0);
    $txt = $_POST['transcript'] ?? '';
    if ($rid <= 0) fail('缺少录音 ID');
    /* 归属校验：录音转写属诊疗记录，只有接诊医生本人（或 admin）能改。
     * 原先只判「录音存在」——任何登录角色都能改任何一条录音的转写，改错了不留痕也看不出。 */
    $st = $pdo->prepare('SELECT id, visit_id FROM visit_recordings WHERE id = ?');
    $st->execute([$rid]);
    $rec = $st->fetch();
    if (!$rec) fail('录音不存在', 404);
    $me = current_user();
    $vst = $pdo->prepare('SELECT doctor_id FROM visits WHERE id=?');
    $vst->execute([(int)$rec['visit_id']]);
    $doc = (int)$vst->fetchColumn();
    if ($me['role'] !== 'admin' && $doc !== (int)$me['uid'])
        fail('无权修改该录音的转写（该就诊不是你接诊的）', 403);
    /* 分段转写（逐句还原+回放）：JSON [{offset:秒,text}] */
    $segs = $_POST['segments'] ?? '';
    if ($segs !== '') {
        $j = json_decode($segs, true);
        if (is_array($j)) {
            $clean = [];
            foreach ($j as $s) {
                if (!is_array($s) || !isset($s['text'])) continue;
                $clean[] = ['offset' => (float)($s['offset'] ?? 0), 'text' => (string)$s['text']];
            }
            $segs = json_encode($clean, JSON_UNESCAPED_UNICODE);
        } else $segs = '';
    }
    $st = $pdo->prepare('UPDATE visit_recordings SET transcript = ?, segments = ? WHERE id = ?');
    $st->execute([$txt, $segs, $rid]);
    ok(['rec_id' => $rid]);
}

/* 整段录音精转：录音结束后用整段音频重新识别（精度高于 2s 分片），供对照修正 */
case 'asr_full': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    $ASR_FULL_ENDPOINTS = [
        ['base' => 'http://127.0.0.1:18792/v1', 'key' => 'local', 'model' => 'r2t2'],      // M5 MAX R2T2（隧道）
        ['base' => 'http://127.0.0.1:18765/v1', 'key' => 'local', 'model' => 'whisper-1'], // 服务器本机 whisper 兜底
    ];
    /* 优先用已归档的录音文件（rec_id）：服务器本地读取，免手机二次上传大文件 */
    $rid = (int)($_POST['rec_id'] ?? 0);
    if ($rid > 0) {
        $st = $pdo->prepare('SELECT file_path FROM visit_recordings WHERE id = ?');
        $st->execute([$rid]);
        $fp = $st->fetch()['file_path'] ?? '';
        $abs = realpath(__DIR__ . '/' . ltrim($fp, '/'));
        if ($abs && str_starts_with($abs, __DIR__ . '/uploads/') && is_file($abs)) {
            $_FILES['audio'] = ['tmp_name' => $abs, 'error' => UPLOAD_ERR_OK];
        }
    }
    if (empty($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) fail('缺少音频');
    $tmp = $_FILES['audio']['tmp_name'];
    $err = '';
    foreach ($ASR_FULL_ENDPOINTS as $ep) {
        $ch = curl_init(rtrim($ep['base'], '/') . '/audio/transcriptions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 600, /* 整段精转耗时长（约 1/16 实时） */
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $ep['key']],
            CURLOPT_POSTFIELDS => [
                'model' => $ep['model'] ?? 'whisper-1',
                'audio' => new CURLFile($tmp, 'audio/webm', 'full.webm'),
            ],
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($body !== false && $http === 200) {
            $j = json_decode($body, true);
            if (isset($j['text']) && trim((string)$j['text']) !== '') {
                /* 整段模式只做保守清洗：剔引导语泄漏 + 标点归一，不整句丢内容 */
                $clean = asr_clean(trim((string)$j['text'], " |　"), false);
                ok(['text' => $clean]);
            }
        }
        $err = $cerr ?: "HTTP {$http} {$body}";
    }
    error_log("[yyb-asrfull] FAIL visit={$vid} size=" . filesize($tmp) . " err=" . substr($err, 0, 300));
    fail('整段精转暂不可用：' . $err);
}

/* ===== 门诊检验报告：上传/AI 分析/列表/删除（复用 IMAGE_PROMPTS：面色/舌苔/化验单） ===== */
case 'visit_upload': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    $type = trim($_POST['type'] ?? '化验单');
    if (!isset($IMAGE_PROMPTS[$type])) $type = '化验单';
    if (empty($_FILES['files'])) fail('缺少文件');
    $dir = __DIR__ . '/uploads/visit_' . $vid;
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $out = [];
    foreach ($_FILES['files']['name'] as $i => $n) {
        if ($_FILES['files']['error'][$i] !== UPLOAD_ERR_OK) continue;
        $check = @getimagesize($_FILES['files']['tmp_name'][$i]);
        if ($check === false) continue;
        $tmp = $_FILES['files']['tmp_name'][$i];
        $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic'])) $ext = 'jpg';
        $name = 'v' . $vid . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . '/' . $name)) continue;
        $rel = 'uploads/visit_' . $vid . '/' . $name;
        $pdo->prepare('INSERT INTO visit_images (visit_id, path, type) VALUES (?,?,?)')->execute([$vid, $rel, $type]);
        $out[] = ['id' => (int)$pdo->lastInsertId(), 'path' => $rel, 'type' => $type];
    }
    if (!$out) fail('上传失败');
    ok(['images' => $out]);
}
/* 患者历次就诊（门诊「历史」tab 弹窗用） */
case 'patient_visits': {
    $pid = (int)($_POST['patient_id'] ?? $_GET['patient_id'] ?? 0);
    if (!$pid) fail('缺少患者 ID');
    $st = $pdo->prepare("SELECT v.id, v.status, v.registered_at, v.finished_at, r.diagnosis, r.chief_complaint
        FROM visits v LEFT JOIN opd_records r ON r.visit_id = v.id
        WHERE v.patient_id = ? ORDER BY v.id DESC LIMIT 30");
    $st->execute([$pid]);
    ok(['visits' => clinical_dec_rows($st->fetchAll())]); /* 诊断/主诉密文入库 */
}
/* ===== 门诊用户管理（患者 360 档案） ===== */
case 'patient_profile': {
    $pid = (int)($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者 ID');
    $st = $pdo->prepare('SELECT * FROM patients WHERE id=?'); $st->execute([$pid]);
    $p = $st->fetch(); if (!$p) fail('患者不存在', 404);

    $st = $pdo->prepare("SELECT COUNT(*) cnt, COALESCE(SUM(total_fee),0) total_fee,
        COALESCE(AVG(NULLIF(total_fee,0)),0) avg_fee,
        MIN(registered_at) first_at, MAX(registered_at) last_at,
        SUM(visit_type='复诊') revisit_cnt, SUM(visit_type='初诊') first_cnt,
        SUM(reg_fee) reg_sum, SUM(herb_fee) herb_sum, SUM(treat_fee) treat_sum, SUM(drug_fee) drug_sum
        FROM visits WHERE patient_id=?");
    $st->execute([$pid]); $s = $st->fetch();
    $cnt = (int)$s['cnt'];
    $stats = [
        'visit_cnt' => $cnt,
        'total_fee' => round((float)$s['total_fee'], 2),
        'avg_fee' => round((float)$s['avg_fee'], 2),
        'first_at' => $s['first_at'], 'last_at' => $s['last_at'],
        'revisit_cnt' => (int)$s['revisit_cnt'], 'first_cnt' => (int)$s['first_cnt'],
        'revisit_rate' => $cnt > 0 ? round((int)$s['revisit_cnt'] / $cnt * 100, 1) : 0,
        'fee_breakdown' => [
            'reg' => round((float)$s['reg_sum'], 2), 'herb' => round((float)$s['herb_sum'], 2),
            'treat' => round((float)$s['treat_sum'], 2), 'drug' => round((float)$s['drug_sum'], 2),
        ],
        'days_since_last' => $s['last_at'] ? (int)floor((time() - strtotime($s['last_at'])) / 86400) : null,
        'span_days' => ($s['first_at'] && $s['last_at']) ? (int)floor((strtotime($s['last_at']) - strtotime($s['first_at'])) / 86400) : 0,
    ];

    $st = $pdo->prepare("SELECT DATE_FORMAT(registered_at,'%Y-%m') m, COUNT(*) c, COALESCE(SUM(total_fee),0) f
        FROM visits WHERE patient_id=? GROUP BY m ORDER BY m");
    $st->execute([$pid]); $monthly = $st->fetchAll();

    /* 病种统计：诊断已密文入库，SQL 没法 GROUP BY，聚合搬到 PHP（口径见 clinical_diag_stats） */
    $diag = clinical_diag_stats($pdo, 'v.patient_id=?', [$pid], 15, false);

    $st = $pdo->prepare("SELECT v.id, v.registered_at, v.visit_type, v.status, v.reg_fee, v.herb_fee, v.treat_fee, v.drug_fee,
        v.total_fee, v.source, r.diagnosis, r.chief_complaint, r.present_illness, r.tcm_checklist, r.dental_chart
        FROM visits v LEFT JOIN opd_records r ON r.visit_id=v.id
        WHERE v.patient_id=? ORDER BY v.registered_at DESC, v.id DESC LIMIT 100");
    $st->execute([$pid]); $visits = clinical_dec_rows($st->fetchAll()); /* 诊断/主诉/现病史密文入库 */

    $st = $pdo->prepare("SELECT i.id, i.visit_id, i.path, i.type, i.created_at, v.registered_at
        FROM visit_images i JOIN visits v ON v.id=i.visit_id WHERE v.patient_id=? ORDER BY i.id DESC LIMIT 40");
    $st->execute([$pid]); $images = $st->fetchAll();

    $st = $pdo->prepare("SELECT vr.id, vr.visit_id, vr.file_path, vr.duration_sec, vr.created_at,
        LEFT(COALESCE(vr.transcript,''), 120) tx, v.registered_at
        FROM visit_recordings vr JOIN visits v ON v.id=vr.visit_id WHERE v.patient_id=? ORDER BY vr.id DESC LIMIT 40");
    $st->execute([$pid]); $recs = $st->fetchAll();
    $recCnt = count($recs);

    ok(['patient' => $p, 'stats' => $stats, 'monthly' => $monthly, 'diagnosis' => $diag,
        'visits' => $visits, 'images' => $images, 'recording_cnt' => $recCnt, 'recordings' => $recs]);
}
case 'patient_ext_save': {
    require_perm('patient_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者 ID');
    $st = $pdo->prepare('SELECT id FROM patients WHERE id=?'); $st->execute([$pid]);
    if (!$st->fetch()) fail('患者不存在', 404);
    $marital = in_array($_POST['marital'] ?? '', ['未婚','已婚','离异','丧偶','未知'], true) ? $_POST['marital'] : '未知';
    $gender = in_array($_POST['gender'] ?? '', ['男','女','未知'], true) ? $_POST['gender'] : '未知';
    $num = function ($v) { $v = trim((string)$v); return ($v === '' || !is_numeric($v)) ? null : (float)$v; };
    $pf = phone_fields(trim($_POST['phone'] ?? '')); /* 联系人电话同理加密：也是患者家属的真实号码 */
    $nf = name_fields(trim($_POST['name'] ?? ''));   /* 姓名/证件号加密与盲索引同一次写入（见 lib/name.php） */
    $idf = id_fields(trim($_POST['id_card'] ?? ''));
    $sql = "UPDATE patients SET name=?, name_h=?, gender=?, age=?, birthdate=?, phone=?, phone_h=?, id_card=?, id_h=?, address=?,
        allergy=?, note=?, occupation=?, marital=?, contact_name=?, contact_phone=?, height=?, weight=?,
        blood_pressure=?, past_history=?, family_history=?, source=?, tags=?, member_level=?, member_card=?
        WHERE id=?";
    /* 自由文本七列整批加密（住址/过敏史/备注/职业/血压/既往史/家族史）。
     * 这七列此前一直是明文，且没有任何 SQL 检索依赖——加密不影响任何查询语义。 */
    $ft = crypt_text_fields([
        'address' => trim($_POST['address'] ?? ''), 'allergy' => trim($_POST['allergy'] ?? ''),
        'note' => trim($_POST['note'] ?? ''), 'occupation' => trim($_POST['occupation'] ?? ''),
        'blood_pressure' => trim($_POST['blood_pressure'] ?? ''),
        'past_history' => trim($_POST['past_history'] ?? ''),
        'family_history' => trim($_POST['family_history'] ?? ''),
    ]);
    $pdo->prepare($sql)->execute([
        $nf['name'], $nf['name_h'], $gender, trim($_POST['age'] ?? ''),
        ($_POST['birthdate'] ?? '') ?: null, $pf['phone'], $pf['phone_h'], $idf['id_card'], $idf['id_h'],
        $ft['address'], $ft['allergy'], $ft['note'],
        $ft['occupation'], $marital, name_enc(trim($_POST['contact_name'] ?? '')),
        crypt_enc(trim($_POST['contact_phone'] ?? '')), $num($_POST['height'] ?? ''), $num($_POST['weight'] ?? ''),
        $ft['blood_pressure'], $ft['past_history'], $ft['family_history'],
        trim($_POST['source'] ?? ''), trim($_POST['tags'] ?? ''), trim($_POST['member_level'] ?? '') ?: '普通',
        trim($_POST['member_card'] ?? ''), $pid,
    ]);
    phone_index_sync($pdo, $pid, trim($_POST['phone'] ?? ''));
    name_index_sync($pdo, $pid, trim($_POST['name'] ?? ''));   /* 改名/换证件号后索引必须重建，否则搜新值命中不了 */
    id_index_sync($pdo, $pid, trim($_POST['id_card'] ?? ''));
    ok(['patient_id' => $pid]);
}
case 'patient_visit_detail': {
    $vid = (int)($_GET['visit_id'] ?? $_POST['visit_id'] ?? 0);
    if ($vid <= 0) fail('缺少就诊 ID');
    $st = $pdo->prepare("SELECT v.id, v.patient_id, v.doctor_id, v.status, v.visit_type, v.reg_fee, v.herb_fee,
        v.treat_fee, v.drug_fee, v.total_fee, v.clinic_name, v.registered_at, v.finished_at, v.source
        FROM visits v WHERE v.id=?"); $st->execute([$vid]);
    $v = $st->fetch(); if (!$v) fail('就诊记录不存在', 404);
    $st = $pdo->prepare("SELECT chief_complaint, present_illness, allergy_history, physical_exam, inspection,
        diagnosis, auxiliary_exam, treatments, notes, tcm_checklist, dental_chart FROM opd_records WHERE visit_id=?");
    $st->execute([$vid]); $r = $st->fetch(); if (!$r) { $r = new stdClass(); } else { $r = clinical_dec_row($r); }
    $st = $pdo->prepare("SELECT id, type, items, doses, total, created_at FROM prescriptions WHERE visit_id=? ORDER BY id");
    $st->execute([$vid]); $rx = $st->fetchAll();
    $st = $pdo->prepare("SELECT id, path, type, created_at FROM visit_images WHERE visit_id=? ORDER BY id");
    $st->execute([$vid]); $imgs = $st->fetchAll();
    ok(['visit' => $v, 'record' => $r, 'prescriptions' => $rx, 'images' => $imgs]);
}
case 'analytics_overview': {
    $from = trim($_GET['from'] ?? '');
    $to = trim($_GET['to'] ?? '');
    $where = '1';
    $params = [];
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where .= ' AND v.registered_at>=?'; $params[] = $from . ' 00:00:00'; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $where .= ' AND v.registered_at<=?'; $params[] = $to . ' 23:59:59'; }

    $st = $pdo->prepare("SELECT COUNT(*) visits, COUNT(DISTINCT v.patient_id) patients,
        COALESCE(SUM(v.total_fee),0) revenue, COALESCE(AVG(NULLIF(v.total_fee,0)),0) avg_fee,
        SUM(v.visit_type='复诊') revisit_cnt, SUM(v.visit_type='初诊') first_cnt
        FROM visits v WHERE $where"); $st->execute($params); $core = $st->fetch();

    $st = $pdo->prepare("SELECT DATE_FORMAT(v.registered_at,'%Y-%m') m, COUNT(*) c, COALESCE(SUM(v.total_fee),0) f
        FROM visits v WHERE $where GROUP BY m ORDER BY m"); $st->execute($params); $monthly = $st->fetchAll();

    $st = $pdo->prepare("SELECT SUM(v.reg_fee) reg, SUM(v.herb_fee) herb, SUM(v.treat_fee) treat, SUM(v.drug_fee) drug
        FROM visits v WHERE $where"); $st->execute($params); $fees = $st->fetch();

    /* 病种统计（含金额）：同上，聚合在 PHP 里做 */
    $diag = clinical_diag_stats($pdo, $where, $params, 20, true);

    $st = $pdo->prepare("SELECT p.gender, COUNT(*) c FROM patients p WHERE p.is_deleted=0 GROUP BY p.gender"); $st->execute();
    $gender = $st->fetchAll();

    $ageRows = $pdo->query("SELECT age FROM patients WHERE is_deleted=0 AND age IS NOT NULL AND age<>''")->fetchAll(PDO::FETCH_COLUMN);
    $buckets = ['0-17' => 0, '18-29' => 0, '30-39' => 0, '40-49' => 0, '50-59' => 0, '60-69' => 0, '70-79' => 0, '80+' => 0, '未知' => 0];
    foreach ($ageRows as $a) {
        if (!is_numeric($a)) { $buckets['未知']++; continue; }
        $n = (int)$a;
        if ($n < 18) $buckets['0-17']++; elseif ($n < 30) $buckets['18-29']++; elseif ($n < 40) $buckets['30-39']++;
        elseif ($n < 50) $buckets['40-49']++; elseif ($n < 60) $buckets['50-59']++; elseif ($n < 70) $buckets['60-69']++;
        elseif ($n < 80) $buckets['70-79']++; else $buckets['80+']++;
    }
    $ageDist = [];
    foreach ($buckets as $k => $v) { $ageDist[] = ['bucket' => $k, 'c' => $v]; }

    $top = $pdo->query("SELECT p.id, p.name, p.archive_no, p.gender, p.age,
        COUNT(v.id) cnt, COALESCE(SUM(v.total_fee),0) fee, MAX(v.registered_at) last_at
        FROM patients p JOIN visits v ON v.patient_id=p.id WHERE p.is_deleted=0
        GROUP BY p.id ORDER BY fee DESC LIMIT 15")->fetchAll();

    $dormant = $pdo->query("SELECT p.id, p.name, p.archive_no, p.phone, MAX(v.registered_at) last_at,
        DATEDIFF(NOW(), MAX(v.registered_at)) days_gap, COUNT(v.id) cnt
        FROM patients p JOIN visits v ON v.patient_id=p.id WHERE p.is_deleted=0
        GROUP BY p.id HAVING days_gap>=180 ORDER BY days_gap DESC LIMIT 20")->fetchAll();

    $newMonthly = $pdo->query("SELECT DATE_FORMAT(created_at,'%Y-%m') m, COUNT(*) c FROM patients
        WHERE is_deleted=0 GROUP BY m ORDER BY m")->fetchAll();

    $vt = $pdo->query("SELECT visit_type, COUNT(*) c FROM visits GROUP BY visit_type")->fetchAll();

    ok(['core' => [
        'visits' => (int)$core['visits'], 'patients' => (int)$core['patients'],
        'revenue' => round((float)$core['revenue'], 2), 'avg_fee' => round((float)$core['avg_fee'], 2),
        'revisit_cnt' => (int)$core['revisit_cnt'], 'first_cnt' => (int)$core['first_cnt'],
        'revisit_rate' => ((int)$core['visits'] > 0) ? round((int)$core['revisit_cnt'] / (int)$core['visits'] * 100, 1) : 0,
        'total_patients' => (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE is_deleted=0")->fetchColumn(),
    ], 'monthly' => $monthly, 'fee_breakdown' => $fees, 'diagnosis' => $diag,
        'gender' => $gender, 'age_dist' => $ageDist, 'top_patients' => $top,
        'dormant' => $dormant, 'new_monthly' => $newMonthly, 'visit_types' => $vt]);
}

/* ===== 客户自动分析与随访（客户维护闭环） =====
 * 口径统一在 lib/followup.php（分层 SQL 只有一份），这里只做参数校验与落库。
 * 权限：查看走 followup_view；生成任务与写触达记录走 followup_edit。
 */
case 'followup_stats': {
    require_perm('followup_view');
    ok(['stats' => fu_stats($pdo)]);
}

case 'followup_layers': {
    require_perm('followup_view');
    $sample = (int)($_GET['sample'] ?? 6);
    if ($sample < 1) $sample = 6; if ($sample > 30) $sample = 30;
    ok(['layers' => fu_all_layers($pdo, $sample)]);
}

case 'followup_rows': {
    require_perm('followup_view');
    $kind = trim((string)($_GET['kind'] ?? ''));
    $limit = (int)($_GET['limit'] ?? 200);
    $offset = (int)($_GET['offset'] ?? 0);
    if (!isset(fu_layers()[$kind])) fail('未知分层：' . $kind);
    $rows = fu_layer_rows($pdo, $kind, $limit, $offset);
    /* 标注每行当前是否已有未关闭任务，页面据此把「生成」按钮置灰 */
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['pid'], $rows);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT patient_id, kind, id, status FROM followup_tasks
            WHERE open_key IS NOT NULL AND patient_id IN ($ph)");
        $st->execute($ids);
        $map = [];
        foreach ($st->fetchAll() as $t) $map[$t['patient_id'] . '-' . $t['kind']] = ['id' => (int)$t['id'], 'status' => $t['status']];
        foreach ($rows as &$r) $r['task'] = $map[$r['pid'] . '-' . $kind] ?? null;
        unset($r);
    }
    $L = fu_layers()[$kind];
    ok(['kind' => $kind, 'label' => $L['label'], 'desc' => $L['desc'], 'color' => $L['color'], 'rows' => $rows]);
}

case 'followup_scan': {
    require_perm('followup_edit');
    $raw = trim((string)($_POST['kinds'] ?? $_GET['kinds'] ?? ''));
    $kinds = $raw === '' ? [] : array_filter(array_map('trim', explode(',', $raw)));
    $cap = (int)($_POST['cap'] ?? 500);
    if ($cap < 50) $cap = 500; if ($cap > 2000) $cap = 2000;
    $u = current_user();
    $res = fu_scan($pdo, $kinds, (int)$u['uid'], (string)$u['username'], $cap);
    audit_write('followup_scan', 'followup', $res['batch'], [
        'summary' => '生成随访任务 ' . $res['created'] . ' 条，已存在跳过 ' . $res['skipped'] . ' 条',
        'after' => ['batch' => $res['batch'], 'kinds' => array_keys($res['layers']),
            'created' => $res['created'], 'skipped' => $res['skipped']]]);
    ok($res);
}

case 'followup_list': {
    require_perm('followup_view');
    $status = trim((string)($_GET['status'] ?? 'open'));
    $kind = trim((string)($_GET['kind'] ?? ''));
    $kw = trim((string)($_GET['kw'] ?? ''));
    $limit = (int)($_GET['limit'] ?? 100); if ($limit < 1) $limit = 100; if ($limit > 500) $limit = 500;
    $w = '1'; $p = [];
    if ($status === 'open') { $w .= ' AND t.open_key IS NOT NULL'; }
    elseif ($status === 'overdue') { $w .= " AND t.open_key IS NOT NULL AND t.due_date<CURDATE()"; }
    elseif ($status !== '' && $status !== 'all') { $w .= ' AND t.status=?'; $p[] = $status; }
    if ($kind !== '' && isset(fu_layers()[$kind])) { $w .= ' AND t.kind=?'; $p[] = $kind; }
    if ($kw !== '') { $w .= ' AND (p.archive_no LIKE ?';
        $p[] = "%$kw%";
        /* 姓名加密后 LIKE 一条都命中不了，改走子串盲索引（口径见 lib/name.php） */
        $nids = name_search_ids($pdo, $kw);
        if ($nids) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($nids), '?')) . ')'; array_push($p, ...$nids); }
        $kwi = phone_search_ids($pdo, $kw);
        if ($kwi) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($kwi), '?')) . ')'; array_push($p, ...$kwi); }
        $w .= ')'; }
    $st = $pdo->prepare("SELECT t.id, t.patient_id, t.kind, t.reason, t.due_date, t.status, t.assignee_uid,
        t.batch, t.created_at, t.closed_at, p.name, p.phone, p.archive_no, p.gender, p.age,
        DATEDIFF(CURDATE(), t.due_date) overdue_days,
        (SELECT COUNT(*) FROM followup_logs l WHERE l.task_id=t.id) log_cnt,
        (SELECT MAX(l.created_at) FROM followup_logs l WHERE l.task_id=t.id) last_log_at
        FROM followup_tasks t JOIN patients p ON p.id=t.patient_id
        WHERE $w ORDER BY (t.open_key IS NULL), t.due_date ASC, t.id DESC LIMIT $limit");
    $st->execute($p);
    $rows = $st->fetchAll();
    $LB = []; foreach (fu_layers() as $k => $v) $LB[$k] = ['label' => $v['label'], 'color' => $v['color']];
    $ST = ['pending' => '待随访', 'contacted' => '已联系', 'booked' => '已预约',
        'arrived' => '已到诊', 'lost' => '失联', 'closed' => '已关闭'];
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id']; $r['patient_id'] = (int)$r['patient_id'];
        $r['log_cnt'] = (int)$r['log_cnt']; $r['overdue_days'] = (int)$r['overdue_days'];
        $r['kind_label'] = $LB[$r['kind']]['label'] ?? $r['kind'];
        $r['kind_color'] = $LB[$r['kind']]['color'] ?? '#888';
        $r['status_label'] = $ST[$r['status']] ?? $r['status'];
        $r['is_open'] = $r['closed_at'] === null;
    }
    unset($r);
    ok(['rows' => $rows, 'status_labels' => $ST, 'kind_labels' => $LB, 'stats' => fu_stats($pdo)]);
}

case 'followup_log': {
    require_perm('followup_edit');
    $tid = (int)($_POST['task_id'] ?? 0);
    if ($tid <= 0) fail('缺少任务 ID');
    $st = $pdo->prepare('SELECT id, patient_id, kind, status, open_key FROM followup_tasks WHERE id=?');
    $st->execute([$tid]); $t = $st->fetch();
    if (!$t) fail('随访任务不存在', 404);
    if ($t['open_key'] === null) fail('该任务已关闭，不能再记录触达');

    $method = trim((string)($_POST['method'] ?? '电话'));
    $result = trim((string)($_POST['result'] ?? ''));
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
    $next = trim((string)($_POST['next_date'] ?? ''));
    $M = ['电话', '微信', '短信', '到店', '其他'];
    $R = ['已联系', '未接', '空号', '已预约', '已到诊', '拒绝', '其他'];
    if (!in_array($method, $M, true)) fail('未知触达方式：' . $method);
    if (!in_array($result, $R, true)) fail('未知触达结果：' . $result);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $next)) $next = null;

    $u = current_user();
    $pdo->prepare('INSERT INTO followup_logs (task_id, patient_id, method, result, note, next_date, auto, uid, username)
        VALUES (?,?,?,?,?,?,0,?,?)')
        ->execute([$tid, (int)$t['patient_id'], $method, $result, crypt_enc($note), $next,
            (int)$u['uid'], mb_substr((string)$u['username'], 0, 50)]);

    /* 状态推进：结果决定任务状态。已到诊/已预约直接闭环或推进；拒绝与空号不闭环（还留着后续再试）。 */
    $newStatus = null; $close = false;
    if ($result === '已到诊') { $newStatus = 'arrived'; $close = true; }
    elseif ($result === '已预约') { $newStatus = 'booked'; }
    elseif ($result === '拒绝') { $newStatus = 'closed'; $close = true; }
    elseif ($result === '空号') { $newStatus = 'lost'; $close = true; }
    else { $newStatus = 'contacted'; }

    if ($close) {
        $pdo->prepare('UPDATE followup_tasks SET status=?, closed_at=NOW(), updated_at=NOW(), open_key=NULL WHERE id=?')
            ->execute([$newStatus, $tid]);
    } else {
        /* 未闭环则把应随访日推到约定日期，避免明天又出现在「逾期」里 */
        $pdo->prepare('UPDATE followup_tasks SET status=?, updated_at=NOW(), due_date=COALESCE(?, due_date) WHERE id=?')
            ->execute([$newStatus, $next, $tid]);
    }
    audit_write('followup_log', 'followup_task', (string)$tid, [
        'summary' => '随访触达 ' . $method . '→' . $result . '（患者 ' . (int)$t['patient_id'] . '）',
        'patient_id' => (int)$t['patient_id'],
        'after' => ['method' => $method, 'result' => $result, 'status' => $newStatus]]);
    ok(['task_id' => $tid, 'status' => $newStatus, 'closed' => $close, 'stats' => fu_stats($pdo)]);
}

case 'followup_close': {
    require_perm('followup_edit');
    $tid = (int)($_POST['task_id'] ?? 0);
    if ($tid <= 0) fail('缺少任务 ID');
    $st = $pdo->prepare('SELECT id, patient_id, status, open_key FROM followup_tasks WHERE id=?');
    $st->execute([$tid]); $t = $st->fetch();
    if (!$t) fail('随访任务不存在', 404);
    if ($t['open_key'] === null) fail('该任务已关闭');
    $to = trim((string)($_POST['to'] ?? 'closed'));
    if (!in_array($to, ['closed', 'lost', 'arrived'], true)) fail('未知关闭去向：' . $to);
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
    $u = current_user();
    $pdo->prepare("UPDATE followup_tasks SET status=?, closed_at=NOW(), updated_at=NOW(), open_key=NULL WHERE id=?")
        ->execute([$to, $tid]);
    $pdo->prepare('INSERT INTO followup_logs (task_id, patient_id, method, result, note, auto, uid, username)
        VALUES (?,?,?,?,?,0,?,?)')
        ->execute([$tid, (int)$t['patient_id'], '其他',
            $to === 'arrived' ? '已到诊' : ($to === 'lost' ? '空号' : '其他'), crypt_enc($note),
            (int)$u['uid'], mb_substr((string)$u['username'], 0, 50)]);
    audit_write('followup_close', 'followup_task', (string)$tid, [
        'summary' => '关闭随访任务（' . $t['status'] . '→' . $to . '）',
        'patient_id' => (int)$t['patient_id'], 'after' => ['status' => $to]]);
    ok(['task_id' => $tid, 'status' => $to, 'stats' => fu_stats($pdo)]);
}

case 'followup_patient': {
    require_perm('followup_view');
    $pid = (int)($_GET['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者 ID');
    $st = $pdo->prepare("SELECT id, kind, reason, due_date, status, created_at, closed_at
        FROM followup_tasks WHERE patient_id=? ORDER BY id DESC LIMIT 50");
    $st->execute([$pid]);
    $tasks = $st->fetchAll();
    $st = $pdo->prepare("SELECT l.id, l.task_id, l.method, l.result, l.note, l.next_date, l.auto, l.username, l.created_at
        FROM followup_logs l WHERE l.patient_id=? ORDER BY l.id DESC LIMIT 100");
    $st->execute([$pid]);
    $logs = $st->fetchAll();
    $LB = []; foreach (fu_layers() as $k => $v) $LB[$k] = $v['label'];
    foreach ($tasks as &$t) { $t['kind_label'] = $LB[$t['kind']] ?? $t['kind']; $t['id'] = (int)$t['id']; }
    unset($t);
    ok(['tasks' => $tasks, 'logs' => $logs]);
}

/* ===== 业绩报表：医生/项目/人群/时段/复诊周期/环比多维统计 ===== */
case 'report_perf': {
    require_perm('report_view');
    list($from, $to) = report_range();
    $names = doctor_names();
    /* 数据范围：doctor 角色默认只看本人业绩（scope=all 显式放大）；admin/cashier 默认全院，
       可用 doctor_id 下钻单个医生。医生视角下「新增患者」「收款金额」不按医生切分，页面需标注。 */
    $u = current_user();
    $docId = (int)($_GET['doctor_id'] ?? 0);
    if ($u['role'] === 'doctor' && (string)($_GET['scope'] ?? '') !== 'all') $docId = (int)$u['uid'];
    $dw = $docId > 0 ? ' AND doctor_id=?' : '';
    $cur = report_agg($from, $to, $docId);
    list($pFrom, $pTo) = report_prev_range($from, $to);
    $prev = report_agg($pFrom, $pTo, $docId);
    $cmp = [];
    foreach (['visits', 'revenue', 'net_revenue', 'avg_fee', 'revisit_rate', 'new_patients', 'charge_paid'] as $k) {
        $cmp[$k] = ['now' => $cur[$k], 'prev' => $prev[$k], 'delta' => report_delta($cur[$k], $prev[$k])];
    }
    $t0 = $from . ' 00:00:00'; $t1 = $to . ' 23:59:59';
    $dp = $docId > 0 ? [$docId] : [];

    /* 医生维度 */
    $st = $pdo->prepare("SELECT doctor_id, COUNT(*) visits, COUNT(DISTINCT patient_id) pts,
        COALESCE(SUM(total_fee),0) revenue, COALESCE(SUM(reg_fee),0) reg, COALESCE(SUM(herb_fee),0) herb,
        COALESCE(SUM(treat_fee),0) treat, COALESCE(SUM(drug_fee),0) drug,
        SUM(visit_type='初诊') first_cnt, SUM(visit_type='复诊') revisit_cnt
        FROM visits WHERE registered_at BETWEEN ? AND ?$dw GROUP BY doctor_id ORDER BY revenue DESC");
    $st->execute(array_merge([$t0, $t1], $dp));
    $byDoc = [];
    foreach ($st->fetchAll() as $r) {
        $v = (int)$r['visits']; $f = round((float)$r['revenue'], 2); $rv = (int)$r['revisit_cnt'];
        $byDoc[] = ['doctor_id' => (int)$r['doctor_id'], 'doctor' => report_doctor_label((int)$r['doctor_id'], $names),
            'visits' => $v, 'patients' => (int)$r['pts'], 'revenue' => $f,
            'avg_fee' => $v > 0 ? round($f / $v, 2) : 0.0,
            'reg' => round((float)$r['reg'], 2), 'herb' => round((float)$r['herb'], 2),
            'treat' => round((float)$r['treat'], 2), 'drug' => round((float)$r['drug'], 2),
            'first_cnt' => (int)$r['first_cnt'], 'revisit_cnt' => $rv,
            'revisit_rate' => $v > 0 ? round($rv / $v * 100, 1) : 0.0,
            'share' => $cur['revenue'] > 0 ? round($f / $cur['revenue'] * 100, 1) : 0.0];
    }

    /* 项目维度（记账口径）：visits 费用字段拆分 */
    $itemBook = [];
    foreach ([['挂号费', 'reg'], ['中药费', 'herb'], ['治疗费', 'treat'], ['西药/成药费', 'drug']] as $x) {
        $itemBook[] = ['item' => $x[0], 'amount' => $cur[$x[1]],
            'share' => $cur['revenue'] > 0 ? round($cur[$x[1]] / $cur['revenue'] * 100, 1) : 0.0];
    }

    /* 项目维度（收费明细口径）：仅已收款单据，不按医生切分（收费单无医生归属字段） */
    $st = $pdo->prepare("SELECT ci.kind, COUNT(*) line_cnt, COALESCE(SUM(ci.qty),0) qty, COALESCE(SUM(ci.amount),0) amount
        FROM charge_items ci JOIN charge_orders co ON co.id=ci.order_id
        WHERE co.status='paid' AND co.paid_at BETWEEN ? AND ? GROUP BY ci.kind ORDER BY amount DESC");
    $st->execute([$t0, $t1]);
    $kindCn = ['reg' => '挂号', 'herb' => '中药', 'drug' => '西药/成药', 'infusion' => '输液',
        'treat' => '治疗', 'exam' => '检查', 'other' => '其他'];
    $itemCharged = [];
    foreach ($st->fetchAll() as $r) {
        $itemCharged[] = ['kind' => (string)$r['kind'], 'kind_cn' => $kindCn[(string)$r['kind']] ?? (string)$r['kind'],
            'lines' => (int)$r['line_cnt'], 'qty' => round((float)$r['qty'], 2), 'amount' => round((float)$r['amount'], 2)];
    }

    /* 人群标签贡献 */
    $st = $pdo->prepare("SELECT t.id, t.name, COUNT(DISTINCT v.patient_id) pts, COUNT(*) visits, COALESCE(SUM(v.total_fee),0) fee
        FROM patient_tag_links l JOIN patient_tags t ON t.id=l.tag_id
        JOIN visits v ON v.patient_id=l.patient_id AND v.registered_at BETWEEN ? AND ?" . str_replace('doctor_id', 'v.doctor_id', $dw) . "
        GROUP BY t.id, t.name ORDER BY fee DESC");
    $st->execute(array_merge([$t0, $t1], $dp));
    $byTag = [];
    foreach ($st->fetchAll() as $r) {
        $v = (int)$r['visits']; $f = round((float)$r['fee'], 2);
        $byTag[] = ['tag_id' => (int)$r['id'], 'tag' => (string)$r['name'], 'patients' => (int)$r['pts'],
            'visits' => $v, 'fee' => $f, 'avg_fee' => $v > 0 ? round($f / $v, 2) : 0.0];
    }

    /* 时段热力：星期(0=周一)×小时，稀疏返回，前端补零 */
    $st = $pdo->prepare("SELECT WEEKDAY(registered_at) w, HOUR(registered_at) h, COUNT(*) c,
        COALESCE(SUM(total_fee),0) f FROM visits WHERE registered_at BETWEEN ? AND ?$dw
        GROUP BY w, h ORDER BY w, h");
    $st->execute(array_merge([$t0, $t1], $dp));
    $heat = [];
    foreach ($st->fetchAll() as $r) {
        $heat[] = ['w' => (int)$r['w'], 'h' => (int)$r['h'], 'c' => (int)$r['c'], 'f' => round((float)$r['f'], 2)];
    }

    /* 复诊周期：区间内初诊 → 该患者下一次就诊的间隔天数，按桶统计 */
    $st = $pdo->prepare("SELECT v1.id, v1.registered_at t1, MIN(v2.registered_at) t2
        FROM visits v1 JOIN visits v2 ON v2.patient_id=v1.patient_id AND v2.registered_at>v1.registered_at
        WHERE v1.visit_type='初诊' AND v1.registered_at BETWEEN ? AND ?" . str_replace('doctor_id', 'v1.doctor_id', $dw) . "
        GROUP BY v1.id, v1.registered_at");
    $st->execute(array_merge([$t0, $t1], $dp));
    $gapBuckets = ['≤3天' => 0, '4-7天' => 0, '8-15天' => 0, '16-30天' => 0, '31-90天' => 0, '91-180天' => 0, '>180天' => 0];
    $gapNone = 0; $gapSum = 0; $gapCnt = 0;
    foreach ($st->fetchAll() as $r) {
        if (empty($r['t2'])) { $gapNone++; continue; }
        $d = (int)floor((strtotime((string)$r['t2']) - strtotime((string)$r['t1'])) / 86400);
        if ($d <= 3) $gapBuckets['≤3天']++; elseif ($d <= 7) $gapBuckets['4-7天']++;
        elseif ($d <= 15) $gapBuckets['8-15天']++; elseif ($d <= 30) $gapBuckets['16-30天']++;
        elseif ($d <= 90) $gapBuckets['31-90天']++; elseif ($d <= 180) $gapBuckets['91-180天']++;
        else $gapBuckets['>180天']++;
        $gapSum += $d; $gapCnt++;
    }
    $revisitGap = [];
    foreach ($gapBuckets as $k => $c) $revisitGap[] = ['bucket' => $k, 'c' => $c];
    $revisitGap[] = ['bucket' => '未复诊', 'c' => $gapNone];

    /* 日趋势（区间内） */
    $st = $pdo->prepare("SELECT DATE(registered_at) d, COUNT(*) c, COALESCE(SUM(total_fee),0) f
        FROM visits WHERE registered_at BETWEEN ? AND ?$dw GROUP BY d ORDER BY d");
    $st->execute(array_merge([$t0, $t1], $dp));
    $daily = [];
    foreach ($st->fetchAll() as $r) {
        $daily[] = ['date' => (string)$r['d'], 'visits' => (int)$r['c'], 'revenue' => round((float)$r['f'], 2)];
    }

    ok(['from' => $from, 'to' => $to, 'prev_from' => $pFrom, 'prev_to' => $pTo,
        'scope' => $docId > 0 ? 'doctor' : 'all', 'doctor_id' => $docId,
        'scope_note' => $docId > 0 ? '新增患者与收款金额为全院口径，不按医生切分' : '',
        'summary' => $cur, 'compare' => $cmp,
        'by_doctor' => $byDoc, 'item_book' => $itemBook, 'item_charged' => $itemCharged,
        'by_tag' => $byTag, 'heat' => $heat, 'revisit_gap' => $revisitGap,
        'revisit_gap_avg_days' => $gapCnt > 0 ? round($gapSum / $gapCnt, 1) : 0,
        'revisit_gap_cnt' => $gapCnt, 'daily' => $daily]);
}
/* 业绩报表导出 CSV（Excel 兼容：UTF-8 BOM + CRLF），口径与 report_perf 一致 */
case 'report_export': {
    require_perm('report_view');
    list($from, $to) = report_range();
    $names = doctor_names();
    $u = current_user();
    $docId = (int)($_GET['doctor_id'] ?? 0);
    if ($u['role'] === 'doctor' && (string)($_GET['scope'] ?? '') !== 'all') $docId = (int)$u['uid'];
    $dw = $docId > 0 ? ' AND doctor_id=?' : '';
    $cur = report_agg($from, $to, $docId);
    $st = $pdo->prepare("SELECT doctor_id, COUNT(*) visits, COALESCE(SUM(total_fee),0) revenue,
        COALESCE(SUM(reg_fee),0) reg, COALESCE(SUM(herb_fee),0) herb, COALESCE(SUM(treat_fee),0) treat,
        COALESCE(SUM(drug_fee),0) drug, SUM(visit_type='初诊') first_cnt, SUM(visit_type='复诊') revisit_cnt
        FROM visits WHERE registered_at BETWEEN ? AND ?$dw GROUP BY doctor_id ORDER BY revenue DESC");
    $st->execute(array_merge([$from . ' 00:00:00', $to . ' 23:59:59'], $docId > 0 ? [$docId] : []));
    $rows = [['医生', '就诊人次', '收入合计', '挂号费', '中药费', '治疗费', '西药费', '初诊', '复诊', '复诊率%']];
    foreach ($st->fetchAll() as $r) {
        $v = (int)$r['visits'];
        $rows[] = [report_doctor_label((int)$r['doctor_id'], $names), $v,
            number_format((float)$r['revenue'], 2, '.', ''), number_format((float)$r['reg'], 2, '.', ''),
            number_format((float)$r['herb'], 2, '.', ''), number_format((float)$r['treat'], 2, '.', ''),
            number_format((float)$r['drug'], 2, '.', ''), (int)$r['first_cnt'], (int)$r['revisit_cnt'],
            $v > 0 ? round((int)$r['revisit_cnt'] / $v * 100, 1) : 0];
    }
    $rows[] = [];
    $rows[] = ['区间合计', $cur['visits'], number_format($cur['revenue'], 2, '.', ''),
        number_format($cur['reg'], 2, '.', ''), number_format($cur['herb'], 2, '.', ''),
        number_format($cur['treat'], 2, '.', ''), number_format($cur['drug'], 2, '.', ''),
        $cur['first_cnt'], $cur['revisit_cnt'], $cur['revisit_rate']];
    /* 转义口径统一走 csv_cell_line：报表导出行数很少（医生榜+合计几十行），不需要流式，
     * 但绝不能自己再写一份转义——两处转义必然漂移，改一处漏一处就出脏 CSV。 */
    csv_send('perf_' . $from . '_' . $to . '.csv', $rows);
}
/* ==================== AI 缓存命中率 ====================
 * 缓存本身早就有了（同参数 15 分钟内复用），但一直是「黑盒省调用」：没人知道到底省了多少、
 * 哪类生成在反复烧钱、缓存里是否躺着一堆再也不会被复用的条目。这里把命中率摆出来对照。 */
case 'ai_endpoint_list': {
    require_perm('user_manage');
    $rows = ai_endpoint_rows($pdo);
    /* 表里有数据时标记「当前生效」的端点（启用的最小 sort） */
    $inUseId = null;
    foreach ($rows as $r) if ((int)$r['enabled'] === 1) { $inUseId = (int)$r['id']; break; }
    $out = [];
    foreach ($rows as $r) {
        $r['in_use'] = ((int)$r['id'] === $inUseId);
        /* key 脱敏显示：页面只需要知道配没配，不需要看到全文 */
        $out[] = $r;
    }
    ok(['rows' => $out]);
}
case 'ai_endpoint_get': {
    require_perm('user_manage');
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT id, sort, base, api_key, model, note, enabled FROM ai_endpoints WHERE id=?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) fail('端点不存在', 404);
    ok(['row' => $row]);
}
case 'ai_endpoint_save': {
    require_perm('user_manage');
    $id = (int)($_POST['id'] ?? 0);
    $sort = (int)($_POST['sort'] ?? 10);
    $base = trim($_POST['base'] ?? '');
    $key = trim($_POST['key'] ?? '');
    $model = trim($_POST['model'] ?? '');
    $note = trim($_POST['note'] ?? '');
    $enabled = (int)!empty($_POST['enabled']);
    if ($base === '' || $model === '') fail('端点地址与模型名不能为空');
    if (!filter_var($base, FILTER_VALIDATE_URL)) fail('端点地址不是合法 URL');
    if ($id > 0) {
        $st = $pdo->prepare('UPDATE ai_endpoints SET sort=?, base=?, api_key=?, model=?, note=?, enabled=? WHERE id=?');
        $st->execute([$sort, $base, $key, $model, $note, $enabled, $id]);
        audit_write('ai_endpoint_update', 'ai_config', (string)$id, ['summary' => "修改 AI 端点 [$sort] $base · $model" . ($enabled ? '' : '（停用）')]);
    } else {
        $st = $pdo->prepare('INSERT INTO ai_endpoints (sort, base, api_key, model, note, enabled) VALUES (?,?,?,?,?,?)');
        $st->execute([$sort, $base, $key, $model, $note, $enabled]);
        audit_write('ai_endpoint_create', 'ai_config', (string)$pdo->lastInsertId(), ['summary' => "新增 AI 端点 [$sort] $base · $model"]);
    }
    ok(['ok' => true]);
}
case 'ai_endpoint_toggle': {
    require_perm('user_manage');
    $id = (int)($_POST['id'] ?? 0);
    $enabled = (int)!empty($_POST['enabled']);
    $st = $pdo->prepare('UPDATE ai_endpoints SET enabled=? WHERE id=?');
    $st->execute([$enabled, $id]);
    audit_write('ai_endpoint_toggle', 'ai_config', (string)$id, ['summary' => ($enabled ? '启用' : '停用') . " AI 端点 #$id"]);
    ok(['ok' => true]);
}
case 'ai_endpoint_del': {
    require_perm('user_manage');
    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT base, model FROM ai_endpoints WHERE id=?');
    $st->execute([$id]);
    $o = $st->fetch();
    if (!$o) fail('端点不存在', 404);
    $pdo->prepare('DELETE FROM ai_endpoints WHERE id=?')->execute([$id]);
    audit_write('ai_endpoint_delete', 'ai_config', (string)$id, ['summary' => "删除 AI 端点 {$o['base']} · {$o['model']}"]);
    ok(['ok' => true]);
}
case 'ai_endpoint_test': {
    require_perm('user_manage');
    $rows = ai_endpoint_rows($pdo);
    $out = []; $allOk = true;
    foreach ($rows as $r) {
        if (!(int)$r['enabled']) continue; /* 停用的不测 */
        $r2 = ai_endpoint_probe($r);
        $r2['sort'] = (int)$r['sort'];
        $r2['base'] = $r['base'];
        $r2['model'] = $r['model'];
        $out[] = $r2;
        if (!$r2['ok']) $allOk = false;
    }
    ok(['rows' => $out, 'all_ok' => $allOk]);
}
case 'ai_cache_stats': {
    require_perm('report_view');
    $days = (int)($_GET['days'] ?? 7);
    if ($days < 1) $days = 1;
    if ($days > 14) $days = 14; /* 统计文件本身只留 14 天，问更长区间没有意义 */
    ok(ai_cache_stats($days));
}
case 'ai_cache_purge': {
    if (!can('*')) fail('无权限：仅管理员可清理缓存');
    $n = ai_cache_purge();
    audit_write('ai_cache_purge', 'cache', 'all', ['summary' => '清理 AI 结果缓存 ' . $n . ' 条']);
    ok(['ok' => true, 'purged' => $n]);
}
/* ==================== 数据导出中心 ====================
 * 此前只有业绩报表能导出 CSV，就诊/患者/处方/收费/审计都没有出口——数据进得来出不去，
 * 换系统、给上级报数、做年度归档都只能靠手抄。这里补齐五类导出。
 * 统一口径：Excel 兼容（UTF-8 BOM + CRLF）、逐格加引号、文件名带区间，空区间=全量。 */

/* 就诊明细：一行一次就诊，含诊断（取自病历）与费用构成 */
case 'export_visits': {
    require_perm('export_data');
    list($f, $t) = export_range();
    list($w, $args) = export_where([], [], 'v.registered_at', $f, $t);
    $sql = "SELECT v.id, v.registered_at, v.patient_id, p.name, p.gender, p.age, p.phone, p.archive_no,
            v.doctor_id, v.visit_type, v.status, v.reg_fee, v.herb_fee, v.treat_fee, v.drug_fee, v.total_fee,
            v.pay_status, o.diagnosis
        FROM visits v LEFT JOIN patients p ON p.id = v.patient_id
        LEFT JOIN opd_records o ON o.visit_id = v.id"
        . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY v.registered_at, v.id';
    /* 医生名映射必须在开无缓冲查询之前取好：无缓冲期间同一连接不允许再跑别的查询 */
    $names = doctor_names();
    $PAY = ['unpaid' => '未付', 'paid' => '已付', 'refunded' => '已退'];
    $ST = labels_visit_map();
    export_unbuffered($pdo);
    $st = $pdo->prepare($sql); $st->execute($args);
    csv_stream_start('visits_' . ($f !== '' ? $f : 'all') . '_' . ($t !== '' ? $t : 'all') . '.csv');
    csv_stream_row(['就诊号', '挂号时间', '患者ID', '姓名', '性别', '年龄', '电话', '建档号', '接诊医生',
        '就诊类型', '状态', '挂号费', '中药费', '治疗费', '西药费', '合计', '支付状态', '诊断']);
    while ($r = $st->fetch()) {
        csv_stream_row([$r['id'], (string)$r['registered_at'], $r['patient_id'], (string)$r['name'], (string)$r['gender'],
            (string)$r['age'], (string)$r['phone'], (string)$r['archive_no'],
            report_doctor_label((int)$r['doctor_id'], $names), (string)$r['visit_type'],
            $ST[$r['status']] ?? $r['status'], $r['reg_fee'], $r['herb_fee'], $r['treat_fee'], $r['drug_fee'],
            $r['total_fee'], $PAY[$r['pay_status']] ?? $r['pay_status'], strip_ai_note(crypt_dec_or((string)$r['diagnosis']))]);
    }
    $st->closeCursor();
    export_buffered($pdo);
    csv_stream_end();
}

/* 处方逐味明细：一行一味，供药房抓药核对与用药审计。空处方保留一行（否则剂数/金额信息丢失） */
case 'export_rx_items': {
    require_perm('export_data');
    list($f, $t) = export_range();
    list($w, $args) = export_where([], [], 'rx.created_at', $f, $t);
    $sql = "SELECT rx.id, rx.visit_id, v.patient_id, p.name, rx.created_at, rx.type, rx.doses, rx.total, rx.items
        FROM prescriptions rx LEFT JOIN visits v ON v.id = rx.visit_id
        LEFT JOIN patients p ON p.id = v.patient_id"
        . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY rx.created_at, rx.id';
    $TP = ['western' => '西药', 'chinese' => '中药', 'infusion' => '输液'];
    export_unbuffered($pdo);
    $st = $pdo->prepare($sql); $st->execute($args);
    csv_stream_start('rx_items_' . ($f !== '' ? $f : 'all') . '_' . ($t !== '' ? $t : 'all') . '.csv');
    csv_stream_row(['处方ID', '就诊号', '患者ID', '姓名', '开方时间', '处方类型', '剂数', '处方金额',
        '药味', '炮制/规格', '单味数量', '单位', '单价', '备注']);
    while ($r = $st->fetch()) {
        $items = json_decode((string)$r['items'], true);
        $items = is_array($items) ? $items : [];
        $base = [$r['id'], $r['visit_id'], $r['patient_id'], (string)$r['name'], (string)$r['created_at'],
            $TP[$r['type']] ?? $r['type'], (string)$r['doses'], $r['total']];
        if (!$items) { csv_stream_row(array_merge($base, ['（空处方）', '', '', '', '', ''])); continue; }
        foreach ($items as $it) {
            /* 空药名也照原样输出一行，不跳过：导出是审计底稿，行数必须与库里逐味条目
             * 一一对应。跳过空行会让「处方有几味」对不上账，比多一行噪音更难查。 */
            csv_stream_row(array_merge($base, [trim((string)($it['name'] ?? '')), (string)($it['prep'] ?? ''),
                (string)($it['qty'] ?? ''), (string)($it['qty_unit'] ?? ''), (string)($it['price'] ?? ''),
                (string)($it['note'] ?? '')]));
        }
    }
    $st->closeCursor();
    export_buffered($pdo);
    csv_stream_end();
}

/* 患者档案：含身份证与过敏史（导出用途明确，不做脱敏；未建档删除的排除） */
case 'export_patients': {
    require_perm('export_data');
    export_unbuffered($pdo);
    $st = $pdo->query("SELECT id, archive_no, name, gender, age, birthdate, phone, id_card, address, allergy,
        past_history, family_history, tags, member_level, first_visit_at, last_visit_at, created_at, py_abbr
        FROM patients WHERE is_deleted = 0 ORDER BY id");
    csv_stream_start('patients_' . date('Ymd') . '.csv');
    csv_stream_row(['患者ID', '建档号', '姓名', '性别', '年龄', '出生日期', '电话', '身份证', '地址', '过敏史',
        '既往史', '家族史', '标签', '会员等级', '初诊时间', '末诊时间', '建档时间', '拼音简拼']);
    while ($r = $st->fetch()) {
        csv_stream_row([$r['id'], (string)$r['archive_no'], (string)$r['name'], (string)$r['gender'], (string)$r['age'],
            (string)$r['birthdate'], (string)$r['phone'], (string)$r['id_card'], (string)$r['address'],
            (string)$r['allergy'], (string)$r['past_history'], (string)$r['family_history'], (string)$r['tags'],
            (string)$r['member_level'], (string)$r['first_visit_at'], (string)$r['last_visit_at'],
            (string)$r['created_at'], (string)$r['py_abbr']]);
    }
    $st->closeCursor();
    export_buffered($pdo);
    csv_stream_end();
}

/* 收费流水：按开单时间，含支付/退款状态与操作员（对账与日结的底稿） */
case 'export_charge': {
    require_perm('export_data');
    list($f, $t) = export_range();
    list($w, $args) = export_where([], [], 'o.created_at', $f, $t);
    $sql = "SELECT o.order_no, o.visit_id, o.patient_id, p.name, o.total, o.paid, o.change_amt, o.status,
            o.pay_method, o.operator, o.paid_at, o.refund_at, o.refund_reason, o.created_at
        FROM charge_orders o LEFT JOIN patients p ON p.id = o.patient_id"
        . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY o.created_at, o.id';
    $ST = ['pending' => '待付', 'paid' => '已付', 'refunded' => '已退', 'void' => '作废'];
    $PM = pay_methods(); /* 支付方式口径单点在 lib/pay.php，此处不再抄一份 */
    export_unbuffered($pdo);
    $st = $pdo->prepare($sql); $st->execute($args);
    csv_stream_start('charge_' . ($f !== '' ? $f : 'all') . '_' . ($t !== '' ? $t : 'all') . '.csv');
    csv_stream_row(['单号', '就诊号', '患者ID', '姓名', '应收', '实收', '找零', '状态', '支付方式', '操作员',
        '支付时间', '退款时间', '退款原因', '开单时间']);
    while ($r = $st->fetch()) {
        csv_stream_row([$r['order_no'], $r['visit_id'], $r['patient_id'], (string)$r['name'], $r['total'], $r['paid'],
            $r['change_amt'], $ST[$r['status']] ?? $r['status'], $PM[$r['pay_method']] ?? (string)$r['pay_method'],
            (string)$r['operator'], (string)$r['paid_at'], (string)$r['refund_at'], (string)$r['refund_reason'],
            (string)$r['created_at']]);
    }
    $st->closeCursor();
    export_buffered($pdo);
    csv_stream_end();
}

/* 审计日志：留痕导出（合规检查与纠纷复盘用），权限按 audit_view 单独判定 */
case 'export_audit': {
    require_perm('audit_view');
    list($f, $t) = export_range();
    list($w, $args) = export_where([], [], 'created_at', $f, $t);
    $sql = "SELECT created_at, username, role, action, target_type, target_id, visit_id, patient_id, summary, ip
        FROM audit_logs" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id';
    export_unbuffered($pdo);
    $st = $pdo->prepare($sql); $st->execute($args);
    csv_stream_start('audit_' . ($f !== '' ? $f : 'all') . '_' . ($t !== '' ? $t : 'all') . '.csv');
    csv_stream_row(['时间', '操作人', '角色', '动作', '对象类型', '对象ID', '就诊号', '患者ID', '摘要', 'IP']);
    while ($r = $st->fetch()) {
        csv_stream_row([(string)$r['created_at'], (string)$r['username'], (string)$r['role'], (string)$r['action'],
            (string)$r['target_type'], (string)$r['target_id'], $r['visit_id'], $r['patient_id'],
            (string)$r['summary'], (string)$r['ip']]);
    }
    $st->closeCursor();
    export_buffered($pdo);
    csv_stream_end();
}

case 'visit_images': {
    $vid = (int)($_GET['visit_id'] ?? $_POST['visit_id'] ?? 0);
    check_visit($vid);
    $st = $pdo->prepare('SELECT id, path, type, ai_result, created_at FROM visit_images WHERE visit_id=? ORDER BY id DESC');
    $st->execute([$vid]);
    ok(['images' => $st->fetchAll()]);
}
case 'visit_ai_image': {
    $iid = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM visit_images WHERE id=?'); $st->execute([$iid]);
    $img = $st->fetch(); if (!$img) fail('图片不存在', 404);
    check_visit((int)$img['visit_id']);
    $abs = __DIR__ . '/' . $img['path'];
    if (!is_file($abs)) fail('文件丢失', 404);
    $data = base64_encode(file_get_contents($abs));
    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    $mime = $ext === 'png' ? 'image/png' : ($ext === 'gif' ? 'image/gif' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg'));
    $prompt = (isset($IMAGE_PROMPTS[$img['type']]) ? $IMAGE_PROMPTS[$img['type']] : $IMAGE_PROMPTS['化验单'])
        . "\n\n补充要求：这是门诊患者的" . $img['type'] . "照片，请结合门诊场景给出简明分析（要点式，≤300字），异常项单独标出。";
    $result = null; $err = '';
    foreach ($LLM_ENDPOINTS as $ep) {
        $ch = curl_init(rtrim($ep['base'], '/') . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $ep['key']],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $ep['model'],
                'messages' => [['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,$data"]],
                ]]],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $res = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($res !== false) {
            $j = json_decode($res, true);
            if (!empty($j['choices'][0]['message']['content'])) { $result = $j['choices'][0]['message']['content']; break; }
        }
    }
    if ($result === null) fail('AI 解析失败：' . ($err ?: '模型不可用'), 502);
    $pdo->prepare('UPDATE visit_images SET ai_result=? WHERE id=?')->execute([$result, $iid]);
    ok(['id' => $iid, 'ai_result' => $result]);
}
case 'visit_img_del': {
    $iid = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM visit_images WHERE id=?'); $st->execute([$iid]);
    $img = $st->fetch(); if (!$img) fail('图片不存在', 404);
    check_visit((int)$img['visit_id']);
    $abs = __DIR__ . '/' . $img['path'];
    if (is_file($abs)) @unlink($abs);
    $pdo->prepare('DELETE FROM visit_images WHERE id=?')->execute([$iid]);
    ok(['deleted' => $iid]);
}

/* 处方安全审查：规则引擎（rules.php 配对表+过敏交叉）优先，AI 补充；warnings 带 source 字段 */
case 'ai_rx_review': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    $v = check_visit($vid);
    $st = $pdo->prepare('SELECT p.name, p.gender, p.age, p.allergy, r.diagnosis, r.notes
        FROM visits v JOIN patients p ON p.id = v.patient_id LEFT JOIN opd_records r ON r.visit_id = v.id WHERE v.id = ?');
    $st->execute([$vid]);
    $c = clinical_dec_row($st->fetch() ?: []); /* 病历自由文本列密文入库，读出来先解密 */
    $st = $pdo->prepare('SELECT items FROM prescriptions WHERE visit_id=?'); $st->execute([$vid]);
    $items = [];
    foreach ($st->fetchAll() as $r) foreach (json_decode((string)$r['items'], true) ?: [] as $it) $items[] = $it;
    if (!$items) fail('暂无处方可审查');
    /* ---- 规则引擎层（确定性，优先级最高）---- */
    $alerts = [];
    $allergy = (string)($c['allergy'] ?? '');
    if ($allergy !== '') {
        foreach ($items as $it) {
            $n = (string)($it['name'] ?? '');
            // 青霉素过敏 → 阿莫西林/头孢 交叉；其他过敏原直接子串匹配
            if (mb_strpos($allergy, '青霉素') !== false && preg_match('/阿莫西林|头孢|青霉素/', $n)) {
                $alerts[] = ['type' => 'allergy', 'drug' => $n, 'title' => "{$n} 与患者青霉素过敏史可能交叉过敏", 'mechanism' => 'β-内酰胺类交叉反应', 'suggestion' => '停用，换用大环内酯类等替代药'];
            } elseif ($allergy !== '' && $n !== '' && mb_strpos($n, $allergy) !== false) {
                $alerts[] = ['type' => 'allergy', 'drug' => $n, 'title' => "{$n} 与患者过敏史「{$allergy}」相关", 'mechanism' => '过敏原匹配', 'suggestion' => '停用并核实过敏史'];
            }
        }
    }
    $tcmItems = array_values(array_filter($items, fn($x) => ($x['type'] ?? 'western') === 'chinese'));
    if ($tcmItems) {
        require_once __DIR__ . '/rules.php';
        $parsed = ['ok' => true, 'chief_complaint' => 'x', 'syndrome' => 'x', 'present_illness' => 'x',
                   'tongue' => '', 'pulse' => '', 'pregnant' => (bool)preg_match('/妊娠|怀孕|孕[0-9一二三四五六七八九十周月]|孕妇/', (string)($c['notes'] ?? '')),
                   'drugs' => array_map(fn($t) => ['name' => (string)$t['name'], 'dose' => 1.0], $tcmItems)];
        $res = validate_record($parsed);
        foreach ($res['warnings'] as $w) {
            if (preg_match('/十八反|十九畏|妊娠|药典/', $w)) $alerts[] = ['type' => 'tcm', 'drug' => '', 'title' => $w, 'mechanism' => '中药配伍/妊娠/药典规则', 'suggestion' => '请复核处方'];
        }
    }
    foreach ($alerts as &$a) $a += ['severity' => 'high', 'source' => 'rule_engine'];
    unset($a);
    /* ---- AI 补充层 ---- */
    $rxText = '';
    foreach ($items as $i => $it) $rxText .= ($i + 1) . '. ' . $it['name'] . ' ' . ($it['spec'] ?? '') . ' 单次' . ($it['dose'] ?? '') . ' ' . ($it['freq'] ?? '') . ' ' . ($it['usage'] ?? '') . ' ' . ($it['days'] ?? '') . "天\n";
    $ruleJson = json_encode($alerts, JSON_UNESCAPED_UNICODE);
    $prompt = <<<P
# 角色
你是处方安全审查助手。你的输出仅供参考，最终处方决定权与责任在开方医生。

# 输入
【患者】年龄 {$c['age']}，性别 {$c['gender']}
【过敏史】{$c['allergy']}
【诊断】{$c['diagnosis']}
【拟开处方】
$rxText
# 系统规则命中结果（来自规则引擎，优先级最高）
$ruleJson

# 任务
逐条审查拟开处方，输出 warnings。审查维度：过敏冲突（含交叉过敏）、剂量异常、配伍禁忌/重复用药、特殊人群、中药十八反十九畏。

# 输出要求（严格 JSON）
{"pass":true,"warnings":[{"severity":"critical|high|medium|info","type":"allergy|dosage|interaction|special_population|tcm","drug":"药名","title":"一句话标题","mechanism":"机制","suggestion":"建议","source":"ai_review"}],"checked_scope":"已审查 N 条处方","disclaimer":"本审查由 AI 与规则库生成，仅供开方医生参考，不能替代医生的临床判断与药典核对，开方前请再次核对药品说明书。"}

# 规则
1. rule_engine_alerts 中已有的命中必须原样保留在 warnings 中（source=rule_engine），不得删除或降级。
2. 无法核实的剂量范围不得报 dosage warning。
3. 输出 JSON 之外不得有任何解释文字；disclaimer 字段原样保留。
P;
    $r = llm_chat([['role' => 'user', 'content' => $prompt]], 120);
    $aiWarnings = []; $aiPass = null; $checkedScope = '';
    if ($r !== null) {
        $s = strpos($r, '{'); $e = strrpos($r, '}');
        $j = ($s !== false && $e !== false) ? json_decode(substr($r, $s, $e - $s + 1), true) : null;
        if (is_array($j)) {
            if (array_key_exists('pass', $j)) $aiPass = (bool)$j['pass'];
            $checkedScope = (string)($j['checked_scope'] ?? '');
            if (isset($j['warnings']) && is_array($j['warnings'])) {
                foreach ($j['warnings'] as $w) {
                    if (($w['source'] ?? 'ai_review') === 'rule_engine') continue; // 规则命中不重复
                    $aiWarnings[] = $w + ['source' => 'ai_review'];
                }
            }
        }
    }
    /* pass 口径：存在 critical 或 high 级命中即不放行。不能只看 critical——
       过敏交叉、十八反这类 high 命中若仍报「通过」，前端会显示「✅ 审查通过」
       同时列出警示，临床上是误导。AI 明确判 false 时同样不放行。 */
    $blocking = array_filter(array_merge($alerts, $aiWarnings),
        fn($a) => in_array((string)($a['severity'] ?? ''), ['critical', 'high'], true));
    ok(['pass' => empty($blocking) && $aiPass !== false,
        'warnings' => array_merge($alerts, $aiWarnings),
        'checked_scope' => $checkedScope,
        'note' => $r === null ? 'AI 服务暂不可用（上游模型离线中，数据已保留；恢复后功能自动生效），仅返回规则引擎结果' : 'AI 建议仅供参考',
        'disclaimer' => '本审查由 AI 与规则库生成，仅供开方医生参考，不能替代医生的临床判断与药典核对，开方前请再次核对药品说明书。']);
}

/* 诊断字典搜索（diag_dict，来源 OpenHIS xt_zd） */
case 'search_diag': {
    $kw = trim($_GET['kw'] ?? '');
    if ($kw === '') ok(['diags' => []]);
    $st = $pdo->prepare('SELECT id, zd_code, name, name_tcm, icd_code, category FROM diag_dict
        WHERE name LIKE ? OR name_tcm LIKE ? OR icd_code LIKE ? OR zd_code LIKE ? ORDER BY category DESC, id LIMIT 15');
    $st->execute(["%$kw%", "%$kw%", "%$kw%", "%$kw%"]);
    ok(['diags' => $st->fetchAll()]);
}

/* 处方模板（旧接口，仅兼容保留）：只存处方 items，不含病历要点/检查/治疗。
 * 页面早已改用 opd_templates 那套完整模板（tpl_list/tpl_get/tpl_save/tpl_del），
 * 这两个接口的唯一调用方是已下线的 reception_old_ui.php。保留是为了不打断可能仍在调它的外部脚本；
 * 数据（rx_templates）只有 1 条，不再新增。新代码一律用 tpl_*，不要再用这一对。 */
case 'save_rx_template': {
    $uid = (int)($_SESSION['uid'] ?? 1);
    $name = trim($_POST['name'] ?? '');
    if ($name === '') fail('模板名为空');
    $items = json_decode($_POST['items'] ?? '[]', true);
    if (!is_array($items)) fail('items JSON 格式错误');
    $pdo->prepare('INSERT INTO rx_templates (doctor_id, name, items) VALUES (?,?,?)')
        ->execute([$uid, $name, json_encode($items, JSON_UNESCAPED_UNICODE)]);
    ok(['id' => (int)$pdo->lastInsertId()]);
}
case 'get_templates': { /* 旧接口，见 save_rx_template 上方说明 */
    $uid = (int)($_SESSION['uid'] ?? 1);
    $st = $pdo->prepare('SELECT id, name, items FROM rx_templates WHERE doctor_id=? ORDER BY id DESC LIMIT 50');
    $st->execute([$uid]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['items'] = json_decode($r['items'], true);
    ok(['templates' => $rows]);
}

/* ============ 病历与处方模板体系（阶段二第 1 项） ============
 * 模板=病历要点+处方+辅助检查+治疗项目。应用时填充接诊表单不写库，
 * 医生确认后自行保存，避免覆盖正在编辑的内容。 */
case 'tpl_list': {
    $uid = (int)($_SESSION['uid'] ?? 1);
    $cat = trim((string)($_GET['category'] ?? ''));
    $kw = trim((string)($_GET['kw'] ?? ''));
    $w = 'doctor_id=?';
    $args = [$uid];
    if ($cat !== '') { $w .= ' AND category=?'; $args[] = $cat; }
    if ($kw !== '') { $w .= ' AND name LIKE ?'; $args[] = '%' . $kw . '%'; }
    $st = $pdo->prepare("SELECT id, name, category, chief_complaint, diagnosis, rx_items, aux, treatments, use_cnt, updated_at
        FROM opd_templates WHERE $w ORDER BY use_cnt DESC, id DESC LIMIT 100");
    $st->execute($args);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rx = json_decode((string)$r['rx_items'], true) ?: [];
        $aux = json_decode((string)$r['aux'], true) ?: [];
        $trt = json_decode((string)$r['treatments'], true) ?: [];
        $rows[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'category' => $r['category'],
            'chief_complaint' => $r['chief_complaint'], 'diagnosis' => $r['diagnosis'],
            'rx_cnt' => count($rx), 'aux_cnt' => count($aux), 'trt_cnt' => count($trt),
            'use_cnt' => (int)$r['use_cnt'], 'updated_at' => $r['updated_at']];
    }
    /* 分类清单供筛选下拉 */
    $st = $pdo->prepare("SELECT category, COUNT(*) c FROM opd_templates WHERE doctor_id=? AND category<>'' GROUP BY category ORDER BY c DESC");
    $st->execute([$uid]);
    ok(['rows' => $rows, 'categories' => $st->fetchAll()]);
}

/* 取模板全文；顺手累加使用次数（按取用计，反映医生实际偏好） */
case 'tpl_get': {
    $uid = (int)($_SESSION['uid'] ?? 1);
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM opd_templates WHERE id=? AND doctor_id=?');
    $st->execute([$id, $uid]);
    $t = $st->fetch();
    if (!$t) fail('模板不存在', 404);
    $pdo->prepare('UPDATE opd_templates SET use_cnt=use_cnt+1 WHERE id=?')->execute([$id]);
    $t['rx_items'] = json_decode((string)$t['rx_items'], true) ?: [];
    $t['aux'] = json_decode((string)$t['aux'], true) ?: [];
    $t['treatments'] = json_decode((string)$t['treatments'], true) ?: [];
    $t['inspection'] = json_decode((string)$t['inspection'], true) ?: [];
    /* 模板存的是「方子」，不是价格快照——套用时重新取价。
     * 旧模板迁过来的条目 price 全是 0、drug_id 为空（迁移那会儿字典里没有这几味），照原样套用
     * 就是按 0 元开方：收费少收、还不报错。西药按字典补价与规格，中药按饮片口径补价
     * （lib/herb.php：供应商报价→字典兜底），查不到价的进 unpriced 让页面点名；
     * 外治是手法项目不挂字典，跳过。中药原先靠前端 sessionStorage 里存的价格源取价，
     * 换台机器或清了缓存就整方按 0 元套用——取价不该依赖浏览器里存的那点状态。 */
    $priced = 0; $unpriced = [];
    $findById = $pdo->prepare('SELECT id, spec, price FROM drug_dict WHERE id=?');
    $findByName = $pdo->prepare('SELECT id, spec, price FROM drug_dict WHERE name=? ORDER BY id LIMIT 1');
    foreach ($t['rx_items'] as &$it) {
        $ty = (string)($it['type'] ?? 'western');
        if ($ty === 'external') continue;
        if ($ty === 'chinese') {
            $nm = (string)($it['name'] ?? '');
            $lk = herb_price_lookup($pdo, $nm, '');
            if ($lk['price'] > 0) {
                $it['price'] = $lk['price'];
                $it['price_src'] = $lk['src'];
                if ($lk['norm']) $it['price_name'] = $lk['matched'];
                $priced++;
            } else {
                $unpriced[] = $nm;
            }
            if (empty($it['drug_id'])) { $a = herb_archive_get($pdo, $nm); if ($a) $it['drug_id'] = (int)$a['id']; }
            continue;
        }
        $d = null;
        if (!empty($it['drug_id'])) { $findById->execute([(int)$it['drug_id']]); $d = $findById->fetch() ?: null; }
        if (!$d && (string)($it['name'] ?? '') !== '') { $findByName->execute([(string)$it['name']]); $d = $findByName->fetch() ?: null; }
        if ($d) {
            $it['drug_id'] = (int)$d['id'];
            if ((string)$d['spec'] !== '') $it['spec'] = (string)$d['spec'];
            $it['price'] = (float)$d['price'];
            /* 字典里标价 0 = 未定价（补档时还不知道价），也算进 unpriced：否则「在字典里」就等于
             * 「已定价」，0 元会被当成正常价格悄悄收下去。 */
            if ((float)$d['price'] > 0) $priced++;
            else $unpriced[] = (string)($it['name'] ?? '');
        } else {
            $unpriced[] = (string)($it['name'] ?? '');
        }
    }
    unset($it);
    ok(['template' => $t, 'repriced' => $priced, 'unpriced' => array_values(array_unique($unpriced))]);
}

/* 存模板：优先用前端传来的当前表单值（含未保存的编辑），缺项回落到该就诊已存病历 */
case 'tpl_save': {
    $uid = (int)($_SESSION['uid'] ?? 1);
    require_perm('tpl_manage');
    $id = (int)($_POST['id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') fail('模板名必填');
    $name = mb_substr($name, 0, 80);
    $cat = mb_substr(trim((string)($_POST['category'] ?? '')), 0, 40);
    $vid = (int)($_POST['visit_id'] ?? 0);
    $g = fn(string $k) => (string)($_POST[$k] ?? '');

    $rec = ['chief_complaint' => $g('chief_complaint'), 'present_illness' => $g('present_illness'),
        'physical_exam' => $g('physical_exam'), 'diagnosis' => $g('diagnosis'), 'notes' => $g('notes')];
    $insRaw = $g('inspection');
    $rxRaw = $g('rx_items');
    $auxRaw = $g('aux');
    $trtRaw = $g('treatments');
    /* 缺项回落：该就诊已存病历/处方（医生没改的字段直接用库里的） */
    if ($vid > 0) {
        $st = $pdo->prepare('SELECT chief_complaint, present_illness, physical_exam, diagnosis, notes, inspection FROM opd_records WHERE visit_id=?');
        $st->execute([$vid]);
        $r0 = clinical_dec_row($st->fetch() ?: []); /* 密文入库，兜底取值前先解密 */
        foreach ($rec as $k => $v) if ($v === '' && isset($r0[$k])) $rec[$k] = (string)$r0[$k];
        if ($insRaw === '' && isset($r0['inspection'])) $insRaw = (string)$r0['inspection'];
        if ($rxRaw === '') {
            $st = $pdo->prepare('SELECT type, items, doses FROM prescriptions WHERE visit_id=? ORDER BY id');
            $st->execute([$vid]);
            $all = [];
            foreach ($st->fetchAll() as $r) {
                $doses = (int)($r['doses'] ?? 1);
                foreach ((json_decode((string)$r['items'], true) ?: []) as $it) {
                    $it['type'] = $r['type'];
                    if ($r['type'] === 'chinese') $it['doses'] = $doses;
                    $all[] = $it;
                }
            }
            $rxRaw = json_encode($all, JSON_UNESCAPED_UNICODE);
        }
    }
    if (!is_array(json_decode($rxRaw === '' ? '[]' : $rxRaw, true))) fail('rx_items 需为 JSON 数组');
    $insJson = json_encode(json_decode($insRaw === '' ? '{}' : $insRaw, true) ?: new stdClass(), JSON_UNESCAPED_UNICODE);

    if ($id > 0) {
        $st = $pdo->prepare('SELECT id FROM opd_templates WHERE id=? AND doctor_id=?');
        $st->execute([$id, $uid]);
        if (!$st->fetchColumn()) fail('模板不存在', 404);
        $pdo->prepare('UPDATE opd_templates SET name=?, category=?, chief_complaint=?, present_illness=?, physical_exam=?, inspection=?, diagnosis=?, notes=?, rx_items=?, aux=?, treatments=? WHERE id=?')
            ->execute([$name, $cat, $rec['chief_complaint'], $rec['present_illness'], $rec['physical_exam'], $insJson,
                $rec['diagnosis'], $rec['notes'], $rxRaw, $auxRaw === '' ? '[]' : $auxRaw, $trtRaw === '' ? '[]' : $trtRaw, $id]);
        ok(['id' => $id, 'updated' => true]);
    }
    $pdo->prepare('INSERT INTO opd_templates (doctor_id, name, category, chief_complaint, present_illness, physical_exam, inspection, diagnosis, notes, rx_items, aux, treatments) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$uid, $name, $cat, $rec['chief_complaint'], $rec['present_illness'], $rec['physical_exam'], $insJson,
            $rec['diagnosis'], $rec['notes'], $rxRaw, $auxRaw === '' ? '[]' : $auxRaw, $trtRaw === '' ? '[]' : $trtRaw]);
    $newId = (int)$pdo->lastInsertId();
    audit_write('tpl_save', 'template', (string)$newId, ['summary' => '新建模板「' . $name . '」']);
    ok(['id' => $newId, 'created' => true]);
}

case 'tpl_del': {
    $uid = (int)($_SESSION['uid'] ?? 1);
    require_perm('tpl_manage');
    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('DELETE FROM opd_templates WHERE id=? AND doctor_id=?');
    $st->execute([$id, $uid]);
    if (!$st->rowCount()) fail('模板不存在', 404);
    audit_write('tpl_del', 'template', (string)$id, ['summary' => '删除模板 #' . $id]);
    ok(['id' => $id, 'deleted' => true]);
}

/* 复用上次处方：取该患者最近一次（非本次）有处方的就诊，返回按类型分组的内容供一键填入 */
case 'rx_last': {
    $pid = (int)($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
    $exclude = (int)($_GET['exclude_visit_id'] ?? $_POST['exclude_visit_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者');
    $w = 'v.patient_id=?';
    $args = [$pid];
    if ($exclude > 0) { $w .= ' AND v.id<>?'; $args[] = $exclude; }
    $sql = "SELECT v.id, v.registered_at FROM visits v
        WHERE $w AND EXISTS (SELECT 1 FROM prescriptions p WHERE p.visit_id=v.id)
        ORDER BY v.id DESC LIMIT 1";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $v = $st->fetch();
    if (!$v) ok(['visit_id' => 0, 'groups' => [], 'total' => 0]);
    $st = $pdo->prepare('SELECT type, items, doses, total FROM prescriptions WHERE visit_id=? ORDER BY id');
    $st->execute([(int)$v['id']]);
    $groups = [];
    foreach ($st->fetchAll() as $r) {
        $groups[$r['type']] = ['items' => json_decode((string)$r['items'], true) ?: [], 'doses' => (int)($r['doses'] ?? 1)];
    }
    ok(['visit_id' => (int)$v['id'], 'registered_at' => $v['registered_at'], 'groups' => $groups]);
}

/* 结束接诊 */
case 'finish_visit': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    $pdo->prepare("UPDATE visits SET status='done', finished_at=NOW() WHERE id=?")->execute([$vid]);
    /* 联动：该患者预约同步标记完成，避免预约横幅残留「就诊中」。逻辑在 lib/appt.php 的
     * visit_done_sync_appts()——补完成（visit_close_stale）必须走同一条，否则两处各写一份
     * 必然漂移，补完成那条会漏掉预约、造出新的「就诊已诊、预约还挂在就诊中」。 */
    visit_done_sync_appts($pdo, $vid);
    $vi = $pdo->prepare('SELECT patient_id, clinic_id, total_fee FROM visits WHERE id=?'); $vi->execute([$vid]); $v = $vi->fetch() ?: [];
    webhook_emit_safe($pdo, 'visit.finished', ['visit_id' => $vid, 'patient_id' => (int)($v['patient_id'] ?? 0),
        'clinic_id' => (int)($v['clinic_id'] ?? 0), 'total_fee' => (float)($v['total_fee'] ?? 0)]);
    ok(['visit_id' => $vid, 'status' => 'done']);
}

/* ============ 收费结算：预览 / 建单 / 收款 / 退费 / 作废 / 查询 / 日结 ============ */
/* 收费预览：按就诊当前处方、检查、治疗生成应收明细（不落库，供收费台展示） */
case 'charge_preview': {
    $vid = (int)($_POST['visit_id'] ?? $_GET['visit_id'] ?? 0);
    check_visit($vid);
    $b = charge_build_items($vid);
    $st = $pdo->prepare('SELECT id, order_no, status, total, paid, change_amt, pay_method, paid_at, refund_at, refund_reason FROM charge_orders WHERE visit_id=? ORDER BY id DESC LIMIT 1');
    $st->execute([$vid]);
    $order = $st->fetch() ?: null;
    $st = $pdo->prepare('SELECT p.name, p.gender, p.age, p.phone, p.archive_no, v.registered_at, v.status AS visit_status, v.pay_status
                         FROM visits v JOIN patients p ON p.id=v.patient_id WHERE v.id=?');
    $st->execute([$vid]);
    ok(['visit_id' => $vid, 'patient' => $st->fetch() ?: [], 'items' => $b['items'], 'total' => $b['total'], 'order' => $order]);
}

/* 建待收费单：同一就诊存在待收费单则按当前处方重算覆盖（幂等），已收款则拒绝 */
case 'charge_create': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    $pdo->beginTransaction();
    $abort = function (string $m, int $code = 400) use ($pdo) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fail($m, $code);
    };
    $st = $pdo->prepare('SELECT * FROM charge_orders WHERE visit_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $st->execute([$vid]);
    $o = $st->fetch();
    if ($o && $o['status'] === 'paid') $abort('该就诊已收款（单号 ' . $o['order_no'] . '），如需改动请先退费');
    $b = charge_build_items($vid);
    if (!$b['items']) $abort('该就诊没有可收费项目（无挂号费、无处方、无检查治疗）');
    $ins = $pdo->prepare('INSERT INTO charge_items (order_id, kind, ref_id, name, spec, qty, unit_price, amount) VALUES (?,?,?,?,?,?,?,?)');
    if ($o && $o['status'] === 'pending') {
        $pdo->prepare('DELETE FROM charge_items WHERE order_id=?')->execute([$o['id']]);
        $pdo->prepare('UPDATE charge_orders SET total=? WHERE id=?')->execute([$b['total'], $o['id']]);
        foreach ($b['items'] as $it) $ins->execute([$o['id'], $it['kind'], $it['ref_id'], $it['name'], $it['spec'], $it['qty'], $it['unit_price'], $it['amount']]);
        $pdo->commit();
        ok(['order_id' => (int)$o['id'], 'order_no' => $o['order_no'], 'total' => $b['total'], 'created' => false]);
    }
    $st = $pdo->prepare('SELECT patient_id FROM visits WHERE id=?');
    $st->execute([$vid]);
    $no = charge_order_no();
    $pdo->prepare('INSERT INTO charge_orders (order_no, visit_id, patient_id, total, status, operator) VALUES (?,?,?,?,?,?)')
        ->execute([$no, $vid, (int)$st->fetchColumn(), $b['total'], 'pending', charge_operator()]);
    $oid = (int)$pdo->lastInsertId();
    foreach ($b['items'] as $it) $ins->execute([$oid, $it['kind'], $it['ref_id'], $it['name'], $it['spec'], $it['qty'], $it['unit_price'], $it['amount']]);
    $pdo->commit();
    ok(['order_id' => $oid, 'order_no' => $no, 'total' => $b['total'], 'created' => true]);
}

/* 收款：行锁防重复收款，实收不足直接拒绝，找零服务端计算 */
case 'charge_pay': {
    $oid = (int)($_POST['order_id'] ?? 0);
    require_perm('charge_pay');
    $method = (string)($_POST['pay_method'] ?? '');
    $paidIn = round((float)($_POST['paid'] ?? 0), 2);
    $allowed = pay_methods(); /* 同上：口径单点 */
    if (!isset($allowed[$method])) fail('支付方式非法');
    $pdo->beginTransaction();
    $abort = function (string $m, int $code = 400) use ($pdo) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fail($m, $code);
    };
    $st = $pdo->prepare('SELECT * FROM charge_orders WHERE id=? FOR UPDATE');
    $st->execute([$oid]);
    $o = $st->fetch();
    if (!$o) $abort('收费单不存在', 404);
    if ($o['status'] !== 'pending') $abort('单据当前状态为「' . $o['status'] . '」，不能收款');
    $total = round((float)$o['total'], 2);
    if ($total <= 0) $abort('应收金额为 0，无需收款');
    if ($paidIn < $total) $abort('实收 ' . $paidIn . ' 少于应收 ' . $total);
    $change = round($paidIn - $total, 2);
    $pdo->prepare('UPDATE charge_orders SET status=?, paid=?, change_amt=?, pay_method=?, operator=?, paid_at=NOW() WHERE id=?')
        ->execute(['paid', $paidIn, $change, $method, charge_operator(), $oid]);
    $pdo->prepare("UPDATE visits SET pay_status='paid' WHERE id=?")->execute([(int)$o['visit_id']]);
    $pdo->commit();
    audit_write('charge_pay', 'charge_order', (string)$oid, ['visit_id' => (int)$o['visit_id'], 'patient_id' => (int)$o['patient_id'],
        'summary' => '收款 ' . $o['order_no'] . ' 应收 ¥' . $total . ' 实收 ¥' . $paidIn . '（' . ($allowed[$method] ?? $method) . '）']);
    webhook_emit_safe($pdo, 'charge.paid', ['order_id' => $oid, 'order_no' => $o['order_no'], 'visit_id' => (int)$o['visit_id'],
        'patient_id' => (int)$o['patient_id'], 'total' => $total, 'paid' => $paidIn, 'pay_method' => $method]);
    ok(['order_id' => $oid, 'order_no' => $o['order_no'], 'total' => $total, 'paid' => $paidIn,
        'change' => $change, 'pay_method' => $method, 'pay_method_cn' => $allowed[$method], 'paid_at' => date('Y-m-d H:i:s')]);
}

/* 退费：仅整单全额退（不做部分退），须已收款 */
case 'charge_refund': {
    $oid = (int)($_POST['order_id'] ?? 0);
    require_perm('charge_refund');
    $reason = trim((string)($_POST['reason'] ?? ''));
    $pdo->beginTransaction();
    $abort = function (string $m, int $code = 400) use ($pdo) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fail($m, $code);
    };
    $st = $pdo->prepare('SELECT * FROM charge_orders WHERE id=? FOR UPDATE');
    $st->execute([$oid]);
    $o = $st->fetch();
    if (!$o) $abort('收费单不存在', 404);
    if ($o['status'] !== 'paid') $abort('仅已收款单据可退费，当前状态「' . $o['status'] . '」');
    $pdo->prepare("UPDATE charge_orders SET status='refunded', refund_at=NOW(), refund_reason=? WHERE id=?")
        ->execute([mb_substr($reason, 0, 200), $oid]);
    $pdo->prepare("UPDATE visits SET pay_status='refunded' WHERE id=?")->execute([(int)$o['visit_id']]);
    $pdo->commit();
    audit_write('charge_refund', 'charge_order', (string)$oid, ['visit_id' => (int)$o['visit_id'], 'patient_id' => (int)$o['patient_id'],
        'summary' => '整单退费 ' . $o['order_no'] . ' ¥' . round((float)$o['total'], 2) . ($reason !== '' ? '，原因：' . $reason : '')]);
    webhook_emit_safe($pdo, 'charge.refunded', ['order_id' => $oid, 'order_no' => $o['order_no'], 'visit_id' => (int)$o['visit_id'],
        'amount' => round((float)$o['total'], 2), 'reason' => $reason]);
    ok(['order_id' => $oid, 'order_no' => $o['order_no'], 'refund_amount' => round((float)$o['total'], 2), 'reason' => $reason]);
}

/* 作废：仅未收款单可作废，作废后该就诊可重新建单 */
case 'charge_void': {
    $oid = (int)($_POST['order_id'] ?? 0);
    require_perm('charge_void');
    $st = $pdo->prepare('SELECT * FROM charge_orders WHERE id=?');
    $st->execute([$oid]);
    $o = $st->fetch();
    if (!$o) fail('收费单不存在', 404);
    if ($o['status'] !== 'pending') fail('仅待收费单据可作废，当前「' . $o['status'] . '」');
    $pdo->prepare("UPDATE charge_orders SET status='void' WHERE id=?")->execute([$oid]);
    audit_write('charge_void', 'charge_order', (string)$oid, ['visit_id' => (int)$o['visit_id'], 'patient_id' => (int)$o['patient_id'],
        'summary' => '作废待收费单 ' . $o['order_no']]);
    ok(['order_id' => $oid, 'order_no' => $o['order_no'], 'status' => 'void']);
}

/* 收费单详情（含明细） */
case 'charge_get': {
    $oid = (int)($_GET['order_id'] ?? $_POST['order_id'] ?? 0);
    $st = $pdo->prepare('SELECT o.*, p.name, p.gender, p.age, p.phone, p.archive_no, v.registered_at, v.finished_at
        FROM charge_orders o JOIN patients p ON p.id=o.patient_id LEFT JOIN visits v ON v.id=o.visit_id WHERE o.id=?');
    $st->execute([$oid]);
    $o = $st->fetch();
    if (!$o) fail('收费单不存在', 404);
    $st = $pdo->prepare('SELECT * FROM charge_items WHERE order_id=? ORDER BY id');
    $st->execute([$oid]);
    ok(['order' => $o, 'items' => $st->fetchAll()]);
}

/* 收费队列：某日已接诊（就诊中/已完诊）的就诊，带收费状态与应收金额，供收费台左栏 */
case 'charge_queue': {
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    $st = $pdo->prepare("SELECT v.id, v.status, v.pay_status, v.reg_fee, v.total_fee, v.registered_at, v.finished_at,
            p.name, p.gender, p.age, p.phone, p.archive_no, p.py_abbr,
            (SELECT o.id FROM charge_orders o WHERE o.visit_id=v.id ORDER BY o.id DESC LIMIT 1) last_order_id,
            (SELECT o.status FROM charge_orders o WHERE o.visit_id=v.id ORDER BY o.id DESC LIMIT 1) last_order_status
        FROM visits v JOIN patients p ON p.id=v.patient_id
        WHERE DATE(v.registered_at)=? AND v.status IN ('in_visit','done')
        ORDER BY v.id DESC LIMIT 200");
    $st->execute([$date]);
    $rows = $st->fetchAll();
    $cnt = ['unpaid' => 0, 'paid' => 0, 'refunded' => 0];
    $amt = ['unpaid' => 0.0, 'paid' => 0.0, 'refunded' => 0.0];
    foreach ($rows as $r) {
        $k = $r['pay_status'] ?: 'unpaid';
        $cnt[$k]++;
        $amt[$k] += (float)$r['total_fee'];
    }
    ok(['date' => $date, 'rows' => $rows, 'cnt' => $cnt,
        'amt' => ['unpaid' => round($amt['unpaid'], 2), 'paid' => round($amt['paid'], 2), 'refunded' => round($amt['refunded'], 2)]]);
}

/* 收费单列表：按建单日 + 状态 + 关键词 */
case 'charge_list': {
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    $status = (string)($_GET['status'] ?? '');
    $kw = trim((string)($_GET['kw'] ?? ''));
    $limit = min(200, max(1, (int)($_GET['limit'] ?? 100)));
    $w = 'DATE(o.created_at)=?';
    $args = [$date];
    if ($status !== '' && in_array($status, ['pending', 'paid', 'refunded', 'void'], true)) { $w .= ' AND o.status=?'; $args[] = $status; }
    if ($kw !== '') { $w .= ' AND (o.order_no LIKE ?';
        $like = '%' . $kw . '%'; $args[] = $like;
        /* 姓名加密后 LIKE 一条都命中不了，改走子串盲索引（口径见 lib/name.php） */
        $nids = name_search_ids($pdo, $kw);
        if ($nids) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($nids), '?')) . ')'; array_push($args, ...$nids); }
        $kwi = phone_search_ids($pdo, $kw);
        if ($kwi) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($kwi), '?')) . ')'; array_push($args, ...$kwi); }
        $w .= ')'; }
    $sql = "SELECT o.id, o.order_no, o.visit_id, o.patient_id, o.total, o.status, o.pay_method, o.paid_at, o.created_at,
                   p.name, p.gender, p.age, p.phone
            FROM charge_orders o JOIN patients p ON p.id=o.patient_id WHERE $w ORDER BY o.id DESC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll();
    $sum = ['pending' => 0.0, 'paid' => 0.0, 'refunded' => 0.0, 'void' => 0.0];
    foreach ($rows as $r) $sum[$r['status']] = round($sum[$r['status']] + (float)$r['total'], 2);
    ok(['date' => $date, 'rows' => $rows, 'sum' => $sum]);
}

/* 日结汇总（不关账，只看数） */
case 'cashier_day': {
    $day = trim((string)($_GET['date'] ?? $_POST['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) fail('日期格式错误');
    $s = cashier_summary($day);
    $st = $pdo->prepare('SELECT * FROM cashier_days WHERE day=?');
    $st->execute([$day]);
    ok($s + ['date' => $day, 'closed' => $st->fetch() ?: null]);
}

/* 关账：写入日结台账，重复关账覆盖当日数字（补收款后可重关），closed_at 每次刷新 */
case 'cashier_close': {
    $day = trim((string)($_POST['date'] ?? date('Y-m-d')));
    require_perm('cashier_close');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) fail('日期格式错误');
    $s = cashier_summary($day);
    $pdo->prepare('INSERT INTO cashier_days (day, orders_cnt, amount, refund_cnt, refund_amount, by_method, operator, closed_at)
        VALUES (?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE orders_cnt=VALUES(orders_cnt), amount=VALUES(amount), refund_cnt=VALUES(refund_cnt),
        refund_amount=VALUES(refund_amount), by_method=VALUES(by_method), operator=VALUES(operator), closed_at=NOW()')
        ->execute([$day, $s['orders_cnt'], $s['amount'], $s['refund_cnt'], $s['refund_amount'],
                   json_encode($s['by_method'], JSON_UNESCAPED_UNICODE), charge_operator()]);
    audit_write('cashier_close', 'day', $day, ['summary' => '日结关账 ' . $day . ' 收款 ¥' . $s['amount'] . ' / 退费 ¥' . $s['refund_amount']]);
    ok($s + ['date' => $day, 'closed_at' => date('Y-m-d H:i:s')]);
}

/* ============ 药品库存台账：列表 / 维护 / 入库 / 出库 / 盘点 / 批次 / 流水 / 预警 ============ */
case 'stock_list': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    $onlyAlert = !empty($_GET['alert']);
    $onlyUnpriced = !empty($_GET['unpriced']);
    $limit = min(300, max(1, (int)($_GET['limit'] ?? 200)));
    $w = '1=1';
    $args = [];
    if ($kw !== '') {
        $w .= ' AND (d.name LIKE ? OR d.spec LIKE ? OR d.manufacturer LIKE ?)';
        $like = '%' . $kw . '%';
        array_push($args, $like, $like, $like);
    }
    $sql = "SELECT d.id, d.name, d.spec, d.manufacturer, d.type, d.unit, d.price, d.stock, d.min_stock,
        (SELECT COUNT(*) FROM stock_batches b WHERE b.drug_id=d.id AND b.remain>0) batch_cnt,
        (SELECT MIN(b.expire_date) FROM stock_batches b WHERE b.drug_id=d.id AND b.remain>0) near_expire,
        ROUND(COALESCE((SELECT SUM(b.remain) FROM stock_batches b WHERE b.drug_id=d.id AND b.remain>0
            AND (b.expire_date IS NULL OR b.expire_date>=CURDATE())),0),2) avail,
        ROUND(COALESCE((SELECT SUM(b.remain) FROM stock_batches b WHERE b.drug_id=d.id AND b.remain>0
            AND b.expire_date IS NOT NULL AND b.expire_date<CURDATE()),0),2) expired_qty
        FROM drug_dict d WHERE $w ORDER BY d.name";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        /* 预警按批次可发量判，不按总账 stock 判——扣减扣的是批次，判据必须与扣减同一本账。
         * 总账与批次不一致时按总账判会把「总账 0、实物 300」报成缺货（线上柴胡/香附/益母草），
         * 药房照着缺货告警去进货，其实药柜里还有。总账 stock 仍照原样返回，页面两栏并排显示。 */
        $forAlert = $r;
        $forAlert['stock'] = $r['avail'];
        $r['alerts'] = stock_alert_of($forAlert);
        if ((float)$r['expired_qty'] > 0 && !in_array('已过期', $r['alerts'], true)) $r['alerts'][] = '已过期';
        /* 未定价单列，不塞进 alerts：预警是「库存/效期」口径，未定价是「价格」口径，
         * 混在一起会让「只看预警」把一堆没定价但库存充足的药全捞出来，预警就不像预警了。
         * 这条对应模板取价那条的收尾——医生端只提示「哪几味没定价」，这里给的是能处置的清单。 */
        $r['unpriced'] = ((float)$r['price'] <= 0);
    }
    unset($r);
    /* 预警计数按全部匹配药品统计，不受 limit 影响 */
    $cnt = ['total' => count($rows), 'low' => 0, 'out' => 0, 'near' => 0, 'expired' => 0, 'unpriced' => 0];
    foreach ($rows as $r) {
        if ($r['unpriced']) $cnt['unpriced']++;
        foreach ($r['alerts'] as $a) {
            if ($a === '缺货') $cnt['out']++;
            elseif ($a === '低库存') $cnt['low']++;
            elseif ($a === '已过期') $cnt['expired']++;
            elseif (strpos($a, '近效期') === 0) $cnt['near']++;
        }
    }
    if ($onlyAlert) $rows = array_values(array_filter($rows, fn($x) => !empty($x['alerts'])));
    if ($onlyUnpriced) $rows = array_values(array_filter($rows, fn($x) => !empty($x['unpriced'])));
    $rows = array_slice($rows, 0, $limit);
    ok(['rows' => $rows, 'cnt' => $cnt]);
}

/* 库存勾稽自检：库存是「只能由流水驱动」的设计，但没有自检就证明不了它没被绕过。
 * 三类分开查，口径各自说明：
 * ① 总账勾稽：drug_dict.stock 必须等于该药流水 qty 合计（期初也是流水，所以从 0 起算）。
 *    不等 = 有人绕过 stock_op 直接改了 stock。
 * ② 流水连续性：每条流水的 before_stock 必须等于同药上一条的 after_stock。断档 = 手改库存后
 *    补了一条流水但 before 是编的。这条比 ① 更硬：它连「改完再补一条金额对得上的流水」也抓。
 * ③ 批次勾稽：含饮片。原口径把饮片排除在外，理由是「饮片期初批次与总账不同口径」——
 *    那句话本身就是缺陷的自白：口径不同意味着两本账不一致，而不一致正是发药被拒的根因。
 *    期初批次补流水后（scripts/stock_ledger_fix.php）两本账必须相等，饮片不再例外。
 * ④ 负库存/负批次：不该出现，出现就是数据坏了。
 * MySQL 5.7 没有窗口函数（LAG 是 8.0 才有），连续性用相关子查询取上一条。
 */
case 'stock_check': {
    require_perm('stock_edit');
    $out = ['ok' => true, 'ledger' => [], 'chain' => [], 'batch' => [], 'neg' => [],
        'cnt' => ['ledger' => 0, 'chain' => 0, 'batch' => 0, 'neg' => 0]];
    /* ① 总账 */
    $led = $pdo->query("SELECT d.id, d.name, d.stock, ROUND(COALESCE(m.s,0),2) move_sum
        FROM drug_dict d LEFT JOIN (SELECT drug_id, SUM(qty) s FROM stock_moves GROUP BY drug_id) m ON m.drug_id=d.id
        WHERE ROUND(d.stock,2) <> ROUND(COALESCE(m.s,0),2) ORDER BY d.id LIMIT 30")->fetchAll();
    $out['ledger'] = $led;
    $out['cnt']['ledger'] = count($led);
    /* ② 流水连续性 */
    $ch = $pdo->query("SELECT m.id, m.drug_id, d.name, m.type, m.qty, m.before_stock,
            p.after_stock AS prev_after, p.id AS prev_id
        FROM stock_moves m JOIN drug_dict d ON d.id=m.drug_id
        JOIN stock_moves p ON p.drug_id=m.drug_id AND p.id=(
            SELECT MAX(id) FROM stock_moves WHERE drug_id=m.drug_id AND id<m.id)
        WHERE ROUND(m.before_stock,2) <> ROUND(p.after_stock,2) ORDER BY m.id LIMIT 30")->fetchAll();
    $out['chain'] = $ch;
    $out['cnt']['chain'] = count($ch);
    /* ③ 批次勾稽：含饮片。原先把饮片排除在外，理由写的是「饮片期初批次与总账不同口径」——
     *    那句话本身就是缺陷的自白：口径不同意味着两本账不一致，而不一致正是发药被拒的根因
     *    （总账 0、实物 300）。现在期初批次补了流水（scripts/stock_ledger_fix.php），
     *    两本账必须相等，饮片不再例外。 */
    $bt = $pdo->query("SELECT d.id, d.name, d.type, d.stock, ROUND(COALESCE(b.s,0),2) batch_remain
        FROM drug_dict d LEFT JOIN (SELECT drug_id, SUM(remain) s FROM stock_batches GROUP BY drug_id) b ON b.drug_id=d.id
        WHERE ROUND(d.stock,2) <> ROUND(COALESCE(b.s,0),2) ORDER BY d.id LIMIT 30")->fetchAll();
    $out['batch'] = $bt;
    $out['cnt']['batch'] = count($bt);
    /* ④ 负数 */
    $neg = $pdo->query("SELECT id, name, stock FROM drug_dict WHERE stock < 0
        UNION ALL
        SELECT d.id, CONCAT(d.name,'（批次）'), b.remain FROM stock_batches b JOIN drug_dict d ON d.id=b.drug_id WHERE b.remain < 0
        LIMIT 30")->fetchAll();
    $out['neg'] = $neg;
    $out['cnt']['neg'] = count($neg);
    $out['ok'] = ($out['cnt']['ledger'] + $out['cnt']['chain'] + $out['cnt']['batch'] + $out['cnt']['neg']) === 0;
    /* 口径写进返回：页面照抄，不让人自己猜「饮片为什么不算」 */
    $out['scope'] = '① 总账=流水合计（期初也是流水）② 流水 before/after 首尾相接 ③ 批次勾稽含饮片（两本账必须相等）④ 负数不该出现';
    ok($out);
}

/* 药品主数据维护：新增/编辑名称、规格、单位、价格、低库存阈值（库存不在此改，只走流水） */
case 'stock_drug_save': {
    $id = (int)($_POST['id'] ?? 0);
    require_perm('drug_master');
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') fail('药品名称必填');
    $type = ($_POST['type'] ?? 'western') === 'chinese' ? 'chinese' : 'western';
    $spec = mb_substr(trim((string)($_POST['spec'] ?? '')), 0, 100);
    $manu = mb_substr(trim((string)($_POST['manufacturer'] ?? '')), 0, 100);
    $unit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 20);
    $price = max(0, round((float)($_POST['price'] ?? 0), 2));
    $minStock = max(0, round((float)($_POST['min_stock'] ?? 0), 2));
    if ($id > 0) {
        $st = $pdo->prepare('SELECT id FROM drug_dict WHERE id=?');
        $st->execute([$id]);
        if (!$st->fetchColumn()) fail('药品不存在', 404);
        $pdo->prepare('UPDATE drug_dict SET name=?, spec=?, manufacturer=?, type=?, unit=?, price=?, min_stock=? WHERE id=?')
            ->execute([$name, $spec, $manu, $type, $unit, $price, $minStock, $id]);
        ok(['id' => $id, 'updated' => true]);
    }
    $pdo->prepare('INSERT INTO drug_dict (name, spec, manufacturer, type, unit, price, min_stock, stock) VALUES (?,?,?,?,?,?,?,0)')
        ->execute([$name, $spec, $manu, $type, $unit, $price, $minStock]);
    ok(['id' => (int)$pdo->lastInsertId(), 'created' => true]);
}

/* 入库：建批次（含效期/进价/供应商）+ 流水，库存随之增加 */
case 'stock_in': {
    $drugId = (int)($_POST['drug_id'] ?? 0);
    require_perm('stock_edit');
    $qty = round((float)($_POST['qty'] ?? 0), 2);
    $batch = mb_substr(trim((string)($_POST['batch_no'] ?? '')), 0, 40);
    $supplier = mb_substr(trim((string)($_POST['supplier'] ?? '')), 0, 60);
    $cost = round((float)($_POST['cost_price'] ?? 0), 4);
    $exp = trim((string)($_POST['expire_date'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    if ($drugId <= 0) fail('缺少药品');
    if ($qty <= 0) fail('入库数量必须大于 0');
    if ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) fail('效期格式应为 YYYY-MM-DD');
    try {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO stock_batches (drug_id, batch_no, supplier, qty, remain, cost_price, expire_date, operator) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$drugId, $batch, $supplier, $qty, $qty, $cost, $exp ?: null, charge_operator()]);
        $bid = (int)$pdo->lastInsertId();
        $r = stock_op('in', $drugId, $qty, ['batch_id' => $bid, 'ref_type' => 'in', 'note' => $note]);
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
    audit_write('stock_in', 'drug', (string)$drugId, ['summary' => '入库 ' . $qty . '（批次 ' . ($batch !== '' ? $batch : '—') . '），结存 ' . $r['after']]);
    webhook_emit_safe($pdo, 'stock.changed', ['drug_id' => $drugId, 'op' => 'in', 'qty' => $qty, 'stock' => $r['after'], 'batch_id' => $bid]);
    ok(['batch_id' => $bid, 'drug_id' => $drugId, 'qty' => $qty, 'stock' => $r['after']]);
}

/* 出库：领用/报损/退供应商，按效期先到期先出扣批次 */
case 'stock_out': {
    $drugId = (int)($_POST['drug_id'] ?? 0);
    require_perm('stock_edit');
    $qty = round((float)($_POST['qty'] ?? 0), 2);
    $type = (string)($_POST['type'] ?? 'use');
    $note = trim((string)($_POST['note'] ?? ''));
    if (!in_array($type, ['use', 'loss', 'return_supplier'], true)) fail('出库类型非法');
    if ($drugId <= 0) fail('缺少药品');
    if ($qty <= 0) fail('出库数量必须大于 0');
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT stock, name FROM drug_dict WHERE id=?');
        $st->execute([$drugId]);
        $d = $st->fetch();
        if (!$d) throw new RuntimeException('药品不存在');
        /* 预检按批次可用量判（与扣减同一本账）：按总账判会让「药在药柜、系统说没药」的
         * 情况出库也被拦。总账与批次不一致时，能发的标准就是批次里真有的。 */
        $av = stock_batch_avail($pdo, $drugId);
        if ($av['valid'] < $qty) throw new RuntimeException('库存不足：' . $d['name'] . ' 可发 ' . $av['valid'] . '，本次需 ' . $qty
            . ($av['expired'] > 0 ? '（另有 ' . $av['expired'] . ' 已过期，不可发）' : ''));
        $taken = stock_take_batches($pdo, $drugId, $qty);
        $r = stock_op($type, $drugId, -$qty, ['batch_id' => $taken[0]['batch_id'], 'ref_type' => $type, 'note' => $note]);
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
    audit_write('stock_out', 'drug', (string)$drugId, ['summary' => '出库 ' . $qty . '（' . $type . '），结存 ' . $r['after']]);
    webhook_emit_safe($pdo, 'stock.changed', ['drug_id' => $drugId, 'op' => 'out', 'type' => $type, 'qty' => -$qty, 'stock' => $r['after']]);
    ok(['drug_id' => $drugId, 'qty' => -$qty, 'stock' => $r['after'], 'batches' => $taken]);
}

/* 盘点：按实盘数量调整总库存，差额走 adjust 流水（盘亏扣批次、盘盈建批次） */
case 'stock_adjust': {
    $drugId = (int)($_POST['drug_id'] ?? 0);
    require_perm('stock_edit');
    $actual = round((float)($_POST['qty_actual'] ?? -1), 2);
    $note = trim((string)($_POST['note'] ?? ''));
    if ($drugId <= 0) fail('缺少药品');
    if ($actual < 0) fail('盘点数量不能为负');
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT stock FROM drug_dict WHERE id=? FOR UPDATE');
        $st->execute([$drugId]);
        $cur = round((float)($st->fetchColumn() ?: 0), 2);
        $delta = round($actual - $cur, 2);
        if ($delta == 0.0) {
            $pdo->commit();
            ok(['drug_id' => $drugId, 'delta' => 0, 'stock' => $cur, 'note' => '账实一致']);
        }
        if ($delta < 0) {
            stock_take_batches($pdo, $drugId, -$delta);
        } else {
            $pdo->prepare('INSERT INTO stock_batches (drug_id, batch_no, supplier, qty, remain, cost_price, expire_date, operator) VALUES (?,?,?,?,?,?,NULL,?)')
                ->execute([$drugId, '盘盈', '盘点盈余', $delta, $delta, 0, charge_operator()]);
        }
        $r = stock_op('adjust', $drugId, $delta, ['ref_type' => 'adjust', 'note' => $note !== '' ? $note : '盘点调整']);
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
    audit_write('stock_adjust', 'drug', (string)$drugId, ['summary' => '盘点调整 差额 ' . $delta . '，' . $r['before'] . '→' . $r['after']]);
    webhook_emit_safe($pdo, 'stock.changed', ['drug_id' => $drugId, 'op' => 'adjust', 'delta' => $delta, 'stock' => $r['after']]);
    ok(['drug_id' => $drugId, 'delta' => $delta, 'before' => $r['before'], 'after' => $r['after']]);
}

/* 批次明细：按效期排序（期初批次效期空，排最前） */
case 'stock_batches': {
    $drugId = (int)($_GET['drug_id'] ?? 0);
    $st = $pdo->prepare('SELECT id, batch_no, supplier, qty, remain, cost_price, expire_date, in_at, operator FROM stock_batches
        WHERE drug_id=? ORDER BY (expire_date IS NULL) DESC, expire_date ASC, id ASC');
    $st->execute([$drugId]);
    ok(['drug_id' => $drugId, 'rows' => $st->fetchAll()]);
}

/* 出入库流水查询 */
case 'stock_moves': {
    $drugId = (int)($_GET['drug_id'] ?? 0);
    $date = trim((string)($_GET['date'] ?? ''));
    $type = (string)($_GET['type'] ?? '');
    $limit = min(300, max(1, (int)($_GET['limit'] ?? 100)));
    $w = '1=1';
    $args = [];
    if ($drugId > 0) { $w .= ' AND m.drug_id=?'; $args[] = $drugId; }
    if ($date !== '') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
        $w .= ' AND DATE(m.created_at)=?';
        $args[] = $date;
    }
    if (in_array($type, ['in', 'dispense', 'dispense_return', 'use', 'loss', 'adjust', 'return_supplier'], true)) {
        $w .= ' AND m.type=?';
        $args[] = $type;
    }
    $sql = "SELECT m.*, d.name, d.unit FROM stock_moves m JOIN drug_dict d ON d.id=m.drug_id WHERE $w ORDER BY m.id DESC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    ok(['rows' => $st->fetchAll()]);
}

/* 预警汇总：缺货 / 低库存 / 已过期 / 近效期 */
case 'stock_alerts': {
    $days = (int)($_GET['days'] ?? 90);
    if ($days < 1) $days = 90;
    $st = $pdo->query("SELECT d.id, d.name, d.spec, d.unit, d.stock, d.min_stock,
        (SELECT MIN(b.expire_date) FROM stock_batches b WHERE b.drug_id=d.id AND b.remain>0) near_expire FROM drug_dict d");
    $out = ['low' => [], 'out' => [], 'expired' => [], 'near' => []];
    foreach ($st->fetchAll() as $d) {
        /* 缺货与低库存按批次可用量判，不按总账 stock：总账与批次不一致时按总账判会把
         * 「总账 0、实物 300」的药报成缺货（线上柴胡/香附/益母草就是这样），药房看着
         * 缺货告警去进货，其实药柜里还有。另给 expired_qty，让「有药但不能发」看得见。 */
        $av = stock_batch_avail($pdo, (int)$d['id']);
        $d['avail'] = round($av['valid'], 2);
        $d['expired_qty'] = round($av['expired'], 2);
        if ($av['valid'] <= 0) { $out['out'][] = $d; }
        elseif ((float)$d['min_stock'] > 0 && $av['valid'] <= (float)$d['min_stock']) { $out['low'][] = $d; }
        /* 效期两条判据照旧跑：原先「缺货就 continue」会让一个总账为 0 的药永远不进效期清单，
         * 于是既报缺货、又看不见它其实还有一批过期药压在柜子里。 */
        $flags = stock_alert_of($d, $days);
        if (in_array('已过期', $flags, true) || $av['expired'] > 0) { $out['expired'][] = $d; }
        foreach ($flags as $x) if (strpos($x, '近效期') === 0) { $out['near'][] = $d; break; }
    }
    ok(['days' => $days, 'low' => $out['low'], 'out' => $out['out'], 'expired' => $out['expired'], 'near' => $out['near'],
        'scope' => '缺货/低库存按批次可发量（与扣减同一本账），已过期量单列；总账 stock 仍照原样返回供对账']);
}

/* ============ 发药与退药：预览 / 发药 / 退药 / 列表 / 详情 ============ */
/* 发药预览：展开应发清单、标注库存可用性、带收费状态（未收费不可发药） */
case 'dispense_preview': {
    $vid = (int)($_POST['visit_id'] ?? $_GET['visit_id'] ?? 0);
    check_visit($vid);
    $items = dispense_build($vid);
    $st = $pdo->prepare("SELECT id, order_no, status, total, paid_at FROM charge_orders WHERE visit_id=? ORDER BY id DESC LIMIT 1");
    $st->execute([$vid]);
    $charge = $st->fetch() ?: null;
    $st = $pdo->prepare("SELECT id, status, issued_at, operator FROM dispense_orders WHERE visit_id=? ORDER BY id DESC LIMIT 1");
    $st->execute([$vid]);
    $disp = $st->fetch() ?: null;
    $st = $pdo->prepare('SELECT p.name, p.gender, p.age, p.phone, p.archive_no FROM visits v JOIN patients p ON p.id=v.patient_id WHERE v.id=?');
    $st->execute([$vid]);
    ok(['visit_id' => $vid, 'patient' => $st->fetch() ?: [], 'items' => $items, 'charge' => $charge,
        'dispense' => $disp, 'paid' => ($charge && $charge['status'] === 'paid')]);
}

/* 发药：仅已收款就诊可发；逐味扣批次库存并留痕；同一就诊已发药则拒绝重复 */
case 'dispense_issue': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    require_perm('dispense');
    check_visit($vid);
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT * FROM charge_orders WHERE visit_id=? ORDER BY id DESC LIMIT 1');
        $st->execute([$vid]);
        $ch = $st->fetch();
        if (!$ch || $ch['status'] !== 'paid') throw new RuntimeException('该就诊尚未收费，不能发药（先收款再发药）');
        $st = $pdo->prepare("SELECT id FROM dispense_orders WHERE visit_id=? AND status='issued'");
        $st->execute([$vid]);
        if ($st->fetchColumn()) throw new RuntimeException('该就诊已发过药，如需调整请先退药');
        $items = dispense_build($vid);
        if (!$items) throw new RuntimeException('该就诊没有处方药品');
        foreach ($items as $it) {
            if (!$it['matched']) throw new RuntimeException('药品字典缺「' . $it['name'] . '」，请先建档再发药');
            if (!$it['enough']) throw new RuntimeException('库存不足：「' . $it['name'] . '」可发 ' . $it['avail'] . '，需发 ' . $it['qty']
                . ((float)$it['expired'] > 0 ? '（另有 ' . $it['expired'] . ' 已过期，不可发）' : ''));
        }
        $st = $pdo->prepare('SELECT patient_id FROM visits WHERE id=?');
        $st->execute([$vid]);
        $pid = (int)$st->fetchColumn();
        $pdo->prepare('INSERT INTO dispense_orders (visit_id, patient_id, charge_order_id, status, operator, issued_at) VALUES (?,?,?,?,?,NOW())')
            ->execute([$vid, $pid, (int)$ch['id'], 'issued', charge_operator()]);
        $oid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO dispense_items (order_id, prescription_id, drug_id, name, spec, qty, unit, batch_json) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($items as $it) {
            $taken = stock_take_batches($pdo, (int)$it['drug_id'], $it['qty']);
            stock_op('dispense', $it['drug_id'], -$it['qty'], ['ref_type' => 'dispense', 'ref_id' => $oid, 'note' => '发药']);
            $ins->execute([$oid, $it['prescription_id'], $it['drug_id'], $it['name'], $it['spec'], $it['qty'], $it['unit'],
                           json_encode($taken, JSON_UNESCAPED_UNICODE)]);
        }
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
    audit_write('dispense_issue', 'dispense_order', (string)$oid, ['visit_id' => $vid,
        'summary' => '发药 ' . count($items) . ' 项']);
    webhook_emit_safe($pdo, 'dispense.done', ['order_id' => $oid, 'visit_id' => $vid, 'patient_id' => $pid,
        'items' => count($items)]);
    ok(['order_id' => $oid, 'visit_id' => $vid, 'items' => count($items), 'status' => 'issued']);
}

/* 退药：按发药时记录的批次明细回补库存，整单退 */
case 'dispense_return': {
    $oid = (int)($_POST['order_id'] ?? 0);
    require_perm('dispense');
    $reason = trim((string)($_POST['reason'] ?? ''));
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT * FROM dispense_orders WHERE id=? FOR UPDATE');
        $st->execute([$oid]);
        $o = $st->fetch();
        if (!$o) throw new RuntimeException('发药单不存在');
        if ($o['status'] !== 'issued') throw new RuntimeException('仅已发药单可退药，当前「' . $o['status'] . '」');
        $st = $pdo->prepare('SELECT * FROM dispense_items WHERE order_id=?');
        $st->execute([$oid]);
        foreach ($st->fetchAll() as $it) {
            if (!$it['drug_id']) continue;
            $qty = round((float)$it['qty'], 2);
            $taken = json_decode((string)$it['batch_json'], true);
            foreach (is_array($taken) ? $taken : [] as $b) {
                $pdo->prepare('UPDATE stock_batches SET remain = remain + ? WHERE id=?')
                    ->execute([$b['qty'], (int)$b['batch_id']]);
            }
            stock_op('dispense_return', (int)$it['drug_id'], $qty, ['ref_type' => 'dispense_return', 'ref_id' => $oid, 'note' => '退药回库']);
            $pdo->prepare('UPDATE dispense_items SET returned_qty=qty WHERE id=?')->execute([(int)$it['id']]);
        }
        $pdo->prepare("UPDATE dispense_orders SET status='returned', returned_at=NOW(), return_reason=? WHERE id=?")
            ->execute([mb_substr($reason, 0, 200), $oid]);
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
    audit_write('dispense_return', 'dispense_order', (string)$oid, ['visit_id' => (int)($o['visit_id'] ?? 0),
        'summary' => '整单退药回库' . ($reason !== '' ? '，原因：' . $reason : '')]);
    ok(['order_id' => $oid, 'status' => 'returned', 'reason' => $reason]);
}

/* 发药队列：当日已收款的就诊（待发药 / 已发药），供药房发药台左栏 */
case 'dispense_queue': {
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    $st = $pdo->prepare("SELECT v.id, v.pay_status, p.name, p.gender, p.age, p.phone, p.py_abbr,
            (SELECT o.order_no FROM charge_orders o WHERE o.visit_id=v.id AND o.status='paid' ORDER BY o.id DESC LIMIT 1) charge_no,
            (SELECT o.total FROM charge_orders o WHERE o.visit_id=v.id AND o.status='paid' ORDER BY o.id DESC LIMIT 1) charge_total,
            (SELECT d.id FROM dispense_orders d WHERE d.visit_id=v.id ORDER BY d.id DESC LIMIT 1) disp_id,
            (SELECT d.status FROM dispense_orders d WHERE d.visit_id=v.id ORDER BY d.id DESC LIMIT 1) disp_status,
            (SELECT COUNT(*) FROM prescriptions rx WHERE rx.visit_id=v.id) rx_cnt
        FROM visits v JOIN patients p ON p.id=v.patient_id
        WHERE DATE(v.registered_at)=? AND EXISTS (SELECT 1 FROM charge_orders o WHERE o.visit_id=v.id AND o.status='paid')
        ORDER BY v.id DESC LIMIT 200");
    $st->execute([$date]);
    ok(['date' => $date, 'rows' => $st->fetchAll()]);
}

/* 发药单列表 */
case 'dispense_list': {
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    $status = (string)($_GET['status'] ?? '');
    $limit = min(200, max(1, (int)($_GET['limit'] ?? 100)));
    $w = 'DATE(o.created_at)=?';
    $args = [$date];
    if (in_array($status, ['issued', 'returned'], true)) { $w .= ' AND o.status=?'; $args[] = $status; }
    $sql = "SELECT o.id, o.visit_id, o.patient_id, o.status, o.issued_at, o.returned_at, o.operator,
                   p.name, p.gender, p.age, p.phone,
                   (SELECT COUNT(*) FROM dispense_items i WHERE i.order_id=o.id) item_cnt
            FROM dispense_orders o JOIN patients p ON p.id=o.patient_id WHERE $w ORDER BY o.id DESC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    ok(['date' => $date, 'rows' => $st->fetchAll()]);
}

/* 发药单详情 */
case 'dispense_get': {
    $oid = (int)($_GET['order_id'] ?? $_POST['order_id'] ?? 0);
    $st = $pdo->prepare('SELECT o.*, p.name, p.gender, p.age, p.phone, v.registered_at
        FROM dispense_orders o JOIN patients p ON p.id=o.patient_id LEFT JOIN visits v ON v.id=o.visit_id WHERE o.id=?');
    $st->execute([$oid]);
    $o = $st->fetch();
    if (!$o) fail('发药单不存在', 404);
    $st = $pdo->prepare('SELECT * FROM dispense_items WHERE order_id=? ORDER BY id');
    $st->execute([$oid]);
    ok(['order' => $o, 'items' => $st->fetchAll()]);
}

/* ============ 代煎与快递 ============
 * 状态机/计费/发货校验的唯一来源在 lib/decoction.php，这里只做参数校验、落库与留痕。
 * 所有写动作都要 decoction_edit，且写审计——代煎是「东西离开诊所」的环节，必须可追溯。 */
case 'decoction_candidates': {
    require_perm('decoction_view');
    ok(['rows' => deco_candidates($pdo, 300), 'unit_fee' => deco_unit_fee($pdo)]);
}
case 'decoction_stats': {
    require_perm('decoction_view');
    ok(['stats' => deco_stats($pdo), 'statuses' => deco_status_map()]);
}
case 'decoction_list': {
    require_perm('decoction_view');
    $status = trim((string)($_GET['status'] ?? ''));
    $kw = trim((string)($_GET['kw'] ?? ''));
    $express = (string)($_GET['express'] ?? '');
    $limit = min(300, max(1, (int)($_GET['limit'] ?? 100)));
    $w = '1=1';
    $args = [];
    if ($status !== '' && isset(deco_status_map()[$status])) { $w .= ' AND d.status=?'; $args[] = $status; }
    if ($express === '1' || $express === '0') { $w .= ' AND d.express_required=?'; $args[] = (int)$express; }
    if ($kw !== '') {
        /* 收件人一列已加密（enc:v1: 前缀），`d.receiver LIKE ?` 会一条都不命中且不报错，
         * 故收件人这一支改在 PHP 侧按解密后的值匹配（见 lib/decoction.php deco_receiver_ids）。
         * 快递单号仍走 SQL LIKE——它不加密。 */
        $w .= ' AND (d.express_no LIKE ?';
        $like = '%' . $kw . '%';
        $args[] = $like;
        $rids = deco_receiver_ids($pdo, $kw);
        if ($rids) { $w .= ' OR d.id IN (' . implode(',', array_fill(0, count($rids), '?')) . ')'; array_push($args, ...$rids); }
        /* 姓名加密后 LIKE 一条都命中不了，改走子串盲索引（口径见 lib/name.php） */
        $nids = name_search_ids($pdo, $kw);
        if ($nids) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($nids), '?')) . ')'; array_push($args, ...$nids); }
        $kwi = phone_search_ids($pdo, $kw);
        if ($kwi) { $w .= ' OR p.id IN (' . implode(',', array_fill(0, count($kwi), '?')) . ')'; array_push($args, ...$kwi); }
        $w .= ')';
    }
    $sql = "SELECT d.id, d.visit_id, d.patient_id, d.packs, d.method, d.urgency, d.status, d.fee,
                   d.express_required, d.receiver, d.receiver_phone, d.express_co, d.express_no,
                   d.created_at, d.ready_at, d.shipped_at, d.done_at, d.created_username,
                   p.name AS patient_name, p.phone AS patient_phone,
                   (SELECT COUNT(*) FROM decoction_logs l WHERE l.order_id=d.id) AS log_cnt
            FROM decoction_orders d LEFT JOIN patients p ON p.id=d.patient_id
            WHERE {$w} ORDER BY d.id DESC LIMIT {$limit}";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    ok(['rows' => $st->fetchAll(), 'statuses' => deco_status_map(), 'unit_fee' => deco_unit_fee($pdo)]);
}
case 'decoction_get': {
    require_perm('decoction_view');
    $oid = (int)($_GET['order_id'] ?? $_POST['order_id'] ?? 0);
    $o = deco_get($pdo, $oid);
    $st = $pdo->prepare('SELECT * FROM decoction_logs WHERE order_id=? ORDER BY id');
    $st->execute([$oid]);
    $logs = $st->fetchAll();
    /* 处方明细：让药房在煎之前能看到「哪几味、多少克、有什么特殊煎法」 */
    $items = [];
    if (!empty($o['rx_id'])) {
        $st = $pdo->prepare('SELECT items, doses FROM prescriptions WHERE id=?');
        $st->execute([(int)$o['rx_id']]);
        $rx = $st->fetch() ?: [];
        $items = json_decode((string)($rx['items'] ?? ''), true) ?: [];
    }
    ok(['order' => $o, 'logs' => $logs, 'items' => $items,
        'next_statuses' => deco_next_statuses((string)$o['status']), 'statuses' => deco_status_map()]);
}
case 'decoction_save': {
    require_perm('decoction_edit');
    $vid = (int)($_POST['visit_id'] ?? 0);
    if ($vid <= 0) fail('缺少就诊ID');
    $packs = (int)($_POST['packs'] ?? 0);
    if ($packs <= 0 || $packs > 60) fail('付数需在 1-60 之间');
    $method = trim((string)($_POST['method'] ?? ''));
    $urgency = ($_POST['urgency'] ?? 'normal') === 'urgent' ? 'urgent' : 'normal';
    $express = (int)!empty($_POST['express_required']);
    /* 收件信息四列入库加密（收件人/号码/地址/备注）：快递面单上那一套，
     * 库里存明文等于多一处泄露点（见 lib/crypt.php crypt_text_cols）。
     * 这几列不参与任何 SQL 检索（代煎单按单号/就诊取），加密不影响查询。 */
    $receiver = crypt_enc(trim((string)($_POST['receiver'] ?? '')));
    $rphone = crypt_enc(trim((string)($_POST['receiver_phone'] ?? '')));
    $addr = crypt_enc(trim((string)($_POST['address'] ?? '')));
    $remark = crypt_enc(trim((string)($_POST['remark'] ?? '')));
    $unit = deco_unit_fee($pdo);
    /* 允许前端传自定义代煎费；不传则按单价×付数算，保证口径可复算 */
    $fee = isset($_POST['fee']) && $_POST['fee'] !== '' ? round((float)$_POST['fee'], 2) : deco_fee($packs, $unit);
    if ($fee < 0) fail('代煎费不能为负');

    $st = $pdo->prepare("SELECT v.id, v.patient_id, v.pay_status, rx.id AS rx_id
        FROM visits v JOIN prescriptions rx ON rx.visit_id=v.id AND rx.type='chinese'
        WHERE v.id=? AND " . rx_items_has_sql('rx.items') . " ORDER BY rx.id DESC LIMIT 1");
    $st->execute([$vid]);
    $v = $st->fetch();
    if (!$v) fail('该就诊没有饮片处方');
    if ($v['pay_status'] !== 'paid') fail('未收款，不能开代煎单');

    $u = current_user();
    $st = $pdo->prepare('SELECT * FROM decoction_orders WHERE visit_id=?');
    $st->execute([$vid]);
    $old = $st->fetch();
    if ($old && $old['status'] !== 'cancelled') {
        /* 同一就诊已有生效代煎单：不允许重复开，只能改（避免一张处方两张代煎单） */
        fail('该就诊已有代煎单（状态：' . deco_status_map()[$old['status']] . '），请直接编辑', 409);
    }
    try {
        if ($old) {
            /* 作废过的复活：沿用原单号，状态回到待煎，清空作废原因与旧快递信息 */
            $st = $pdo->prepare("UPDATE decoction_orders SET patient_id=?, rx_id=?, packs=?, method=?, urgency=?,
                fee=?, express_required=?, receiver=?, receiver_phone=?, address=?,
                status='pending', remark=?, cancel_reason='', express_co='', express_no='',
                ready_at=NULL, shipped_at=NULL, done_at=NULL, created_uid=?, created_username=?
                WHERE id=?");
            $st->execute([(int)$v['patient_id'], (int)$v['rx_id'], $packs, $method, $urgency, $fee, $express,
                $receiver, $rphone, $addr, $remark, $u['uid'], $u['username'], (int)$old['id']]);
            $oid = (int)$old['id'];
            deco_log($pdo, $oid, 'create', 'cancelled', 'pending', '作废后重开', $u['uid'], $u['username']);
        } else {
            $st = $pdo->prepare("INSERT INTO decoction_orders (visit_id, patient_id, rx_id, packs, method, urgency, status,
                fee, express_required, receiver, receiver_phone, address, remark, created_uid, created_username)
                VALUES (?,?,?,?,?,?,'pending',?,?,?,?,?,?,?,?)");
            $st->execute([$vid, (int)$v['patient_id'], (int)$v['rx_id'], $packs, $method, $urgency,
                $fee, $express, $receiver, $rphone, $addr, $remark, $u['uid'], $u['username']]);
            $oid = (int)$pdo->lastInsertId();
            deco_log($pdo, $oid, 'create', null, 'pending', '开代煎单', $u['uid'], $u['username']);
        }
    } catch (Throwable $e) {
        fail('开代煎单失败：' . mb_substr($e->getMessage(), 0, 80), 500);
    }
    audit_write('decoction_save', 'decoction', (string)$oid, [
        'visit_id' => $vid, 'patient_id' => (int)$v['patient_id'],
        'summary' => '开代煎单：' . $packs . ' 付，代煎费 ' . $fee . ' 元',
    ]);
    ok(['id' => $oid, 'fee' => $fee, 'unit_fee' => $unit]);
}
/* 修改代煎单（仅在待煎/浸泡阶段允许改付数与煎法，已下锅再改口径会与实物不符） */
case 'decoction_update': {
    require_perm('decoction_edit');
    $oid = (int)($_POST['order_id'] ?? 0);
    $o = deco_get($pdo, $oid);
    if (!in_array($o['status'], ['pending', 'soaking'], true)) fail('已进入煎制，不能再改付数/煎法');
    $packs = (int)($_POST['packs'] ?? 0);
    if ($packs <= 0 || $packs > 60) fail('付数需在 1-60 之间');
    $unit = deco_unit_fee($pdo);
    $fee = isset($_POST['fee']) && $_POST['fee'] !== '' ? round((float)$_POST['fee'], 2) : deco_fee($packs, $unit);
    $u = current_user();
    $st = $pdo->prepare('UPDATE decoction_orders SET packs=?, method=?, urgency=?, fee=?, express_required=?,
        receiver=?, receiver_phone=?, address=?, remark=? WHERE id=?');
    /* 取数层把收件信息解密后交出来（见 lib/fetch_decrypt.php），这里写回必须再加密——
       否则"改一次付数"就把收件人、号码、地址全变回明文。这是解密层与写入层的对称代价。 */
    $st->execute([$packs, trim((string)($_POST['method'] ?? $o['method'])),
        ($_POST['urgency'] ?? $o['urgency']) === 'urgent' ? 'urgent' : 'normal', $fee,
        (int)!empty($_POST['express_required']),
        crypt_enc(trim((string)($_POST['receiver'] ?? $o['receiver']))),
        crypt_enc(trim((string)($_POST['receiver_phone'] ?? $o['receiver_phone']))),
        crypt_enc(trim((string)($_POST['address'] ?? $o['address']))),
        crypt_enc(trim((string)($_POST['remark'] ?? $o['remark']))), $oid]);
    deco_log($pdo, $oid, 'edit', (string)$o['status'], (string)$o['status'],
        '修改：' . $o['packs'] . '→' . $packs . ' 付，代煎费 ' . $o['fee'] . '→' . $fee, $u['uid'], $u['username']);
    audit_write('decoction_update', 'decoction', (string)$oid, [
        'visit_id' => (int)$o['visit_id'], 'patient_id' => (int)$o['patient_id'],
        'summary' => '改代煎单：' . $packs . ' 付，代煎费 ' . $fee . ' 元',
        'before' => ['packs' => (int)$o['packs'], 'fee' => (float)$o['fee'], 'method' => $o['method']],
        'after' => ['packs' => $packs, 'fee' => $fee, 'method' => trim((string)($_POST['method'] ?? $o['method']))],
    ]);
    ok(['id' => $oid, 'fee' => $fee]);
}
case 'decoction_set_status': {
    require_perm('decoction_edit');
    $oid = (int)($_POST['order_id'] ?? 0);
    $to = trim((string)($_POST['status'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    $o = deco_get($pdo, $oid);
    $from = (string)$o['status'];
    try { deco_check_transition($from, $to); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    /* 发货是唯一「东西离开诊所」的流转，缺快递信息不允许过 */
    if ($to === 'shipped') {
        try {
            deco_check_ship($o,
                trim((string)($_POST['express_co'] ?? $o['express_co'])),
                trim((string)($_POST['express_no'] ?? $o['express_no'])),
                trim((string)($_POST['receiver'] ?? $o['receiver'])),
                trim((string)($_POST['receiver_phone'] ?? $o['receiver_phone'])),
                trim((string)($_POST['address'] ?? $o['address'])));
        } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    }
    $set = ['status=?']; $args = [$to];
    if ($to === 'ready') { $set[] = 'ready_at=NOW()'; }
    if ($to === 'shipped') {
        $set[] = 'shipped_at=NOW()';
        $set[] = 'express_co=?'; $args[] = trim((string)($_POST['express_co'] ?? $o['express_co']));
        $set[] = 'express_no=?'; $args[] = trim((string)($_POST['express_no'] ?? $o['express_no']));
        /* 发货这一跳会把收件信息落库（快递单要能复打），同样要加密写回 */
        $set[] = 'receiver=?'; $args[] = crypt_enc(trim((string)($_POST['receiver'] ?? $o['receiver'])));
        $set[] = 'receiver_phone=?'; $args[] = crypt_enc(trim((string)($_POST['receiver_phone'] ?? $o['receiver_phone'])));
        $set[] = 'address=?'; $args[] = crypt_enc(trim((string)($_POST['address'] ?? $o['address'])));
    }
    if ($to === 'done') { $set[] = 'done_at=NOW()'; }
    $args[] = $oid;
    $st = $pdo->prepare('UPDATE decoction_orders SET ' . implode(',', $set) . ' WHERE id=?');
    $st->execute($args);
    $u = current_user();
    deco_log($pdo, $oid, 'status', $from, $to, $note, $u['uid'], $u['username']);
    audit_write('decoction_status', 'decoction', (string)$oid, [
        'visit_id' => (int)$o['visit_id'], 'patient_id' => (int)$o['patient_id'],
        'summary' => '代煎流转：' . deco_status_map()[$from] . ' → ' . deco_status_map()[$to],
        'before' => ['status' => $from], 'after' => ['status' => $to],
    ]);
    ok(['id' => $oid, 'status' => $to, 'next_statuses' => deco_next_statuses($to)]);
}
case 'decoction_cancel': {
    require_perm('decoction_edit');
    $oid = (int)($_POST['order_id'] ?? 0);
    $reason = trim((string)($_POST['reason'] ?? ''));
    if ($reason === '') fail('作废必须填写原因');
    $o = deco_get($pdo, $oid);
    $from = (string)$o['status'];
    if (in_array($from, ['done', 'cancelled'], true)) fail('已完成/已作废的单不能再作废');
    if ($from === 'shipped') fail('已发货需先确认客户已收到，改为完成后再处理');
    $u = current_user();
    /* 作废原因入库加密（"患者临时改自取""地址填错"这类话里常带人名地名）；
     * 流转日志与审计仍记明文——那两处是给人看的，且不在加密清单里。 */
    $st = $pdo->prepare("UPDATE decoction_orders SET status='cancelled', cancel_reason=? WHERE id=?");
    $st->execute([crypt_enc($reason), $oid]);
    deco_log($pdo, $oid, 'cancel', $from, 'cancelled', $reason, $u['uid'], $u['username']);
    audit_write('decoction_cancel', 'decoction', (string)$oid, [
        'visit_id' => (int)$o['visit_id'], 'patient_id' => (int)$o['patient_id'],
        'summary' => '作废代煎单：' . $reason,
        'before' => ['status' => $from], 'after' => ['status' => 'cancelled'],
    ]);
    ok(['id' => $oid, 'status' => 'cancelled']);
}
case 'decoction_print': {
    require_perm('decoction_view');
    /* 代煎单打印数据：一张给煎药房（含煎法与付数），一张给客户（含取药/快递信息） */
    $oid = (int)($_GET['order_id'] ?? 0);
    $o = deco_get($pdo, $oid);
    $st = $pdo->prepare('SELECT items, doses FROM prescriptions WHERE id=?');
    $st->execute([(int)$o['rx_id']]);
    $rx = $st->fetch() ?: [];
    $items = json_decode((string)($rx['items'] ?? ''), true) ?: [];
    ok(['order' => $o, 'items' => $items, 'status_label' => deco_status_map()[$o['status']] ?? '',
        'unit_fee' => deco_unit_fee($pdo)]);
}

/* ============ 会员储值 / 积分 / 卡项 ============
 * 余额与积分是「钱」，规则全部在 lib/member.php（含行锁与账本），
 * 这里只做参数校验、调用、审计。任何写动作都不允许直接 UPDATE 余额。 */
case 'member_stats': {
    require_perm('member_view');
    ok(['stats' => member_stats($pdo), 'levels' => member_levels()]);
}
/* 会员经营分析：储值/消费逐月趋势（缺月补 0，骨架由 PHP 生成，SQL 只填有数据的月份） */
case 'member_trend': {
    require_perm('member_view');
    $n = (int)($_GET['months'] ?? $_POST['months'] ?? 12);
    ok(member_trend($pdo, $n));
}
/* 沉睡会员：有余额 + 正常状态 + 超过 N 天没消费（从未消费也算）。
 * 余额是预收款负债，这份名单回答"沉淀了多少、哪些人该打电话"。 */
case 'member_pkg_exposure': {
    require_perm('member_view');
    $n = (int)($_GET['soon_days'] ?? $_POST['soon_days'] ?? 30);
    ok(member_pkg_exposure($pdo, $n));
}
/* 会员两本账对账：卡上的余额/积分/次数 vs 流水与核销明细。只读，不写库。 */
case 'member_selfcheck': {
    require_perm('report_view');
    ok(member_selfcheck($pdo, (int)($_GET['sample'] ?? $_POST['sample'] ?? 20)));
}
/* 修复通道：只补不削，补的每一笔都走 member_adjust 写流水；dry 默认 1，真跑写审计。 */
case 'member_recon_fix': {
    require_perm('report_view');
    $dry = (string)($_POST['dry'] ?? $_GET['dry'] ?? '1') !== '0';
    $u = current_user();
    $r = member_recon_fix($pdo, $dry, (int)($_GET['limit'] ?? 0), (int)$u['uid'], (string)$u['username']);
    if (!$dry && ($r['fixed']['bal'] + $r['fixed']['pts'] + $r['fixed']['pkg'] + $r['fixed']['rec'] + $r['fixed']['cons']) > 0) {
        audit_write('member_recon_fix', 'member', '0', ['summary' => '会员对账补记：余额 ' . $r['fixed']['bal'] . ' 张卡 +' . $r['delta']['bal']
            . ' 元、积分 ' . $r['fixed']['pts'] . ' 张卡 +' . $r['delta']['pts'] . ' 分、卡项次数 ' . $r['fixed']['pkg'] . ' 单 +' . $r['delta']['pkg'] . ' 次'
            . '、累计充值 ' . $r['fixed']['rec'] . ' 张卡 +' . $r['delta']['rec'] . ' 元、累计消费 ' . $r['fixed']['cons'] . ' 张卡 +' . $r['delta']['cons'] . ' 元']);
    }
    ok($r);
}
case 'member_dormant': {
    require_perm('member_view');
    $d = (int)($_GET['days'] ?? $_POST['days'] ?? 90);
    $lim = (int)($_GET['limit'] ?? $_POST['limit'] ?? 200);
    ok(member_dormant($pdo, $d, $lim));
}
case 'member_search': {
    require_perm('member_view');
    $kw = trim((string)($_GET['kw'] ?? $_POST['kw'] ?? ''));
    ok(['rows' => member_search($pdo, $kw, 50), 'levels' => member_levels()]);
}
/* 会员台账：筛选/排序/分页。参数全从 GET 取（页面要能收藏带筛选的链接），
 * 非法值一律回退默认而不是报错——台账页刷新时带着一个拼错的参数不该整页 500。 */
case 'member_list': {
    require_perm('member_view');
    $f = ['kw' => trim((string)($_GET['kw'] ?? '')), 'level' => (string)($_GET['level'] ?? ''),
        'status' => (string)($_GET['status'] ?? ''), 'sort' => (string)($_GET['sort'] ?? ''),
        'bmin' => trim((string)($_GET['bmin'] ?? '')), 'bmax' => trim((string)($_GET['bmax'] ?? ''))];
    $page = max(1, (int)($_GET['page'] ?? 1));
    $size = (int)($_GET['size'] ?? 20);
    ok(member_list($pdo, $f, $page, $size) + ['levels' => member_levels(), 'settings' => member_settings($pdo)]);
}
/* 积分规则：改规则只影响之后的消费与兑换，已发出的积分不重算 */
case 'member_setting_save': {
    require_perm('member_edit');
    $rate = (float)($_POST['points_rate'] ?? -1);
    $value = (float)($_POST['points_value'] ?? 0);
    $u = current_user();
    $before = member_settings($pdo);
    try { $s = member_setting_save($pdo, $rate, $value); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_setting_save', 'member', 'settings', [
        'summary' => '积分规则：每消费 1 元返 ' . $s['points_rate'] . ' 分，' . $s['points_value'] . ' 分抵 1 元',
        'before' => $before, 'after' => $s,
    ]);
    ok(['settings' => $s]);
}
case 'member_remark': {    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $remark = trim((string)($_POST['remark'] ?? ''));
    $before = member_card($pdo, $pid);
    if (!$before) fail('该患者还没有会员卡');
    try { $c = member_remark($pdo, $pid, $remark); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_remark', 'member', (string)$pid, [
        'summary' => '会员备注改为：' . ($remark !== '' ? $remark : '（空）'),
        'before' => ['remark' => (string)$before['remark']], 'after' => ['remark' => (string)$c['remark']],
    ]);
    ok(['card' => $c]);
}
case 'member_get': {
    require_perm('member_view');
    $pid = (int)($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者ID');
    $card = member_card($pdo, $pid);
    $st = $pdo->prepare('SELECT id, name, phone, gender, age FROM patients WHERE id=?');
    $st->execute([$pid]);
    $p = $st->fetch() ?: [];
    $logs = $card ? member_ledger($pdo, (int)$card['id'], 200) : [];
    ok(['card' => $card, 'patient' => $p, 'logs' => $logs,
        'packages' => member_pkg_orders($pdo, $pid), 'settings' => member_settings($pdo),
        'levels' => member_levels(), 'statuses' => ['active' => '正常', 'frozen' => '冻结', 'closed' => '注销']]);
}
case 'member_open': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺少患者ID');
    $u = current_user();
    try { $card = member_open($pdo, $pid, (int)$u['uid'], (string)$u['username'], trim((string)($_POST['remark'] ?? ''))); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_open', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '开会员卡 ' . (string)($card['card_no'] ?? ''),
    ]);
    ok(['card' => $card]);
}
case 'member_recharge': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $method = trim((string)($_POST['method'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $card = member_recharge($pdo, $pid, $amount, $method, $note, (int)$u['uid'], (string)$u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_recharge', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '会员充值 ' . number_format($amount, 2) . ' 元（' . pay_method_cn($method) . '）',
        'after' => ['balance' => (float)$card['balance'], 'level' => $card['level']],
    ]);
    ok(['card' => $card]);
}
case 'member_consume': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $card = member_consume($pdo, $pid, $amount, $note, (int)$u['uid'], (string)$u['username'], trim((string)($_POST['ref'] ?? ''))); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_consume', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '储值消费 ' . number_format($amount, 2) . ' 元',
        'after' => ['balance' => (float)$card['balance'], 'points' => (int)$card['points']],
    ]);
    ok(['card' => $card]);
}
case 'member_redeem': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $points = (int)($_POST['points'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $card = member_redeem($pdo, $pid, $points, (int)$u['uid'], (string)$u['username'], $note); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_redeem', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '积分兑换 ' . $points . ' 分',
        'after' => ['balance' => (float)$card['balance'], 'points' => (int)$card['points']],
    ]);
    ok(['card' => $card]);
}
case 'member_adjust': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $pd = (int)($_POST['points_delta'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $card = member_adjust($pdo, $pid, $amount, $pd, $note, (int)$u['uid'], (string)$u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_adjust', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '会员调整：余额 ' . number_format($amount, 2) . ' 元，积分 ' . $pd . ' 分',
        'after' => ['balance' => (float)$card['balance'], 'points' => (int)$card['points']],
    ]);
    ok(['card' => $card]);
}
case 'member_status': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $to = trim((string)($_POST['status'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $card = member_set_status($pdo, $pid, $to, (int)$u['uid'], (string)$u['username'], $note); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_status', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '会员卡状态改为 ' . $to,
    ]);
    ok(['card' => $card]);
}
case 'member_pkg_list': {
    require_perm('member_view');
    ok(['rows' => member_packages($pdo, false)]);
}
case 'member_pkg_buy': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $pkgId = (int)($_POST['package_id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $o = member_pkg_buy($pdo, $pid, $pkgId, (int)$u['uid'], (string)$u['username'], $note); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_pkg_buy', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '购买卡项：' . (string)$o['name'] . ' ' . number_format((float)$o['price'], 2) . ' 元',
    ]);
    ok(['order' => $o, 'card' => member_card($pdo, $pid)]);
}
case 'member_pkg_use': {
    require_perm('member_edit');
    $oid = (int)($_POST['order_id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $o = member_pkg_use($pdo, $oid, (int)$u['uid'], (string)$u['username'], $note); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_pkg_use', 'member', (string)$o['patient_id'], [
        'patient_id' => (int)$o['patient_id'],
        'summary' => '卡项核销：' . (string)$o['name'] . ' 第 ' . (int)$o['times_used'] . '/' . (int)$o['times_total'] . ' 次',
    ]);
    ok(['order' => $o]);
}
/* 退卡退款：金额由服务端按剩余次数算，前端只负责确认。
 * 让前端算金额是常见的错源——页面上的卡项价可能已被改价，快照价只有库里有。 */
case 'member_pkg_refund': {
    require_perm('member_edit');
    $oid = (int)($_POST['order_id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $o = member_pkg_refund($pdo, $oid, (int)$u['uid'], (string)$u['username'], $note); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_pkg_refund', 'member', (string)$o['patient_id'], [
        'patient_id' => (int)$o['patient_id'],
        'summary' => '卡项退卡：' . (string)$o['name'] . '（剩余 ' . ((int)$o['times_total'] - (int)$o['times_used']) . ' 次）',
    ]);
    ok(['order' => $o, 'card' => member_card($pdo, (int)$o['patient_id'])]);
}
case 'member_pkg_extend': {
    require_perm('member_edit');
    $oid = (int)($_POST['order_id'] ?? 0);
    $days = (int)($_POST['days'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $o = member_pkg_extend($pdo, $oid, $days, (int)$u['uid'], (string)$u['username'], $note); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_pkg_extend', 'member', (string)$o['patient_id'], [
        'patient_id' => (int)$o['patient_id'],
        'summary' => '卡项延期 ' . $days . ' 天：' . (string)$o['name'] . ' 有效期至 ' . (string)$o['valid_until'],
    ]);
    ok(['order' => $o]);
}
case 'member_pkg_save': {
    require_perm('member_edit');
    $id = (int)($_POST['id'] ?? 0);
    /* 只把真正传上来的键交给库函数：这里补默认值会把"没传"变成"清空"，
     * 前端整表单提交没问题，但接口被别的调用方（脚本/批量改价）用时就会踩。 */
    $d = [];
    foreach (['name', 'price', 'items', 'times', 'valid_days', 'active'] as $k) {
        if (isset($_POST[$k])) $d[$k] = (string)$_POST[$k];
    }
    try { $pkg = member_pkg_save($pdo, $id, $d); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_pkg_save', 'member_pkg', (string)$pkg['id'], [
        'summary' => ($id > 0 ? '修改' : '新增') . '卡项：' . (string)$pkg['name'] . ' ' . number_format((float)$pkg['price'], 2) . ' 元 / ' . (int)$pkg['times'] . ' 次',
        'after' => ['name' => $pkg['name'], 'price' => $pkg['price'], 'times' => $pkg['times'], 'valid_days' => $pkg['valid_days'], 'active' => $pkg['active']],
    ]);
    ok(['pkg' => $pkg]);
}
/* 等级手工调整：不动钱不动积分，只进审计（流水是钱账，等级变化写进去会干扰复算语义） */
case 'member_level_set': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $level = trim((string)($_POST['level'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    $before = member_card($pdo, $pid);
    if (!$before) fail('该患者还没有会员卡');
    try { $c = member_level_set($pdo, $pid, $level, $note); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_level_set', 'member', (string)$pid, [
        'summary' => '会员等级调整：' . member_level_name((string)$before['level']) . ' → ' . member_level_name((string)$c['level']) . '（' . $note . '）',
        'before' => ['level' => $before['level']], 'after' => ['level' => $c['level']],
    ]);
    ok(['card' => $c]);
}
/* 挂失补卡：换卡号，不动余额/积分 */
case 'member_reissue': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $before = member_card($pdo, $pid);
    if (!$before) fail('该患者还没有会员卡');
    $u = current_user();
    try { $c = member_reissue($pdo, $pid, $note, (int)$u['uid'], (string)$u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_reissue', 'member', (string)$pid, [
        'summary' => '挂失补卡：' . (string)$before['card_no'] . ' → ' . (string)$c['card_no'],
        'before' => ['card_no' => $before['card_no']], 'after' => ['card_no' => $c['card_no']],
    ]);
    ok(['card' => $c]);
}
/* 卡项核销明细 */
case 'member_pkg_uses': {
    require_perm('member_view');
    $oid = (int)($_GET['order_id'] ?? 0);
    if ($oid <= 0) fail('缺卡项记录 id');
    ok(['rows' => member_pkg_uses($pdo, $oid)]);
}
/* 余额退款：钱从储值卡退回客户口袋，必须记支付方式（现金/微信/原路） */
case 'member_refund': {
    require_perm('member_edit');
    $pid = (int)($_POST['patient_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $method = trim((string)($_POST['method'] ?? 'cash'));
    $note = trim((string)($_POST['note'] ?? ''));
    $u = current_user();
    try { $c = member_refund_balance($pdo, $pid, $amount, $method, $note, (int)$u['uid'], (string)$u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('member_refund', 'member', (string)$pid, [
        'patient_id' => $pid, 'summary' => '余额退款 ' . number_format($amount, 2) . ' 元（' . $method . '）',
    ]);
    ok(['card' => $c]);
}
/* 流水导出：会员卡流水是钱账，导出要给财务/客户对账用。
 * 单卡导出走 card_id 精确匹配；不带 patient_id 时导出全部会员流水（近 1 年上限 2 万行）。 */
case 'member_export': {
    require_perm('member_view');
    $pid = (int)($_GET['patient_id'] ?? 0);
    $rows = [];
    if ($pid > 0) {
        $card = member_card($pdo, $pid);
        if (!$card) fail('该患者还没有会员卡');
        /* 单卡导出也要带卡号/患者/电话：只查 member_logs 会让这三列全空，
         * 财务拿到的对账单看不出是谁的账。 */
        $st = $pdo->prepare("SELECT l.*, c.card_no, p.name AS patient_name, p.phone AS patient_phone
            FROM member_logs l LEFT JOIN member_cards c ON c.id=l.card_id
            LEFT JOIN patients p ON p.id=l.patient_id
            WHERE l.card_id=? ORDER BY l.id DESC LIMIT 500");
        $st->execute([(int)$card['id']]);
        $rows = $st->fetchAll();
        csv_stream_start('member_' . $card['card_no'] . '_' . date('Ymd_His') . '.csv');
    } else {
        $st = $pdo->query("SELECT l.*, c.card_no, p.name AS patient_name, p.phone AS patient_phone
            FROM member_logs l LEFT JOIN member_cards c ON c.id=l.card_id
            LEFT JOIN patients p ON p.id=l.patient_id
            WHERE l.created_at >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR)
            ORDER BY l.id DESC LIMIT 20000");
        $rows = $st->fetchAll();
        csv_stream_start('member_all_' . date('Ymd_His') . '.csv');
    }
    csv_stream_row(['时间', '卡号', '患者', '电话', '类型', '金额变动', '积分变动', '变动后余额', '变动后积分', '支付方式', '关联单号', '操作人', '备注']);
    foreach ($rows as $r) {
        csv_stream_row([
            (string)$r['created_at'], (string)($r['card_no'] ?? ''), (string)($r['patient_name'] ?? ''), (string)($r['patient_phone'] ?? ''),
            member_kind_cn((string)$r['kind']), number_format((float)$r['amount'], 2), (int)$r['points_delta'],
            number_format((float)$r['balance_after'], 2), (int)$r['points_after'],
            (string)($r['method'] ?? ''), (string)($r['ref'] ?? ''), (string)($r['username'] ?? ''), (string)($r['note'] ?? ''),
        ]);
    }
    csv_stream_end();
}

/* ============ 理疗预约与执行单 ============
 * 预约是「占人占床」的资源排期，执行单是「次数」的账：两者口径不同，动作也分开。
 * 判定逻辑全在 lib/therapy.php（时长计算、排期冲突、次数锁行、撤销复算），这里只做参数校验与审计。 */
case 'therapy_dict': {
    require_perm('therapy_view');
    ok(['rows' => therapy_dict($pdo), 'statuses' => therapy_status_map()]);
}
/* 穴位字典：外治处方选穴用。此前「穴位或部位」是自由文本，同一条经的穴被写成几种写法，
 * 统计按穴聚合不了、处方笺也没法标准化呈现。这里只提供标准穴位知识（归经/定位/主治/手法），
 * 选穴仍允许自由填写（阿是穴、非常用部位写不进去就成了死板）。 */
case 'acupoint_list': {
    /* 只读字典，给外治处方选穴提示用：挂 therapy_view（各角色都有），
     * 不挂 opd_edit——助理/收费也要看得见穴位，不必为了看字典给病历编辑权。 */
    require_perm('therapy_view');
    $q = trim((string)($_GET['q'] ?? ''));
    $w = ''; $args = [];
    if ($q !== '') { $w = ' WHERE name LIKE ? OR code LIKE ? OR meridian LIKE ?'; $args = ["%$q%", "%$q%", "%$q%"]; }
    $st = $pdo->prepare("SELECT id, name, code, meridian, location, indication, method, is_extra FROM acupoints$w ORDER BY is_extra, meridian, id");
    $st->execute($args);
    ok(['list' => $st->fetchAll(), 'q' => $q]);
}
/* 待排期的外治处方：医生开了外治（针灸/艾灸/拔罐…）但理疗排期那边还没有对应预约，
 * 前台看不到就等于没人排。这里把近 30 天有外治处方、且按「同患者 + 就诊日期之后 + 项目名
 * 包含关系」找不到预约的条目列出来，点一条带入排期弹窗——时间与执行人由人定，脚本不猜。
 * 匹配是提示性的：项目名靠包含关系对（"针灸"对"针灸治疗"），对不上的由前台手动选项目。 */
case 'therapy_slot_suggest': {
    /* 排期建议时段：按当天该执行人（留空=全院）已排的时段找空档，给的是"起点"，不是替人定时间。
     * 只算时间冲突，不算床位/器械数量、也不算患者几点能到——这些系统不知道，所以只建议不下结论。 */
    require_perm('therapy_view');
    $date = trim((string)($_GET['date'] ?? $_POST['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    $pid = (int)($_GET['procedure_id'] ?? $_POST['procedure_id'] ?? 0);
    $th = trim((string)($_GET['therapist'] ?? $_POST['therapist'] ?? ''));
    $dur = 30;
    if ($pid > 0) {
        $st = $pdo->prepare('SELECT duration_min FROM procedure_dict WHERE id=?');
        $st->execute([$pid]);
        $d = $st->fetchColumn();
        if ($d !== false && (int)$d > 0) $dur = max(5, (int)$d);
    }
    $toMin = function (string $s): int { return ((int)substr($s, 0, 2)) * 60 + ((int)substr($s, 3, 2)); };
    $st = $pdo->prepare("SELECT appt_time, end_time, therapist, procedure_name FROM therapy_appointments
        WHERE appt_date=? AND status<>'cancelled' ORDER BY appt_time");
    $st->execute([$date]);
    $busy = [];
    foreach ($st->fetchAll() as $r) {
        if ($th !== '' && trim((string)$r['therapist']) !== $th) continue;
        $busy[] = ['time' => substr((string)$r['appt_time'], 0, 5), 'end' => substr((string)$r['end_time'], 0, 5),
            'therapist' => trim((string)$r['therapist']), 'name' => (string)$r['procedure_name']];
    }
    $slots = [];
    $OPEN = 8 * 60; $CLOSE = 20 * 60;
    for ($s = $OPEN; $s + $dur <= $CLOSE && count($slots) < 6; $s += 15) {
        $e = $s + $dur; $free = true;
        foreach ($busy as $b) {
            if ($s < $toMin($b['end']) && $toMin($b['time']) < $e) { $free = false; break; }
        }
        if ($free) $slots[] = ['time' => sprintf('%02d:%02d', intdiv($s, 60), $s % 60),
            'end' => sprintf('%02d:%02d', intdiv($e, 60), $e % 60)];
    }
    ok(['date' => $date, 'duration_min' => $dur, 'scope' => $th === '' ? '全院（不指定执行人）' : $th,
        'slots' => $slots, 'busy' => $busy,
        'note' => '按当天已排期找空档（08:00~20:00，15 分钟一档），不含床位/器械数量与患者到达时间，可自行改']);
}
case 'therapy_opd_pending': {
    require_perm('therapy_view');
    $st = $pdo->prepare("SELECT p.id AS rx_id, p.visit_id, p.items, v.patient_id, v.registered_at, pt.name AS patient_name
        FROM prescriptions p
        JOIN visits v ON v.id = p.visit_id
        JOIN patients pt ON pt.id = v.patient_id
        WHERE p.type='external' AND v.registered_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        ORDER BY v.registered_at DESC LIMIT 200");
    $st->execute();
    $procs = $pdo->query('SELECT id, name FROM procedure_dict ORDER BY id')->fetchAll();
    $hasAppt = $pdo->prepare("SELECT COUNT(*) FROM therapy_appointments
        WHERE patient_id=? AND appt_date >= DATE(?) AND appt_date <= DATE_ADD(DATE(?), INTERVAL 7 DAY)
          AND status <> 'cancelled' AND (procedure_name LIKE ? OR ? LIKE CONCAT('%', procedure_name, '%'))");
    $out = [];
    foreach ($st->fetchAll() as $r) {
        foreach (json_decode((string)$r['items'], true) ?: [] as $it) {
            $nm = trim((string)($it['name'] ?? ''));
            if ($nm === '') continue;
            $hasAppt->execute([(int)$r['patient_id'], (string)$r['registered_at'], (string)$r['registered_at'], "%$nm%", $nm]);
            if ((int)$hasAppt->fetchColumn() > 0) continue;
            $pid = 0;
            foreach ($procs as $pc) {
                if ($pc['name'] === $nm || strpos((string)$pc['name'], $nm) !== false || strpos($nm, (string)$pc['name']) !== false) { $pid = (int)$pc['id']; break; }
            }
            $out[] = [
                'visit_id' => (int)$r['visit_id'], 'patient_id' => (int)$r['patient_id'], 'patient_name' => (string)$r['patient_name'],
                'name' => $nm, 'point' => (string)($it['point'] ?? ''), 'method' => (string)($it['method'] ?? ''),
                'times' => (int)($it['times'] ?? 1), 'price' => (float)($it['price'] ?? 0),
                'visit_date' => substr((string)$r['registered_at'], 0, 10), 'procedure_id' => $pid,
            ];
        }
    }
    ok(['list' => $out, 'n' => count($out)]);
}
case 'therapy_stats': {
    require_perm('therapy_view');
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    ok(['date' => $date, 'stats' => therapy_stats($pdo, $date)]);
}
case 'therapy_appt_list': {
    require_perm('therapy_view');
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    $rows = therapy_appts_of_day($pdo, $date);
    foreach ($rows as &$r) {
        $r['status_cn'] = therapy_status_map()[$r['status']] ?? $r['status'];
        $r['next'] = therapy_appt_flow()[$r['status']] ?? [];
    }
    ok(['date' => $date, 'rows' => $rows]);
}
case 'therapy_appt_save': {
    require_perm('therapy_edit');
    $u = current_user();
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($id > 0) {
            /* 改期：先看新时段是否与别人冲突，再更新（排除自己这张单） */
            $old = therapy_appt_get($pdo, $id);
            if (in_array((string)$old['status'], therapy_appt_terminal(), true)) fail('已完成/未到店/已取消的预约不能改期');
            $procId = (int)($_POST['procedure_id'] ?? $old['procedure_id']);
            $st = $pdo->prepare('SELECT * FROM procedure_dict WHERE id=? LIMIT 1');
            $st->execute([$procId]);
            $p = $st->fetch();
            if (!$p) fail('理疗项目不存在');
            $date = trim((string)($_POST['appt_date'] ?? $old['appt_date']));
            $time = trim((string)($_POST['appt_time'] ?? $old['appt_time']));
            $dur = max(5, (int)($p['duration_min'] ?? 30));
            $end = therapy_end_time($time, $dur);
            $th = trim((string)($_POST['therapist'] ?? $old['therapist']));
            $cf = therapy_conflict($pdo, $date, $th, $time, $end, $id);
            if ($cf) fail('排期冲突：' . $th . ' 在 ' . substr($cf['appt_time'], 0, 5) . '~' . substr($cf['end_time'], 0, 5) . ' 已有「' . $cf['procedure_name'] . '」');
            $pdo->prepare('UPDATE therapy_appointments SET procedure_id=?, procedure_name=?, duration_min=?, appt_date=?, appt_time=?, end_time=?, therapist=?, note=? WHERE id=?')
                ->execute([(int)$p['id'], (string)$p['name'], $dur, $date, $time, $end, $th,
                    mb_substr(trim((string)($_POST['note'] ?? $old['note'])), 0, 255), $id]);
            $a = therapy_appt_get($pdo, $id);
            audit_write('therapy_appt_update', 'therapy_appt', (string)$id, [
                'patient_id' => (int)$a['patient_id'],
                'summary' => '理疗预约改期：' . $a['procedure_name'] . ' ' . substr($a['appt_time'], 0, 5) . '~' . substr($a['end_time'], 0, 5),
                'before' => ['date' => $old['appt_date'], 'time' => $old['appt_time'], 'therapist' => $old['therapist']],
                'after' => ['date' => $a['appt_date'], 'time' => $a['appt_time'], 'therapist' => $a['therapist']],
            ]);
        } else {
            $a = therapy_appt_save($pdo, $_POST, (int)$u['uid']);
            audit_write('therapy_appt_create', 'therapy_appt', (string)$a['id'], [
                'patient_id' => (int)$a['patient_id'],
                'summary' => '理疗预约：' . $a['procedure_name'] . ' ' . $a['appt_date'] . ' ' . substr($a['appt_time'], 0, 5) . '~' . substr($a['end_time'], 0, 5),
            ]);
        }
    } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok(['appt' => $a, 'statuses' => therapy_status_map()]);
}
case 'therapy_appt_set_status': {
    require_perm('therapy_edit');
    $id = (int)($_POST['id'] ?? 0);
    $to = trim((string)($_POST['status'] ?? ''));
    try { $a = therapy_appt_set_status($pdo, $id, $to, (int)current_user()['uid']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('therapy_appt_status', 'therapy_appt', (string)$id, [
        'patient_id' => (int)$a['patient_id'],
        'summary' => '理疗预约状态改为' . (therapy_status_map()[$to] ?? $to),
    ]);
    ok(['appt' => $a]);
}
case 'therapy_order_list': {
    require_perm('therapy_view');
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    ok(['date' => $date, 'rows' => therapy_orders_of_day($pdo, $date)]);
}
/* 执行次数对留痕的复算（第八十章）：次数是计数、留痕是凭据，绕过留痕改次数不会报错，只会让剩余次数说谎 */
case 'therapy_selfcheck': {
    require_perm('therapy_view');
    ok(therapy_selfcheck($pdo, (int)($_GET['sample'] ?? $_POST['sample'] ?? 20)));
}
/* 修复：只补不削，补的方向是把计数补到留痕净次数；留痕少的那一侧只报不动。
 * 补计数不往留痕里塞假动作（action 枚举没有 adjust），修正靠审计留痕。 */
case 'therapy_recon_fix': {
    require_perm('therapy_edit');
    $dry = (string)($_POST['dry'] ?? $_GET['dry'] ?? '1') !== '0';
    $u = current_user();
    $r = therapy_recon_fix($pdo, $dry, (int)$u['uid'], (string)$u['username']);
    if (!$dry && $r['fixed'] > 0) {
        audit_write('therapy_recon_fix', 'therapy', '0', ['summary' => '理疗执行次数补记 ' . $r['fixed'] . ' 张（补到留痕净次数 +' . $r['delta']
            . ' 次；留痕少的一侧 ' . $r['skipped'] . ' 张只报不动）']);
    }
    ok($r);
}
case 'therapy_patient_orders': {
    require_perm('therapy_view');
    $pid = (int)($_GET['patient_id'] ?? 0);
    if ($pid <= 0) fail('缺患者');
    ok(['patient_id' => $pid, 'rows' => therapy_orders_of_patient($pdo, $pid)]);
}
case 'therapy_order_get': {
    require_perm('therapy_view');
    $id = (int)($_GET['order_id'] ?? 0);
    try { $o = therapy_order_get($pdo, $id); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    $logs = therapy_order_logs($pdo, $id);
    /* 有效执行次数必须与订单 used_times 对得上，对不上就是账错了——这里直接暴露出来 */
    $valid = therapy_valid_exec_count($pdo, $id);
    $o['valid_exec'] = $valid;
    $o['ledger_ok'] = ($valid === (int)$o['used_times']);
    ok(['order' => $o, 'logs' => $logs]);
}
case 'therapy_order_create': {
    require_perm('therapy_edit');
    $u = current_user();
    try {
        $o = therapy_order_create($pdo, (int)($_POST['patient_id'] ?? 0), (int)($_POST['procedure_id'] ?? 0),
            (int)($_POST['times'] ?? 1), trim((string)($_POST['valid_until'] ?? '')),
            (float)($_POST['amount'] ?? 0), trim((string)($_POST['note'] ?? '')),
            (int)$u['uid'], (string)$u['username']);
    } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('therapy_order_create', 'therapy_order', (string)$o['id'], [
        'patient_id' => (int)$o['patient_id'],
        'summary' => '开理疗执行单：' . $o['procedure_name'] . ' ' . (int)$o['total_times'] . ' 次（' . $o['amount'] . ' 元）',
    ]);
    ok(['order' => $o]);
}
case 'therapy_execute': {
    require_perm('therapy_edit');
    $u = current_user();
    try {
        $o = therapy_execute($pdo, (int)($_POST['order_id'] ?? 0), (int)($_POST['appt_id'] ?? 0),
            trim((string)($_POST['therapist'] ?? '')), trim((string)($_POST['note'] ?? '')),
            (int)$u['uid'], (string)$u['username']);
    } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('therapy_execute', 'therapy_order', (string)$o['id'], [
        'patient_id' => (int)$o['patient_id'],
        'summary' => '理疗划扣：' . $o['procedure_name'] . ' 第 ' . (int)$o['seq'] . ' 次（已用 ' . (int)$o['used_times'] . '/' . (int)$o['total_times'] . '）',
    ]);
    ok(['order' => $o]);
}
case 'therapy_revoke': {
    require_perm('therapy_edit');
    $u = current_user();
    try { $o = therapy_revoke($pdo, (int)($_POST['order_id'] ?? 0), trim((string)($_POST['note'] ?? '')), (int)$u['uid'], (string)$u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('therapy_revoke', 'therapy_order', (string)$o['id'], [
        'patient_id' => (int)$o['patient_id'],
        'summary' => '撤销理疗划扣：第 ' . (int)$o['revoked_seq'] . ' 次（已用回到 ' . (int)$o['used_times'] . '/' . (int)$o['total_times'] . '）',
    ]);
    ok(['order' => $o]);
}
case 'therapy_void': {
    require_perm('therapy_edit');
    $u = current_user();
    try { $o = therapy_order_void($pdo, (int)($_POST['order_id'] ?? 0), trim((string)($_POST['note'] ?? '')), (int)$u['uid'], (string)$u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('therapy_void', 'therapy_order', (string)$o['id'], [
        'patient_id' => (int)$o['patient_id'],
        'summary' => '作废理疗执行单：' . $o['procedure_name'],
    ]);
    ok(['order' => $o]);
}

/* ============ 药品追溯码采集 ============
 * 采集/上报的判定全在 lib/trace.php（查重、批次上限、码与药品匹配、上报留痕）。
 * 这里是「扫进来」的入口：扫码枪是键盘设备，连扫时一次提交多枚，单枚失败不中断整批。 */
case 'trace_stats': {
    require_perm('trace_view');
    $from = trim((string)($_GET['from'] ?? date('Y-m-01')));
    $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) fail('日期格式错误');
    ok(['from' => $from, 'to' => $to, 'stats' => trace_stats($pdo, $from, $to), 'statuses' => trace_status_map()]);
}
case 'trace_list': {
    require_perm('trace_view');
    $from = trim((string)($_GET['from'] ?? date('Y-m-01')));
    $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) fail('日期格式错误');
    ok(['rows' => trace_list($pdo, $from, $to, trim((string)($_GET['status'] ?? '')), trim((string)($_GET['kw'] ?? '')))]);
}
case 'trace_recall': {
    require_perm('trace_view');
    ok(trace_recall($pdo));
}
case 'trace_collect': {
    require_perm('trace_edit');
    $u = current_user();
    $drugId = (int)($_POST['drug_id'] ?? 0);
    $batch = trim((string)($_POST['batch_no'] ?? ''));
    $source = trim((string)($_POST['source'] ?? 'manual'));
    $refType = trim((string)($_POST['ref_type'] ?? ''));
    $refId = (int)($_POST['ref_id'] ?? 0);
    $pid = (int)($_POST['patient_id'] ?? 0);
    /* 连扫：codes 可以是一枚，也可以是换行分隔的一批；大码解析在库内做 */
    $raw = trim((string)($_POST['codes'] ?? ($_GET['code'] ?? '')));
    if ($raw === '') fail('缺追溯码');
    /* 客户端有时把换行发成字面量「\n」（表格复制/脚本拼串），先还原成真换行再切分，
     * 否则两枚码会被拼成一个长串，归一化后还留着那个 n，长度校验过了但码是错的。 */
    $raw = str_replace(['\\r\\n', '\\n', '\\r'], "\n", $raw);
    $codes = preg_split('/[\r\n,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
    try {
        $r = trace_collect_bulk($pdo, $codes, $drugId, $batch, $source, $refType, $refId, $pid, (int)$u['uid'], (string)$u['username']);
    } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    if ($r['ok']) {
        trace_remember($pdo, $drugId, $batch); /* 拆零码记忆：下次不用重选药品/批次 */
        audit_write('trace_collect', 'trace', (string)$drugId, [
            'patient_id' => $pid,
            'summary' => '追溯码采集：' . count($r['ok']) . ' 枚，失败 ' . count($r['fail']) . ' 枚（' . ($batch ?: '无批次') . '）',
        ]);
    }
    /* 有成功也有失败时给 200（连扫场景不能让整批回滚），失败明细放 fail[] 里由页面展示 */
    ok(['ok_rows' => $r['ok'], 'fail' => $r['fail'], 'ok_cnt' => count($r['ok']), 'fail_cnt' => count($r['fail'])]);
}
case 'trace_report': {
    require_perm('trace_edit');
    $u = current_user();
    $ids = trim((string)($_POST['ids'] ?? ''));
    if ($ids === '') fail('没有要上报的码');
    $list = array_map('intval', preg_split('/[,\s]+/', $ids, -1, PREG_SPLIT_NO_EMPTY));
    try { $r = trace_report($pdo, $list, (int)$u['uid'], (string)$u['username'], trim((string)($_POST['note'] ?? ''))); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('trace_report', 'trace', '', [
        'summary' => '追溯码上报：' . $r['cnt'] . ' 条，成功 ' . $r['ok'] . ' 条，失败 ' . $r['fail'] . ' 条',
    ]);
    ok($r);
}

/* ============ 医保合规 ============
 * 三件事：品种对码（贯标）、结算前合规扫描（防拒付）、结算上报与日对账（防稽核）。
 * 规则与金额口径全在 lib/insurance.php：接口只做参数校验、落库、审计。 */
case 'ins_stats': {
    require_perm('ins_view');
    $from = trim((string)($_GET['from'] ?? date('Y-m-01')));
    $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) fail('日期格式错误');
    ok(['from' => $from, 'to' => $to, 'stats' => ins_stats($pdo, $from, $to),
        'statuses' => ins_status_map(), 'kinds' => ins_kind_map()]);
}
case 'ins_catalog_list': {
    require_perm('ins_view');
    ok(['rows' => ins_catalog_list($pdo, trim((string)($_GET['kind'] ?? '')), trim((string)($_GET['kw'] ?? ''))),
        'unmapped' => ins_unmapped($pdo, 100), 'kinds' => ins_kind_map()]);
}
case 'ins_catalog_save': {
    require_perm('ins_edit');
    $u = current_user();
    try {
        $r = ins_catalog_save($pdo, trim((string)($_POST['kind'] ?? 'other')), (int)($_POST['ref_id'] ?? 0),
            (string)($_POST['ins_code'] ?? ''), (string)($_POST['ins_name'] ?? ''),
            (float)($_POST['price_limit'] ?? 0), (float)($_POST['self_pay_ratio'] ?? 0),
            (int)($_POST['enabled'] ?? 1), (int)$u['uid'], (string)$u['username']);
    } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('ins_catalog_save', 'insurance', (string)$r['id'], [
        'summary' => '医保对码：' . $r['kind'] . ' #' . $r['ref_id'] . ' → ' . $r['ins_code']
            . ($r['price_limit'] > 0 ? '（限价 ' . $r['price_limit'] . '）' : '') . '，自费 ' . round((float)$r['self_pay_ratio'] * 100, 1) . '%',
    ]);
    ok(['row' => $r]);
}
case 'ins_check': {
    require_perm('ins_view');
    $oid = (int)($_GET['order_id'] ?? $_POST['order_id'] ?? 0);
    try { $r = ins_check_order($pdo, $oid); } catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    ok($r);
}
case 'ins_settle': {
    require_perm('ins_edit');
    $u = current_user();
    try { $s = ins_settle($pdo, (int)($_POST['order_id'] ?? 0), (int)$u['uid'], (string)$u['username'], trim((string)($_POST['note'] ?? ''))); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('ins_settle', 'insurance', (string)$s['id'], [
        'patient_id' => (int)$s['patient_id'],
        'summary' => '医保结算：单 ' . $s['order_no'] . '，总额 ' . $s['total'] . ' 元，医保 ' . $s['insurance_pay'] . ' 元，自费 ' . $s['self_pay'] . ' 元',
    ]);
    ok(['settlement' => $s]);
}
case 'ins_report': {
    require_perm('ins_edit');
    $u = current_user();
    try { $s = ins_report($pdo, (int)($_POST['settlement_id'] ?? 0), (int)$u['uid'], (string)$u['username']); }
    catch (InvalidArgumentException $e) { fail($e->getMessage()); }
    audit_write('ins_report', 'insurance', (string)$s['id'], [
        'patient_id' => (int)$s['patient_id'],
        'summary' => '医保上报：结算 ' . $s['settle_no'] . '（医保 ' . $s['insurance_pay'] . ' 元）',
    ]);
    ok(['settlement' => $s]);
}
case 'ins_day': {
    require_perm('ins_view');
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    ok(['date' => $date, 'rows' => ins_settlements_of_day($pdo, $date)]);
}
case 'ins_reconcile': {
    require_perm('ins_view');
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    ok(ins_reconcile($pdo, $date));
}

/* ============ 三单联动核销：当日 / 单就诊 ============ */
/* 当日核销：只返回存在差异的就诊，附汇总 */
case 'reconcile_day': {
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('日期格式错误');
    $st = $pdo->prepare("SELECT v.id FROM visits v WHERE DATE(v.registered_at)=? AND (
        EXISTS (SELECT 1 FROM prescriptions rx WHERE rx.visit_id=v.id)
        OR EXISTS (SELECT 1 FROM charge_orders o WHERE o.visit_id=v.id)
        OR EXISTS (SELECT 1 FROM dispense_orders d WHERE d.visit_id=v.id))
        ORDER BY v.id DESC");
    $st->execute([$date]);
    $rows = [];
    $cnt = ['visits' => 0, 'diff' => 0, 'paid_no_dispense' => 0, 'amount_mismatch' => 0, 'unpaid' => 0];
    foreach ($st->fetchAll() as $x) {
        $r = reconcile_of((int)$x['id']);
        if (!$r) continue;
        $cnt['visits']++;
        if (!$r['diff']) continue;
        $cnt['diff']++;
        foreach ($r['diff'] as $d) {
            if ($d === '已收费未发药') $cnt['paid_no_dispense']++;
            if (strpos($d, '金额不一致') === 0) $cnt['amount_mismatch']++;
            if ($d === '未收费') $cnt['unpaid']++;
        }
        $rows[] = $r;
    }
    ok(['date' => $date, 'rows' => $rows, 'cnt' => $cnt]);
}

/* 单就诊核销明细：三单逐项对照 */
case 'reconcile_visit': {
    $vid = (int)($_GET['visit_id'] ?? $_POST['visit_id'] ?? 0);
    check_visit($vid);
    $r = reconcile_of($vid);
    if (!$r) fail('就诊不存在', 404);
    $ci = [];
    $di = [];
    if ($r['charge']) {
        $st = $pdo->prepare('SELECT kind, name, spec, qty, unit_price, amount FROM charge_items WHERE order_id=? ORDER BY id');
        $st->execute([(int)$r['charge']['id']]);
        $ci = $st->fetchAll();
    }
    if ($r['dispense']) {
        $st = $pdo->prepare('SELECT name, spec, qty, unit, returned_qty FROM dispense_items WHERE order_id=? ORDER BY id');
        $st->execute([(int)$r['dispense']['id']]);
        $di = $st->fetchAll();
    }
    ok(['visit_id' => $vid, 'reconcile' => $r, 'charge_items' => $ci, 'dispense_items' => $di]);
}

/* 修改接诊挂号费 */
case 'set_reg_fee': {
    $vid = (int)($_POST['visit_id'] ?? 0);
    check_visit($vid);
    $fee = max(0, (float)($_POST['reg_fee'] ?? 0));
    /* 走统一入口：改挂号费必须同时重算合计。原先只 UPDATE reg_fee 一列，改价后合计停在旧值，
     * 账面出现「挂号费 200、合计 10」这种自相矛盾的行（线上 24 条就是这么来的）。 */
    $res = fee_visit_apply($pdo, $vid, $fee);
    audit_write('set_reg_fee', 'visit', (string)$vid, ['summary' => '挂号费改为 ' . $fee . '，合计 ' . $res['before'] . '→' . $res['total_fee']]);
    ok(['visit_id' => $vid, 'reg_fee' => $fee, 'total_fee' => $res['total_fee'], 'before' => $res['before']]);
}

/* 打印输出：病历 + 处方单（A4） */
/* ---------- 打印中心：收费收据（A5） ---------- */
case 'print_charge': {
    $vid = (int)($_GET['visit_id'] ?? 0);
    check_visit($vid);
    $b = print_visit_base($vid);
    $st = $pdo->prepare("SELECT id, total, paid, change_amt, pay_method, operator, paid_at, status FROM charge_orders
        WHERE visit_id=? ORDER BY id DESC LIMIT 1");
    $st->execute([$vid]);
    $o = $st->fetch();
    /* 收据明细与应收合计一律取 charge_build_items（收费单同一份），不再自己按处方另算一遍：
       原先这里只把处方行 + 挂号费加起来，检查费/治疗费没进收据，打印出来的应收合计比实际少一大截
       （实测一例：实际应收 574.20，收据合计 309.20，收费员按收据收钱就少收 265）。 */
    $bld = charge_build_items($vid);
    $rows = '';
    foreach ($bld['items'] as $i => $x) {
        $rows .= '<tr><td>' . ($i + 1) . '</td><td>' . print_esc($x['name']) . '</td><td>' . print_esc($x['spec']) .
            '</td><td style="text-align:right">' . number_format($x['amount'], 2) . '</td></tr>';
    }
    $total = $bld['total'];
    $paid = $o ? (float)$o['paid'] : 0;
    $methodCn = pay_methods(); /* 同上：口径单点 */
    $body = '<h1>收 款 收 据</h1>
<div class="sub">有医帮 · 福伦堂国医馆 ｜ 就诊号 #' . (int)$vid . ' ｜ 开单时间 ' . print_esc(date('Y-m-d H:i')) . '</div>
<div class="kv"><span>患者：' . print_esc($b['name']) . '</span><span>性别：' . print_esc($b['gender']) . '</span>
<span>年龄：' . print_esc($b['age']) . '</span><span>病历号：' . print_esc($b['archive_no'] ?: '—') . '</span>
<span>挂号时间：' . print_esc((string)$b['registered_at']) . '</span><span>就诊类型：' . print_esc($b['visit_type'] ?: '—') . '</span></div>
<h2>收费明细</h2>
<table><tr><th style="width:36px">#</th><th>项目</th><th>规格/数量</th><th style="width:90px">金额(元)</th></tr>' . ($rows ?: '<tr><td colspan="4">无收费项目</td></tr>') . '</table>
<div class="tot">应收合计：¥' . number_format($total, 2) . ($o ? '　实收：¥' . number_format($paid, 2) . '　找零：¥' . number_format((float)$o['change_amt'], 2) : '') . '</div>
<div class="kv" style="margin-top:8px"><span>支付方式：' . print_esc($o ? ($methodCn[$o['pay_method']] ?? $o['pay_method']) : '未收款') . '</span>
<span>收款人：' . print_esc($o['operator'] ?? '—') . '</span><span>收款时间：' . print_esc($o['paid_at'] ?? '—') . '</span>
<span>单据状态：' . print_esc($o['status'] ?? '—') . '</span></div>
<div class="foot">本收据由有医帮门诊系统出具，金额以系统台账为准；退费须持本收据办理。 youyibang.com</div>';
    header('Content-Type: text/html; charset=utf-8');
    echo print_shell('收款收据 #' . $vid, $body, 'size: A5; margin: 10mm;');
    exit;
}

/* ---------- 打印中心：发药单 / 用药指导 ---------- */
case 'print_dispense': {
    $vid = (int)($_GET['visit_id'] ?? 0);
    check_visit($vid);
    $b = print_visit_base($vid);
    $lines = print_rx_lines($vid);
    $rows = '';
    foreach ($lines as $i => $l) {
        $usage = $l['usage'] !== '' ? $l['usage'] : ($l['type'] === 'chinese' ? '水煎温服，日一剂分两次' : '遵医嘱');
        $freq = $l['freq'] !== '' ? $l['freq'] : ($l['type'] === 'chinese' ? '每日 1 剂' : '');
        $rows .= '<tr><td>' . ($i + 1) . '</td><td>' . print_esc($l['name'] . ($l['spec'] !== '' ? '（' . $l['spec'] . '）' : '')) .
            '</td><td>' . print_esc($l['type'] === 'chinese' ? ($l['qty'] . $l['unit'] . ' ×' . max(1, $l['doses']) . '剂') : ($l['qty'] . ' ' . $l['unit'])) .
            '</td><td>' . print_esc($usage) . '</td><td>' . print_esc($freq) . '</td></tr>';
    }
    $rec = $pdo->prepare('SELECT notes, allergy_history FROM opd_records WHERE visit_id=?');
    $rec->execute([$vid]);
    $rr = clinical_dec_row($rec->fetch() ?: []); /* 医嘱/过敏史密文入库，打印前解密 */
    $body = '<h1>发 药 单 · 用 药 指 导</h1>
<div class="sub">有医帮 · 福伦堂国医馆 ｜ 就诊号 #' . (int)$vid . ' ｜ 打印时间 ' . print_esc(date('Y-m-d H:i')) . '</div>
<div class="kv"><span>患者：' . print_esc($b['name']) . '</span><span>性别：' . print_esc($b['gender']) . '</span>
<span>年龄：' . print_esc($b['age']) . '</span><span>电话：' . print_esc($b['phone'] ?: '—') . '</span></div>
<h2>药品明细与用法</h2>
<table><tr><th style="width:36px">#</th><th>药品</th><th>数量</th><th>用法</th><th>频次</th></tr>' . ($rows ?: '<tr><td colspan="5">无处方</td></tr>') . '</table>
<h2>注意事项</h2>
<p>' . print_esc($rr['notes'] ?? '（无特别医嘱）') . '</p>
<p>过敏史：' . print_esc($rr['allergy_history'] ?? ($b['allergy'] ?: '未记录')) . '</p>
<div class="foot">服药前请核对药名与用法；出现不适请及时联系医师。本单不含金额，金额以收款收据为准。 youyibang.com</div>';
    header('Content-Type: text/html; charset=utf-8');
    echo print_shell('发药单 #' . $vid, $body);
    exit;
}

/* ---------- 打印中心：药袋标签（每袋一张，小票尺寸） ---------- */
case 'print_label': {
    $vid = (int)($_GET['visit_id'] ?? 0);
    check_visit($vid);
    $b = print_visit_base($vid);
    $lines = print_rx_lines($vid);
    $labs = '';
    foreach ($lines as $l) {
        $usage = $l['usage'] !== '' ? $l['usage'] : ($l['type'] === 'chinese' ? '水煎温服，日一剂分两次' : '遵医嘱');
        $qty = $l['type'] === 'chinese' ? ($l['qty'] . $l['unit'] . ' ×' . max(1, $l['doses']) . '剂') : ($l['qty'] . ' ' . $l['unit']);
        $labs .= '<div class="lab"><div class="nm">' . print_esc($l['name']) . '</div>
<div class="li">患者：' . print_esc($b['name']) . '　' . print_esc($b['gender']) . ' ' . print_esc($b['age']) . '　' . print_esc(date('Y-m-d')) . '</div>
<div class="li">数量：' . print_esc($qty) . '</div>
<div class="li">用法：' . print_esc($usage) . '</div>
<div class="li">频次：' . print_esc($l['freq'] !== '' ? $l['freq'] : '遵医嘱') . '</div>
<div class="li">就诊号 #' . (int)$vid . '　有医帮</div></div>';
    }
    header('Content-Type: text/html; charset=utf-8');
    echo print_shell('药袋标签 #' . $vid, ($labs ?: '<p>无处方，无标签</p>'), 'size: 90mm 50mm; margin: 4mm;');
    exit;
}

/* ---------- 打印中心：挂号条 / 排队号小票 ---------- */
case 'print_reg': {
    $vid = (int)($_GET['visit_id'] ?? 0);
    check_visit($vid);
    $b = print_visit_base($vid);
    /* 号位取该患者当日预约号（没有预约则用就诊号占位，避免打空白号）。
     * 匹配走姓名盲索引 name_h，不是 name：`$b['name']` 是解出来的明文，库里 appointments.name
     * 是密文，`WHERE name=?` 永远不命中（实测三条关联样本命中 0 条、盲索引各命中 1 条），
     * 挂号条上就会打出就诊号当号位。 */
    $st = $pdo->prepare("SELECT queue_no, time_period, doctor, status FROM appointments
        WHERE name_h=? AND visit_date=DATE(?) ORDER BY id DESC LIMIT 1");
    $st->execute([(string)$b['name_h'], $b['registered_at']]);
    $a = $st->fetch() ?: [];
    $no = $a ? (int)$a['queue_no'] : (int)$vid;
    $body = '<h1 style="font-size:20pt">' . $no . ' 号</h1>
<div class="sub">' . print_esc($b['name']) . '　' . print_esc($b['gender']) . ' ' . print_esc($b['age']) . '</div>
<div class="kv"><span>科室：中医科</span><span>医生：' . print_esc($a['doctor'] ?? '门诊') . '</span>
<span>时段：' . print_esc($a['time_period'] ?? '—') . '</span><span>挂号时间：' . print_esc((string)$b['registered_at']) . '</span></div>
<p style="font-size:9pt;margin-top:8px">请留意屏显叫号，听到播报后到诊室就诊；过号请到前台重新排队。</p>
<div class="foot">有医帮 · 福伦堂国医馆　就诊号 #' . (int)$vid . '</div>';
    header('Content-Type: text/html; charset=utf-8');
    echo print_shell('挂号条 #' . $vid, $body, 'size: 80mm 60mm; margin: 4mm;');
    exit;
}

/* ---------- 打印中心：当日可打印清单（批量打印入口） ---------- */
case 'print_batch_list': {
    $d = trim((string)($_GET['date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $d = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $st = $pdo->prepare("SELECT v.id, v.status, v.total_fee, v.registered_at, p.name, p.gender, p.age,
        (SELECT COUNT(*) FROM prescriptions x WHERE x.visit_id=v.id) rx_cnt
        FROM visits v JOIN patients p ON p.id=v.patient_id
        WHERE DATE(v.registered_at)=? AND p.is_deleted=0 ORDER BY v.id");
    $st->execute([$d]);
    ok(['date' => $d, 'rows' => $st->fetchAll()]);
}

case 'print_opd': {
    $vid = (int)($_GET['visit_id'] ?? 0);
    check_visit($vid);
    $st = $pdo->prepare('SELECT p.*, v.reg_fee, v.registered_at, v.doctor_id, v.doctor_name_snap, v.id AS vid FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id=?');
    $st->execute([$vid]);
    $p = $st->fetch();
    $st = $pdo->prepare('SELECT * FROM opd_records WHERE visit_id=?'); $st->execute([$vid]);
    $rec = clinical_dec_row($st->fetch() ?: []);
    $st = $pdo->prepare('SELECT type, items, doses, total FROM prescriptions WHERE visit_id=? ORDER BY id'); $st->execute([$vid]);
    $rx = $st->fetchAll();
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $typeCn = ['western' => '西药处方', 'chinese' => '中药处方', 'infusion' => '输液处方', 'external' => '外治处方'];
    $rxHtml = '';
    $grand = 0.0;
    foreach ($rx as $r) {
        $items = json_decode((string)$r['items'], true) ?: [];
        $rows = '';
        foreach ($items as $i => $it) {
            $isTcm = $r['type'] === 'chinese';
            /* 外治处方要单列：原先它走西药那一套列头（用法/频次/剂量/数量），穴位与手法根本没印出来——
             * 患者拿到处方笺只知道「艾灸 ×3」，不知道灸哪个穴、用什么手法，等于外治处方缺了核心内容。 */
            $isExt = $r['type'] === 'external';
            /* 合计必须含中药剂数：原先这一行只按「单价×克数」累计，7 剂方的合计只有实际的 1/7 */
            $lineAmt = fee_line_amount($it, (string)$r['type'], (int)($r['doses'] ?? 0));
            $grand += $lineAmt;
            if ($isTcm) {
                /* 中药饮片：名称+炮制+克数+特殊煎法+剂数（整方统一）
                 * 存储格式：qty=克数(qty_unit=g)；剂数在 prescriptions.doses；兼容旧 qty_g 字段 */
                $grams = $it['qty_g'] ?? (($it['qty_unit'] ?? 'g') === 'g' ? ($it['qty'] ?? '') : ($it['dose'] ?? ''));
                $doses = (int)($r['doses'] ?? 0) > 0 ? (int)$r['doses'] : (int)($it['doses'] ?? 0);
                $detail = $e($it['name'] ?? '') . (($it['prep'] ?? '') ? '（' . $e($it['prep']) . '）' : '')
                    . '</td><td>' . $e($grams . 'g' . (($it['decoct'] ?? '') ? '，' . $e($it['decoct']) : ''))
                    . '</td><td>' . ($doses > 0 ? '×' . $doses . '剂' : '') . '</td><td>' . number_format($lineAmt, 2);
                $rows .= '<tr><td>' . ($i + 1) . '</td><td>' . $detail . '</td></tr>';
            } elseif ($isExt) {
                /* 外治：项目+穴位/部位+手法+次数+金额，四样都得印——穴位是这张处方的核心 */
                $rows .= '<tr><td>' . ($i + 1) . '</td><td>' . $e($it['name'] ?? '') . '</td><td>' . $e($it['point'] ?? '')
                    . '</td><td>' . $e($it['method'] ?? '') . '</td><td>' . $e($it['times'] ?? 1) . '</td><td>' . number_format($lineAmt, 2) . '</td></tr>';
            } else {
                $spec = (string)($it['spec'] ?? '');
                $rows .= '<tr><td>' . ($i + 1) . '</td><td>' . $e($it['name'] ?? '') . ($spec !== '' ? '（' . $e($spec) . '）' : '')
                    . '</td><td>' . $e($it['usage'] ?? '') . '</td><td>' . $e($it['freq'] ?? '') . '</td><td>' . $e(($it['dose'] ?? '') . '×' . ($it['days'] ?? '') . '天')
                    . '</td><td>' . $e($it['qty'] ?? '') . '</td><td>' . number_format($lineAmt, 2) . '</td></tr>';
            }
        }
        if ($rows) $rxHtml .= '<h2>' . $e($typeCn[$r['type']] ?? $r['type']) . '</h2><table>'
            . ($isTcm ? '<tr><th>#</th><th>饮片（炮制）</th><th>克数/煎法</th><th>剂数</th><th>金额</th></tr>'
                : ($isExt ? '<tr><th>#</th><th>治疗项目</th><th>穴位/部位</th><th>手法</th><th>次数</th><th>金额</th></tr>'
                    : '<tr><th>#</th><th>药品/项目</th><th>用法</th><th>频次</th><th>剂量/天数</th><th>数量</th><th>金额</th></tr>'))
            . $rows . '</table>';
    }
    /* 穴位示意图：处方笺上只有文字穴位，患者看不懂「足三里」在哪儿，医生口头说一遍回家就忘。
     * 只画字典里配了坐标的穴位；坐标是示意性的（归一化百分比），精确取穴仍按定位文字。
     * 双侧穴只标一侧——图上不画对称点，免得让人以为左右都得扎。 */
    $acuHtml = '';
    $acuNames = [];
    foreach ($rx as $r) {
        if ($r['type'] !== 'external') continue;
        foreach (json_decode((string)$r['items'], true) ?: [] as $it) {
            foreach (preg_split('/[、,，;；\/\s]+/u', (string)($it['point'] ?? '')) as $nm) {
                $nm = trim($nm);
                if ($nm !== '') $acuNames[$nm] = true;
            }
        }
    }
    if ($acuNames) {
        $in = array_keys($acuNames);
        $ast = $pdo->prepare('SELECT name, code, location, map_pos FROM acupoints WHERE name IN ('
            . implode(',', array_fill(0, count($in), '?')) . ") AND map_pos<>'' ORDER BY id");
        $ast->execute($in);
        $pts = $ast->fetchAll();
        $miss = array_values(array_diff($in, array_map(fn($x) => (string)$x['name'], $pts)));
        $seq = 0; $front = ''; $back = ''; $legend = '';
        foreach ($pts as $x) {
            $mp = explode(':', (string)$x['map_pos']);
            if (count($mp) !== 2) continue;
            $xy = explode(',', (string)$mp[1]);
            if (count($xy) !== 2) continue;
            $seq++;
            $ox = $mp[0] === 'B' ? 110 : 0;
            $cx = round($ox + (float)$xy[0], 1);
            $cy = round((float)$xy[1] * 1.8, 1);
            /* 标签放到穴位外侧：右半侧的穴标签摆左边，免得挤出人体轮廓外 */
            $lx = $cx + 3.2; $anchor = 'start';
            if ((float)$xy[0] > 50) { $lx = $cx - 3.2; $anchor = 'end'; }
            $dot = '<circle cx="' . $cx . '" cy="' . $cy . '" r="1.7" fill="#c0392b"/>'
                . '<text x="' . round($lx, 1) . '" y="' . round($cy + 1.2, 1) . '" font-size="3.4" fill="#c0392b"'
                . ' text-anchor="' . $anchor . '" font-family="sans-serif" font-weight="bold">' . $seq . '</text>';
            if ($mp[0] === 'B') $back .= $dot; else $front .= $dot;
            $legend .= '<li>' . $seq . '. ' . $e($x['name']) . ($x['code'] !== '' ? '（' . $e($x['code']) . '）' : '')
                . '　' . $e($x['location']) . '</li>';
        }
        if ($seq > 0) {
            /* 人体轮廓用描线拼，不画解剖细节：示意即可，细节越多越容易让人当成"就是这个位置"。
             * 纵向按 1.8 拉伸，成品是 7.5 头身——早期版本腿只占 22%，看着像卡通，患者会怀疑图不准。 */
            $fig = function ($ox) {
                $X = function ($p) use ($ox) { return round($ox + $p, 1); };
                $Y = function ($p) { return round($p * 1.8, 1); };
                $s = '<g fill="#f4f1ea" stroke="#9a9a9a" stroke-width="0.6" stroke-linejoin="round">';
                $s .= '<circle cx="' . $X(50) . '" cy="' . $Y(5.5) . '" r="5.3"/>';
                $s .= '<path d="M' . $X(47) . ',' . $Y(10.5) . ' L' . $X(47) . ',' . $Y(13) . ' L' . $X(53) . ',' . $Y(13) . ' L' . $X(53) . ',' . $Y(10.5) . ' Z"/>';
                $s .= '<path d="M' . $X(34) . ',' . $Y(13) . ' L' . $X(66) . ',' . $Y(13) . ' L' . $X(60) . ',' . $Y(24) . ' L' . $X(63) . ',' . $Y(40) . ' L' . $X(37) . ',' . $Y(40) . ' L' . $X(40) . ',' . $Y(24) . ' Z"/>';
                /* 背面加一条脊柱虚线：否则正背面两张图一模一样，患者分不清哪张是哪面 */
                if ($ox > 0) {
                    $s .= '<line x1="' . $X(50) . '" y1="' . $Y(13) . '" x2="' . $X(50) . '" y2="' . $Y(40) . '" stroke="#c2b9a8" stroke-width="1" stroke-dasharray="2 2"/>';
                }
                $s .= '<g fill="none" stroke="#9a9a9a" stroke-width="4.6" stroke-linecap="round">';
                $s .= '<polyline points="' . $X(34) . ',' . $Y(13) . ' ' . $X(29) . ',' . $Y(26) . ' ' . $X(28) . ',' . $Y(38) . ' ' . $X(26.5) . ',' . $Y(44) . '"/>';
                $s .= '<polyline points="' . $X(66) . ',' . $Y(13) . ' ' . $X(71) . ',' . $Y(26) . ' ' . $X(72) . ',' . $Y(38) . ' ' . $X(73.5) . ',' . $Y(44) . '"/>';
                $s .= '</g>';
                /* 手和脚要画出来：不画的话手臂末端悬在半空，看着像断肢，患者会以为图没画完 */
                $s .= '<g fill="#f4f1ea" stroke="#9a9a9a" stroke-width="0.6">';
                $s .= '<ellipse cx="' . $X(26) . '" cy="' . $Y(45.5) . '" rx="2.6" ry="3.4"/>';
                $s .= '<ellipse cx="' . $X(74) . '" cy="' . $Y(45.5) . '" rx="2.6" ry="3.4"/>';
                $s .= '<ellipse cx="' . $X(40) . '" cy="' . $Y(78.6) . '" rx="2.8" ry="1.9"/>';
                $s .= '<ellipse cx="' . $X(60) . '" cy="' . $Y(78.6) . '" rx="2.8" ry="1.9"/>';
                $s .= '</g>';
                $s .= '<g fill="none" stroke="#9a9a9a" stroke-width="6.4" stroke-linecap="round">';
                $s .= '<polyline points="' . $X(44) . ',' . $Y(40) . ' ' . $X(43) . ',' . $Y(57) . ' ' . $X(42) . ',' . $Y(76) . '"/>';
                $s .= '<polyline points="' . $X(56) . ',' . $Y(40) . ' ' . $X(57) . ',' . $Y(57) . ' ' . $X(58) . ',' . $Y(76) . '"/>';
                $s .= '</g>';
                $s .= '<g fill="none" stroke="#9a9a9a" stroke-width="3.2" stroke-linecap="round">';
                $s .= '<line x1="' . $X(42) . '" y1="' . $Y(76) . '" x2="' . $X(38) . '" y2="' . $Y(78.5) . '"/>';
                $s .= '<line x1="' . $X(58) . '" y1="' . $Y(76) . '" x2="' . $X(62) . '" y2="' . $Y(78.5) . '"/>';
                $s .= '</g>';
                return $s . '</g>';
            };
            $acuHtml = '<h2>穴位示意图</h2><div class="acumap">'
                . '<svg viewBox="0 0 210 160" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="本次处方穴位示意图">'
                . '<g>' . $fig(0) . '</g><g>' . $fig(110) . '</g>' . $front . $back
                . '<text x="50" y="155" font-size="4" text-anchor="middle" fill="#555" font-family="sans-serif">正面</text>'
                . '<text x="160" y="155" font-size="4" text-anchor="middle" fill="#555" font-family="sans-serif">背面</text>'
                . '</svg>'
                . '<ul class="aculegend">' . $legend . '</ul>'
                . '<p class="acunote">红点为本次处方穴位；双侧穴只标一侧示意，另一侧按同法取穴。'
                . '示意位置仅供辨认大致部位，精确取穴以定位文字为准。'
                . ($miss ? '未在图上标注：' . $e(implode('、', $miss)) . '（无固定位置或按部位取穴）。' : '')
                . '</p></div>';
        }
    }
    $aux = json_decode($rec['auxiliary_exam'] ?? '[]', true) ?: [];
    $trt = json_decode($rec['treatments'] ?? '[]', true) ?: [];
    $auxSum = 0.0; $trtSum = 0.0;
    $auxHtml = '';
    foreach ($aux as $i => $a) { $amt = fee_times_amount($a); $auxSum += $amt;
        $auxHtml .= ($i + 1) . '. ' . $e(($a['name'] ?? '') . ' ×' . ($a['times'] ?? 1) . '  ¥' . number_format($amt, 2)) . '　'; }
    $trtHtml = '';
    foreach ($trt as $i => $a) { $amt = fee_times_amount($a); $trtSum += $amt;
        $trtHtml .= ($i + 1) . '. ' . $e(($a['name'] ?? '') . ' ×' . ($a['times'] ?? 1) . '  ¥' . number_format($amt, 2)) . '　'; }
    $pst = $pdo->prepare('SELECT path, type, ai_result FROM visit_images WHERE visit_id=? ORDER BY id');
    $pst->execute([$vid]);
    $photosHtml = '';
    foreach ($pst->fetchAll() as $x) {
        $ai = trim((string)($x['ai_result'] ?? ''));
        if ($ai === '') $ai = '（AI 分析结果未生成）';
        $photosHtml .= '<div class="ph"><div class="phimg"><img src="' . $e($x['path']) . '"></div>'
            . '<div class="phtxt"><b>' . $e($x['type']) . '</b>' . $e($ai) . '</div></div>';
    }
    $attachPage = $photosHtml
        ? '<div class="attach"><div class="attitle">附件：检查照片及 AI 分析</div>' . $photosHtml . '</div>'
        : '';
    $grand += $auxSum + $trtSum;
    $insArr = json_decode((string)($rec['inspection'] ?? '[]'), true) ?: [];
    $insLine = trim(implode('，', array_filter([
        (string)($insArr['face'] ?? '') !== '' ? '面色' . $insArr['face'] : '',
        (string)($insArr['tongue_body'] ?? '') !== '' ? '舌质' . $insArr['tongue_body'] : '',
        (string)($insArr['tongue_coat'] ?? '') !== '' ? '舌苔' . $insArr['tongue_coat'] : '',
    ])));
    /* 牙位记录：FDI 四象限牙位图（图形化进打印件）。诊室实际打印多为黑白激光，
     * 所以状态用字符标记（龋/缺/补/冠/根管/拔/松动/阻生）而不是靠颜色区分；
     * 未记录的牙位只印牙位号，一眼能看出「这颗没查」与「这颗正常」的区别。 */
    $DEN_CN = ['caries' => '龋', 'missing' => '缺', 'filled' => '补', 'crown' => '冠',
        'rct' => '根管', 'extracted' => '拔', 'mobile' => '松动', 'impacted' => '阻生'];
    $dentalHtml = '';
    $dch = json_decode((string)($rec['dental_chart'] ?? ''), true);
    $teeth = (is_array($dch) && is_array($dch['teeth'] ?? null)) ? $dch['teeth'] : [];
    if ($teeth) {
        /* 象限顺序按口腔记录习惯：右上→左上（上颌从左到右看），右下→左下。
           恒牙与乳牙分开出表：乳牙只有 5 颗/象限（51-85），塞进恒牙的 8 列表里
           会被读成"这几颗没记录"，等于把乳牙标记印丢。只印有标记的那套，
           儿童换牙期两套都有标记时两表并列。 */
        $quadRows = [
            ['label' => '右上', 'pos' => [18, 17, 16, 15, 14, 13, 12, 11]],
            ['label' => '左上', 'pos' => [21, 22, 23, 24, 25, 26, 27, 28]],
            ['label' => '右下', 'pos' => [48, 47, 46, 45, 44, 43, 42, 41]],
            ['label' => '左下', 'pos' => [31, 32, 33, 34, 35, 36, 37, 38]],
        ];
        $decRows = [
            ['label' => '右上', 'pos' => [55, 54, 53, 52, 51]],
            ['label' => '左上', 'pos' => [61, 62, 63, 64, 65]],
            ['label' => '右下', 'pos' => [85, 84, 83, 82, 81]],
            ['label' => '左下', 'pos' => [71, 72, 73, 74, 75]],
        ];
        $priCnt = 0; $decCnt = 0;
        foreach ($teeth as $pos => $st) { if ((int)$pos >= 51) $decCnt++; else $priCnt++; }
        $buildChart = function (array $rows, int $cols) use ($teeth, $DEN_CN, $e) {
            $trs = '';
            foreach ($rows as $q) {
                $tds = '';
                foreach ($q['pos'] as $pos) {
                    $st = (string)($teeth[(string)$pos] ?? '');
                    $mark = $st !== '' ? ($DEN_CN[$st] ?? $st) : '';
                    $cls = $st !== '' ? 'hit' : '';
                    $tds .= '<td class="' . $cls . '">' . $pos . '<span>' . $e($mark) . '</span></td>';
                }
                $trs .= '<tr><th class="qh">' . $q['label'] . '</th>' . $tds . '</tr>';
            }
            return '<table class="dchart"><tr><th class="qh">象限</th>'
                /* 不做 8→1 的数字表头：右半侧牙位号是从 8 递减到 1，左半侧是从 1 递增到 8，
                 * 一条固定表头必然对其中一侧是错的（21 是中切牙却会被读成第 8 位）。牙位号自带位置信息。 */
                . '<th colspan="' . $cols . '">牙位（FDI 编号）</th></tr>'
                . $trs . '</table>';
        };
        $dentalHtml = '<h2>牙位记录（FDI）</h2>';
        if ($priCnt > 0) $dentalHtml .= $buildChart($quadRows, 8);
        if ($decCnt > 0) {
            if ($priCnt > 0) $dentalHtml .= '<p class="dsub">乳牙列（FDI 51-85，共 ' . $decCnt . ' 颗）</p>';
            $dentalHtml .= $buildChart($decRows, 5);
        }
        $dentalHtml .= '<p class="dlegend">标记：龋=龋齿　缺=缺失　补=已充填　冠=冠修复　根管=根管治疗后　拔=已拔除　松动=牙齿松动　阻生=阻生齿'
            . '　（共记录 ' . ($priCnt + $decCnt) . ' 颗牙位：恒牙 ' . $priCnt . ' 颗、乳牙 ' . $decCnt . ' 颗；空白格为本次未记录）</p>';
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>接诊单 #' . $e($vid) . '</title><style>
@page { size: A4; margin: 18mm 16mm; }
body { font: 12pt/1.7 "Songti SC","SimSun",serif; max-width: 178mm; margin: 0 auto; color: #111; }
h1 { text-align: center; letter-spacing: 8px; font-size: 20pt; margin: 0 0 6px; }
.sub { text-align: center; color: #555; font-size: 9pt; border-bottom: 2px solid #111; padding-bottom: 8px; margin-bottom: 10px; }
h2 { font-size: 12pt; border-left: 4px solid #111; padding-left: 8px; margin: 12px 0 6px; }
table { width: 100%; border-collapse: collapse; }
th, td { border: 1px solid #444; padding: 4px 8px; font-size: 10.5pt; text-align: left; }
pre { white-space: pre-wrap; font: inherit; }
.total { text-align: right; font-weight: bold; }
.noprint { text-align: center; margin: 10px 0; }
@media print { .noprint { display: none; } }
.attach { page-break-before: always; }
.attitle { font-size: 12pt; font-weight: bold; border-left: 4px solid #111; padding-left: 8px; margin: 0 0 10px; }
.ph { display: flex; gap: 10px; margin-bottom: 12px; page-break-inside: avoid; }
.phimg img { width: 62mm; height: 62mm; object-fit: cover; border: 1px solid #999; }
.phtxt { flex: 1; font-size: 10pt; line-height: 1.6; }
.phtxt b { display: block; margin-bottom: 3px; }
.dchart { margin: 4px 0 2px; }
.dchart td, .dchart th { text-align: center; padding: 3px 2px; font-size: 8.5pt; }
.dchart td { width: 9%; }
.dchart td span { display: block; font-size: 8pt; font-weight: bold; min-height: 11px; }
.dchart td.hit { border-width: 2px; }
.dchart th.qh { width: 8%; font-size: 8.5pt; }
.dlegend { font-size: 8.5pt; color: #444; margin: 3px 0 0; }
.dsub { font-size: 9pt; color: #444; margin: 8px 0 2px; }
.acumap { margin: 4px 0 6px; page-break-inside: avoid; }
.acumap svg { width: 100%; max-height: 74mm; }
.aculegend { list-style: none; margin: 2px 0 0; padding: 0; font-size: 8.5pt; line-height: 1.5;
  columns: 2; column-gap: 8mm; }
.acunote { font-size: 8.5pt; color: #444; margin: 3px 0 0; }
</style></head><body>
<div class="noprint"><button onclick="window.print()">🖨 打印 / 另存为 PDF</button></div>
<h1>有医帮 · 门诊病历及处方</h1>
<div class="sub">youyibang.com ｜ 接诊单 #' . $e($vid) . ' ｜ ' . $e($p['registered_at']) . '</div>
<h2>患者信息</h2>
<table><tr><th>姓名</th><td>' . $e($p['name']) . '</td><th>性别</th><td>' . $e($p['gender']) . '</td><th>年龄</th><td>' . $e($p['age']) . '</td></tr>
<tr><th>档案号</th><td>' . $e($p['archive_no']) . '</td><th>电话</th><td>' . $e($p['phone']) . '</td><th>挂号费</th><td>¥' . number_format((float)$p['reg_fee'], 2) . '</td></tr></table>
<h2>病历</h2><pre>主诉：' . $e(strip_ai_note($rec['chief_complaint'] ?? '无')) . "\n现病史：" . $e(strip_ai_note($rec['present_illness'] ?? '无')) . "\n过敏史：" . $e(strip_ai_note($rec['allergy_history'] ?? '无')) . "\n体格检查：" . $e(strip_ai_note($rec['physical_exam'] ?? '无')) . ($insLine ? "\n望诊：" . $e($insLine) : '') . "\n诊断：" . $e(strip_ai_note($rec['diagnosis'] ?? '无')) . '</pre>' . $dentalHtml . '
' . ($auxHtml ? '<h2>辅助检查</h2><p>' . $auxHtml . '</p>' : '') . '
' . ($trtHtml ? '<h2>治疗项目</h2><p>' . $trtHtml . '</p>' : '') . '
' . $rxHtml . $acuHtml . '
<p class="total">分项小计：药品 ¥' . number_format($grand - $auxSum - $trtSum, 2) . '｜辅助检查 ¥' . number_format($auxSum, 2) . '｜治疗项目 ¥' . number_format($trtSum, 2) . '</p>
<p class="total">合计金额：¥' . number_format($grand, 2) . '</p>
<p style="margin-top:30px">接诊医生：' . $e(labels_doctor_row($p, labels_doctor_map($pdo))) . '　医师签名：____________　　日期：' . $e(date('Y-m-d')) . '</p>
<div style="border-top:1px solid #999;margin-top:14px;padding-top:6px;font-size:8.5pt;color:#666">免责声明：本单据由有医帮系统辅助生成，仅供参考，不构成诊疗指令。youyibang.com</div>
' . $attachPage . '
</body></html>';
    exit;
}

/* 一键整理医疗病历：口语转写 → 中医病历结构化（主诉/现病史/四诊摘要）
 * 上游离线时降级：返回 ok:false + raw 原始转写，前端兜底插入现病史，不丢数据。 */
case 'asr_chunk': {
    /* 云端分片转写：接收浏览器录音分片（WAV PCM16），转发到 OpenAI 兼容 /v1/audio/transcriptions */
    if (empty($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) fail('缺少音频分片');
    error_log('[yyb-asr] recv size=' . $_FILES['audio']['size'] . ' type=' . $_FILES['audio']['type']);
    if (empty($ASR_ENDPOINTS)) ok(['text' => '', 'note' => '未配置 ASR 端点']);
    $tmp = $_FILES['audio']['tmp_name'];
    $err = '';
    foreach ($ASR_ENDPOINTS as $ep) {
        $ch = curl_init(rtrim($ep['base'], '/') . '/audio/transcriptions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROXY => '', /* 强制直连：fpm 环境若有 http_proxy 会导致内网请求挂起 */
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $ep['key']],
            CURLOPT_POSTFIELDS => [
                'model' => $ep['model'] ?? 'whisper-1',
                'audio' => new CURLFile($tmp, 'audio/wav', 'chunk.wav'),
            ],
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($body !== false && $http === 200) {
            $j = json_decode($body, true);
            /* text 字段存在即成功（空 text = 静音分片或 ASR 忙丢弃，属正常） */
            if (is_array($j) && array_key_exists('text', $j)) {
                /* 分片清洗：剔引导语泄漏、训练语料套话、纯语气词片（详见 lib/asr_clean.php） */
                $clean = asr_clean((string)$j['text'], true);
                ok(['text' => $clean, 'note' => (string)($j['note'] ?? '')]);
            }
        }
        $err = $cerr ?: "HTTP {$http} {$body}";
    }
    /* 纯失败：上游一条分片都没转出来，前端拿不到任何文本。给 502 让网关/监控能识别，
       body 结构保持不变（前端按 ok 字段判断，不看状态码），所以不影响现有调用方。 */
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'ASR 上游不可用：' . mb_substr($err, 0, 120)], JSON_UNESCAPED_UNICODE);
    exit;
}

case 'organize_transcript': {
    $transcript = trim($_POST['transcript'] ?? '');
    if ($transcript === '') fail('转写内容为空');
    /* 归属校验（可选参数，二者至少传其一才校验） */
    $vid = (int)($_POST['visit_id'] ?? 0);
    $cid = (int)($_POST['case_id'] ?? 0);
    if ($vid) check_visit($vid);
    if ($cid) check_owner($cid);
    $target = trim($_POST['target'] ?? ''); /* 可选侧重：主诉/现病史 */
    $targetNote = $target !== '' ? "\n本次整理侧重点：【{$target}】，其余部分仍需完整输出。" : '';
    $mode = ($_POST['mode'] ?? 'western') === 'tcm' ? 'tcm' : 'western';
    if ($mode === 'tcm') {
        $stdRule = "2. 按中医病历规范（参照《中医病历书写基本规范》）整理：【主诉】【现病史】【四诊摘要】三段结构，四诊摘要须含望闻问切所得（舌象、脉象等，未提及标注\"未提及\"）；语言使用规范中医术语（如\"胃脘胀满\"而非\"肚子胀\"）；";
    } else {
        $stdRule = "2. 按西医病历规范（《病历书写基本规范》）整理：【主诉】【现病史】【体格检查要点】三段结构；语言使用规范西医术语；";
    }
    $modeLabel2 = $mode === 'tcm' ? '中医' : '西医';
    /* 临床诊断（可传）：用于按诊断规范补全病历结构，但不得编造未提及的内容 */
    $dxCtx = trim($_POST['dx'] ?? '');
    $ckOrg = 'org_' . $mode . '_' . md5($transcript . '|' . $dxCtx . '|' . $target);
    $cachedOrg = ai_cache_get($ckOrg);
    if ($cachedOrg !== null) ok($cachedOrg);
    $dxNote = $dxCtx !== '' ? "\n6. 医生已初步诊断：【{$dxCtx}】——请参照该诊断的规范病历结构补全现病史要素（起病情况与诱因、主要症状特点、伴随症状、诊疗经过、精神饮食睡眠等一般情况）。【只允许整理对话中真实提及的内容并按规范措辞重组，对话未提及的要素一律写「未提及」，严禁编造】。" : '';
    $prompt = <<<P
你是门诊病历整理助手（{$modeLabel2}标准）。下面是一段医患问诊的口语转写，请整理为规范病历文本：
1. 去除语气词（嗯、啊、呃）、重复、寒暄与无关内容；
{$stdRule}
3. 保留所有医学信息，不得编造、不得遗漏症状/病程/诱因/伴随症/舌脉等；医学表述须符合教材规范；
4. 不要在正文中加任何"AI 生成"之类的标注（免责声明由单据底部统一展示）。{$targetNote}{$dxNote}
5. 只输出严格 JSON，不要任何解释文字：{"chief_complaint":"主诉文本","present_illness":"现病史文本","tcm_summary":"四诊摘要/体格检查要点文本"}

# 口语转写
{$transcript}
P;
    $r = llm_chat([['role' => 'user', 'content' => $prompt]], 120);
    if ($r === null) {
        /* 上游离线：兜底返回原始转写，前端插入现病史末尾 */
        /* 软失败（降级）：业务已完成——原始转写已插入，只是 AI 整理没成。
           刻意保持 200：前端按 body 的 ok/raw 判断并兜底插入，若给非 200 会进 catch 丢掉已有成果。 */
        echo json_encode(['ok' => false, 'note' => 'AI 整理暂不可用（上游模型离线）。已插入原始转写，恢复后可重新整理', 'raw' => $transcript], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $s = strpos($r, '{'); $e = strrpos($r, '}');
    $j = ($s !== false && $e !== false) ? json_decode(substr($r, $s, $e - $s + 1), true) : null;
    if (!is_array($j) || !isset($j['chief_complaint'])) {
        /* 同上：软失败保持 200，理由一致 */
        echo json_encode(['ok' => false, 'note' => 'AI 返回格式异常，已插入原始转写，恢复后可重新整理', 'raw' => $transcript], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $out = [
        'chief_complaint' => trim(strip_ai_note((string)$j['chief_complaint'])),
        'present_illness' => trim(strip_ai_note((string)($j['present_illness'] ?? '未提及'))),
        'tcm_summary'     => trim(strip_ai_note((string)($j['tcm_summary'] ?? '未提及'))),
    ];
    ai_cache_set($ckOrg, $out);
    ok($out);
}

default:
    fail('未知操作', 404);
}
