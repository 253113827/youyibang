<?php
/* 有医帮 - 开放 API（只读，密钥鉴权）
 * 用途：第三方系统（HIS/ERP/报表/短信）按密钥拉数据，不占用网页会话。
 * 口径：
 *  - 只读。写操作走网页/接口，避免外部系统把库改乱（真要写再加，不做"看起来能写其实半套"的东西）；
 *  - 每个路由挂访问范围（patients/visits/drugs/stock/charges/stats），密钥没这个范围就 403；
 *  - 密钥只存哈希：明文只在创建时返回一次，之后只能看前缀；
 *  - 输出统一 JSON，字段与网页接口同源（同一张表、同一口径），不做第二套字段名。
 * 调用示例：
 *   curl -H "Authorization: Bearer yyb_k1a2b3c_<secret>" "https://youyibang.com/openapi.php?r=patients.list&limit=20"
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/webhook.php';
require_once __DIR__ . '/lib/phone.php'; /* 手机号盲索引：加密后模糊检索不能再用 LIKE */
header('Content-Type: application/json; charset=utf-8');

function oa_out(array $d, int $code = 200): void {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function oa_fail(string $msg, int $code = 400): void { oa_out(['ok' => false, 'error' => $msg], $code); }

/* 取密钥：Authorization: Bearer 优先，其次 X-Api-Key（有些客户端不方便改 header 名） */
$key = '';
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) $key = $m[1];
if ($key === '') $key = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
if ($key === '') oa_fail('缺少密钥（Authorization: Bearer <key> 或 X-Api-Key）', 401);
try { $k = api_key_verify(db(), $key); } catch (InvalidArgumentException $e) { oa_fail($e->getMessage(), 401); }

$r = trim((string)($_GET['r'] ?? ''));
if ($r === '') oa_fail('缺路由参数 r（如 r=patients.list）');
/* 先认路由再判范围：不认识的 r 应当 404（路由不存在），而不是报"没有某某范围"的 403 */
$routes = ['patients.list', 'patients.get', 'visits.list', 'visits.get', 'drugs.list', 'stock.list', 'charges.list', 'stats.daily'];
if (!in_array($r, $routes, true)) {
    oa_fail('路由不识别：' . $r . '（可用 ' . implode('/', $routes) . '）', 404);
}
$need = explode('.', $r)[0];
if (!in_array($need, $k['scopes_arr'], true)) {
    oa_fail('该密钥没有「' . $need . '」范围的访问权（当前：' . implode(',', $k['scopes_arr']) . '）', 403);
}

$pdo = db();
$limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));

