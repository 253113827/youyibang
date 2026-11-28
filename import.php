<?php
/* 有医帮 · 数据导入接口（AJAX JSON）
 * act=upload   POST multipart file=表格文件
 * act=history  导入批次列表
 * act=batch    某批次明细 &status=new|dup|invalid
 */
require __DIR__ . '/config.php';
require __DIR__ . '/lib/importer.php';
need_login();
ini_set('display_errors', '0');   // 保证响应始终是干净 JSON，警告走 error_log
header('Content-Type: application/json; charset=utf-8');

/* 与 api.php 保持一致的响应封装（config.php 中不含这两个函数） */
if (!function_exists('fail')) {
    function fail(string $msg, int $code = 400) {
        http_response_code($code);
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
if (!function_exists('ok')) {
    function ok(array $data = []) {
        echo json_encode($data + ['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$act = $_GET['act'] ?? $_POST['act'] ?? 'upload';

try {
    $pdo = db();

    if ($act === 'upload') {
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $map = [
                UPLOAD_ERR_INI_SIZE => '文件超过服务器上传上限（50MB）',
                UPLOAD_ERR_FORM_SIZE => '文件过大',
                UPLOAD_ERR_PARTIAL => '上传未完成，请重试',
                UPLOAD_ERR_NO_FILE => '未选择文件',
            ];
            $code = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
            fail($map[$code] ?? '上传失败（错误码 ' . $code . '）');
        }
        $f = $_FILES['file'];
        $orig = $f['name'];
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xlsm', 'csv'], true)) fail('仅支持 .xlsx / .csv 文件');
        if ($f['size'] > 50 * 1024 * 1024) fail('文件超过 50MB');

        $dir = __DIR__ . '/uploads/import/' . date('Ym');
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) fail('无法创建上传目录');
        $save = $dir . '/' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $save)) fail('文件保存失败');

        try {
            $res = import_run($pdo, $save, $orig);
        } catch (Throwable $e) {
            fail($e->getMessage());
        }
        ok(['result' => $res]);
    }

    if ($act === 'history') {
        ok(['batches' => import_history($pdo, 60)]);
    }

    if ($act === 'batch') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) fail('缺少批次 ID');
        $status = trim($_GET['status'] ?? '');
        if (!in_array($status, ['', 'new', 'dup', 'invalid'], true)) $status = '';
        ok(['rows' => import_batch_rows($pdo, $id, $status, 300)]);
    }

    /* 批次回看：还原当时的结果结构（供 upload.php?batch=N 复现） */
    if ($act === 'replay') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) fail('缺少批次 ID');
        $res = import_batch_replay($pdo, $id);
        if (!$res) fail('批次不存在');
        ok(['result' => $res]);
    }

    fail('未知操作');
} catch (Throwable $e) {
    fail($e->getMessage());
}
