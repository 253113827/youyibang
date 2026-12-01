<?php
/* 生成数据库结构基线：逐表 SHOW CREATE TABLE，DDL 改写为 CREATE TABLE IF NOT EXISTS。
 * 单独成文件的原因：反引号在 ssh → shell → php -r 多层转义里会被吃掉，写文件最稳。 */
require_once __DIR__ . '/config.php';
$p = db();
$t = $p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
sort($t);
$out = "/* 有医帮 - 数据库结构基线（从生产库 SHOW CREATE TABLE 导出）\n"
     . " * 用途：新环境从零建库。既有库升级走 sql/migrate_*.sql，本文件不重复执行。\n"
     . " * 生成方式：逐表 SHOW CREATE TABLE，DDL 改写为 CREATE TABLE IF NOT EXISTS 以保证可重复执行。\n"
     . " * 注意：只有结构、无数据；初始标签等字典数据由 migrate_tags_family.sql 等迁移负责。 */\n\n"
     . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
foreach ($t as $tb) {
    $r = $p->query('SHOW CREATE TABLE `' . str_replace('`', '', $tb) . '`')->fetch(PDO::FETCH_NUM);
    $ddl = preg_replace('/^CREATE TABLE `/u', 'CREATE TABLE IF NOT EXISTS `', $r[1]);
    $out .= "/* ---------- $tb ---------- */\n" . $ddl . ";\n\n";
}
$out .= "SET FOREIGN_KEY_CHECKS=1;\n";
file_put_contents(__DIR__ . '/sql/schema_baseline.sql', $out);
echo 'tables=' . count($t) . ' bytes=' . strlen($out) . "\n";
