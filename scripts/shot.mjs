// 页面截图（零依赖 CDP）：登录态 cookie 注入 → 打开页面 → 等接口渲染完 → 截全页
// 用法：node scripts/shot.mjs <url> <out.png> [cookieName=cookieValue] [waitMs]
import { spawn } from 'node:child_process';
import { writeFileSync, rmSync } from 'node:fs';

const [, , url, out, cookiePair = '', waitMs = '2500'] = process.argv;
if (!url || !out) { console.error('用法: node scripts/shot.mjs <url> <out.png> [name=value] [waitMs]'); process.exit(1); }
const CHROME = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const PORT = 9335 + (Date.now() % 50);
const PROF = `/tmp/chr_shot_${PORT}`;
try { rmSync(PROF, { recursive: true, force: true }); } catch {}

const sleep = (ms) => new Promise(r => setTimeout(r, ms));
const chrome = spawn(CHROME, [
  '--headless=new', `--remote-debugging-port=${PORT}`, '--no-first-run', '--no-default-browser-check',
  `--user-data-dir=${PROF}`, '--hide-scrollbars', '--window-size=1280,1600',
  /* 受限会话里 Chrome 的页面目标会崩（CDP 报 Inspector.targetCrashed），
   * 加这三个参数才稳：禁 GPU、禁沙箱、禁 /dev/shm。 */
  '--disable-gpu', '--no-sandbox', '--disable-dev-shm-usage', 'about:blank',
], { stdio: 'ignore' });

async function targets() {
  for (let i = 0; i < 40; i++) {
    try {
      const j = await (await fetch(`http://127.0.0.1:${PORT}/json/list`)).json();
      const page = j.find(t => t.type === 'page' && t.webSocketDebuggerUrl);
      if (page) return page;
    } catch {}
    await sleep(250);
  }
  throw new Error('Chrome 调试端口未就绪');
}

const t = await targets();
const ws = new WebSocket(t.webSocketDebuggerUrl);
await new Promise((res, rej) => { ws.onopen = () => res(); ws.onerror = (e) => rej(new Error('WS 连接失败: ' + (e.message || ''))); });

let id = 0;
const pending = new Map();
/* 注意：这个 Node 版本的 WebSocket 只认 onmessage 属性回调，addEventListener('message')
 * 挂上去不触发（实测帧数 0）。踩过一次，记在这儿免得以后又改回去。 */
ws.onmessage = (ev) => {
  let s = typeof ev.data === 'string' ? ev.data : String(ev.data);
  let m;
  try { m = JSON.parse(s); } catch { console.error('帧解析失败:', s.slice(0, 80)); return; }
  if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); }
};
function send(method, params = {}, timeoutMs = 15000) {
  const mid = ++id;
  return new Promise((res, rej) => {
    const timer = setTimeout(() => { pending.delete(mid); rej(new Error(method + ' 超时')); }, timeoutMs);
    pending.set(mid, (m) => { clearTimeout(timer); res(m); });
    ws.send(JSON.stringify({ id: mid, method, params }));
  });
}

try {
  await send('Network.enable');
  await send('Page.enable');
  if (cookiePair) {
    const [name, ...rest] = cookiePair.split('=');
    const r = await send('Network.setCookie', { name, value: rest.join('='), domain: 'youyibang.com', path: '/' });
    if (r.result && r.result.success === false) console.error('cookie 注入失败');
  }
  await send('Page.navigate', { url });
  await sleep(parseInt(waitMs, 10));
  const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true }, 30000);
  writeFileSync(out, Buffer.from(shot.result.data, 'base64'));
  console.log('已截图:', out);
} catch (e) {
  console.error('截图失败:', e.message);
  process.exitCode = 1;
} finally {
  try { ws.close(); } catch {}
  chrome.kill();
  await sleep(200);
  process.exit();
}
