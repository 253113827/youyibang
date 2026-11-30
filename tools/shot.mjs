// 有医帮 - 页面截图工具（Chrome 无头 CLI + GET 登录）
// 为什么不用 CDP：本项目环境里 Chrome 158 的 DevTools WebSocket 对部分命令（Network.enable）
// 不回包，脚本会卡死；改成 CLI 截图 + login.php 的 GET 登录后，一条命令就能出图，
// 没有握手、没有会话注入、没有僵尸进程。
// 用法：node tools/shot.mjs <站内路径> <输出png> [宽] [高] [账号] [密码]
//   例：node tools/shot.mjs "/decoction.php?tab=list" /tmp/deco.png 1400 900 test_cashier test1234
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';

const [path, out, w = '1400', h = '900', user = 'test_cashier', pass = 'test1234'] = process.argv.slice(2);
if (!path || !out) {
  console.error('用法: node tools/shot.mjs <站内路径> <输出png> [宽] [高] [账号] [密码]');
  process.exit(1);
}

const CHROME = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const HOST = 'https://youyibang.com';
/* login.php 的 GET 登录 + next 只接受站内相对路径，正好把截图工具送到目标页 */
const url = `${HOST}/login.php?username=${encodeURIComponent(user)}&password=${encodeURIComponent(pass)}&next=${encodeURIComponent(path)}`;
const prof = `/tmp/yyb-shot-${process.pid}`;

const r = spawnSync(CHROME, [
  '--headless=new', '--no-sandbox', '--disable-gpu', '--hide-scrollbars',
  '--no-first-run', '--no-default-browser-check', `--user-data-dir=${prof}`,
  `--window-size=${w},${h}`,
  /* 页面是骨架渲染 + 接口回填，必须给 JS 留执行时间，否则截到的是空壳 */
  '--virtual-time-budget=6000',
  `--screenshot=${out}`, url,
], { encoding: 'utf-8' });

if (!fs.existsSync(out)) {
  const err = (r.stderr || '').split('\n').filter(l => l.trim() && !/crashpad|task_policy/.test(l)).slice(-3).join(' ');
  console.error('FAIL 未生成截图：' + err);
  process.exit(1);
}
console.log('saved ' + out + ' (' + fs.statSync(out).size + ' bytes)');