switch ($r) {
    /* 患者：只给"谁在我们这看过病"所需的最小字段，不给身份证等敏感项（可另开路由） */
    case 'patients.list': {
        $kw = trim((string)($_GET['kw'] ?? ''));
        $w = 'is_deleted=0'; $args = [];
        if ($kw !== '') {
            $w .= ' AND (name LIKE ? OR archive_no LIKE ?'; $args = ['%' . $kw . '%', '%' . $kw . '%'];
            /* 手机号走盲索引（密文没法 LIKE）：输入 138 仍出所有 138 开头的号码 */
            $kwi = phone_search_ids($pdo, $kw);
            if ($kwi) { $w .= ' OR id IN (' . implode(',', array_fill(0, count($kwi), '?')) . ')'; array_push($args, ...$kwi); }
            $w .= ')';
        }
        $st = $pdo->prepare("SELECT id, name, gender, age, phone, archive_no, member_level, created_at FROM patients WHERE $w ORDER BY id DESC LIMIT $limit");
        $st->execute($args);
        oa_out(['ok' => true, 'data' => $st->fetchAll()]);
    }
    case 'patients.get': {
        $id = (int)($_GET['id'] ?? 0);
        $st = $pdo->prepare('SELECT id, name, gender, age, birthdate, phone, archive_no, allergy, note, member_level, created_at FROM patients WHERE id=? AND is_deleted=0');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) oa_fail('患者不存在', 404);
        oa_out(['ok' => true, 'data' => $row]);
    }
    /* 就诊：按就诊日期区间取，带费用构成（第三方对账常用） */
    case 'visits.list': {
        $from = trim((string)($_GET['from'] ?? '')); $to = trim((string)($_GET['to'] ?? ''));
        if ($from === '') $from = date('Y-m-01');
        if ($to === '') $to = date('Y-m-d');
        $st = $pdo->prepare('SELECT v.id, v.patient_id, p.name patient_name, v.doctor_id, v.status, v.visit_type,
            v.reg_fee, v.herb_fee, v.treat_fee, v.drug_fee, v.total_fee, v.registered_at, v.finished_at
            FROM visits v JOIN patients p ON p.id=v.patient_id
            WHERE DATE(v.registered_at) BETWEEN ? AND ? ORDER BY v.id DESC LIMIT ' . $limit);
        $st->execute([$from, $to]);
        oa_out(['ok' => true, 'from' => $from, 'to' => $to, 'data' => $st->fetchAll()]);
    }
    case 'visits.get': {
        $id = (int)($_GET['id'] ?? 0);
        $st = $pdo->prepare('SELECT v.*, p.name patient_name, p.phone patient_phone FROM visits v JOIN patients p ON p.id=v.patient_id WHERE v.id=?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) oa_fail('就诊不存在', 404);
        $pr = $pdo->prepare('SELECT id, type, doses, total FROM prescriptions WHERE visit_id=?');
        $pr->execute([$id]);
        $row['prescriptions'] = $pr->fetchAll();
        oa_out(['ok' => true, 'data' => $row]);
    }
    case 'drugs.list': {
        $kw = trim((string)($_GET['kw'] ?? ''));
        $w = '1'; $args = [];
        /* 口径与 stock_list 一致：药名/规格/厂家三路模糊（drug_dict 没有拼音简拼列，简拼只在 patients 上） */
        if ($kw !== '') { $w .= ' AND (name LIKE ? OR spec LIKE ? OR manufacturer LIKE ?)'; $args = ['%' . $kw . '%', '%' . $kw . '%', '%' . $kw . '%']; }
        $st = $pdo->prepare("SELECT id, name, spec, manufacturer, unit, price, stock, min_stock, type FROM drug_dict WHERE $w ORDER BY name LIMIT $limit");
        $st->execute($args);
        oa_out(['ok' => true, 'data' => $st->fetchAll()]);
    }
    case 'stock.list': {
        $st = $pdo->query("SELECT id, name, spec, stock, min_stock, unit,
            IF(stock<=0,'缺货',IF(stock<min_stock,'低库存','正常')) stock_state FROM drug_dict ORDER BY stock ASC LIMIT $limit");
        oa_out(['ok' => true, 'data' => $st->fetchAll()]);
    }
    case 'charges.list': {
        $from = trim((string)($_GET['from'] ?? '')); $to = trim((string)($_GET['to'] ?? ''));
        if ($from === '') $from = date('Y-m-01');
        if ($to === '') $to = date('Y-m-d');
        $st = $pdo->prepare("SELECT id, order_no, visit_id, patient_id, status, total, paid, pay_method, paid_at
            FROM charge_orders WHERE DATE(created_at) BETWEEN ? AND ? ORDER BY id DESC LIMIT " . $limit);
        $st->execute([$from, $to]);
        oa_out(['ok' => true, 'from' => $from, 'to' => $to, 'data' => $st->fetchAll()]);
    }
    /* 日统计：与卫健监管/业绩同口径（就诊人次、收入构成），第三方报表直接取 */
    case 'stats.daily': {
        $date = trim((string)($_GET['date'] ?? ''));
        if ($date === '') $date = date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) oa_fail('日期格式应为 YYYY-MM-DD');
        $st = $pdo->prepare('SELECT COUNT(*) visits, IFNULL(SUM(total_fee),0) fee FROM visits WHERE DATE(registered_at)=?');
        $st->execute([$date]);
        $v = $st->fetch() ?: [];
        $st = $pdo->prepare('SELECT COUNT(*) c FROM patients WHERE DATE(created_at)=?');
        $st->execute([$date]);
        oa_out(['ok' => true, 'date' => $date, 'data' => [
            'visits' => (int)($v['visits'] ?? 0), 'fee' => round((float)($v['fee'] ?? 0), 2),
            'new_patients' => (int)$st->fetchColumn()]]);
    }
    default: oa_fail('路由不识别：' . $r . '（可用 patients.list/patients.get/visits.list/visits.get/drugs.list/stock.list/charges.list/stats.daily）', 404);
}
