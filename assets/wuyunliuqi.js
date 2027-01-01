/* ===== 五运六气模块 v2（真太阳时 + 农历 + 日柱时柱）===== */
/* 依赖：assets/solarlunar.min.js（农历/干支/时辰） */
/* UMD 兼容：浏览器 global 挂载时实际对象在 .default 里 */
if (typeof solarLunar !== 'undefined' && solarLunar && solarLunar.default && !solarLunar.solar2lunar) { solarLunar = solarLunar.default; }
const _wyStems = ['甲','乙','丙','丁','戊','己','庚','辛','壬','癸'];
const _wyBranches = ['子','丑','寅','卯','辰','巳','午','未','申','酉','戌','亥'];
const _wyYun = { '甲':'土','己':'土','乙':'金','庚':'金','丙':'水','辛':'水','丁':'木','壬':'木','戊':'火','癸':'火' };
const _wyYY = { '甲':'太过','丙':'太过','戊':'太过','庚':'太过','壬':'太过','乙':'不及','丁':'不及','辛':'不及','癸':'不及','己':'不及' };
const _wySuiqi = { '子':'少阴君火','午':'少阴君火','丑':'太阴湿土','未':'太阴湿土',
  '寅':'少阳相火','申':'少阳相火','卯':'阳明燥金','酉':'阳明燥金',
  '辰':'太阳寒水','戌':'太阳寒水','巳':'厥阴风木','亥':'厥阴风木' };
const _wyZaiquan = { '少阴君火':'阳明燥金','太阴湿土':'太阳寒水','少阳相火':'厥阴风木',
  '阳明燥金':'少阴君火','太阳寒水':'太阴湿土','厥阴风木':'少阳相火' };
const _wyZang = { '土':'脾','金':'肺','水':'肾','木':'肝','火':'心' };
const _wyTips = {
  '土': '脾喜燥恶湿，饮食少生冷甜腻，三餐规律；长夏尤防湿困。',
  '金': '肺喜润恶燥，防风寒感冒，秋冬润肺；戒烟少辛。',
  '水': '肾主藏精，冬季防寒保暖，节制房事，少熬夜。',
  '木': '肝喜条达，少怒少郁，保证睡眠（人卧血归于肝），忌过量饮酒。',
  '火': '心主血脉，午间小憩养心，夏季少出汗太过，清心寡欲。'
};
const _wyKeqi = ['厥阴风木','少阴君火','太阴湿土','少阳相火','阳明燥金','太阳寒水'];
const _wyZhuqi = ['厥阴风木','少阴君火','少阳相火','太阴湿土','阳明燥金','太阳寒水'];
/* 经度表：未收录城市自动按 120°E 处理 */
const _wyLonMap = { '北京':116.4,'上海':121.5,'广州':113.3,'深圳':114.1,'厦门':118.1,'福州':119.3,'杭州':120.2,'南京':118.8,
  '成都':104.1,'重庆':106.6,'西安':108.9,'武汉':114.3,'长沙':113.0,'郑州':113.6,'济南':117.0,'青岛':120.4,
  '苏州':120.6,'天津':117.2,'沈阳':123.4,'哈尔滨':126.5,'昆明':102.7,'贵阳':106.7,'南宁':108.4,'海口':110.3,
  '兰州':103.8,'乌鲁木齐':87.6,'拉萨':91.1,'银川':106.3,'西宁':101.8,'呼和浩特':111.7,'太原':112.5,'石家庄':114.5,'合肥':117.3,'南昌':115.9 };

function _wyGanzhi(year) {
  return { stem: _wyStems[(year - 4) % 10], branch: _wyBranches[(year - 4) % 12] };
}
function _wyKeqiOf(date, sitian) { return sitian; }

/* 干支序号 → 60 甲子：甲子=0 */
function _wyJiazi(stemIdx, branchIdx) {
  for (let k = 0; k < 60; k++) {
    if (k % 10 === stemIdx && k % 12 === branchIdx) return k;
  }
  return 0;
}
function _wyJiaziName(idx) {
  const s = _wyStems[idx % 10], b = _wyBranches[idx % 12];
  return s + b;
}

/* 真太阳时：输入本地（北京时间）Date + 出生地点，返回 {date: 校正后Date, desc: 说明} */
function _wyTrueSolar(d, place) {
  const lon = _wyLonMap[place];
  if (!lon) return { date: d, desc: place ? ('未收录「' + place + '」经度，按东经120°计算') : '未填出生地点，按北京时间计算', minutes: 0 };
  const corrMin = Math.round((lon - 120) * 4); /* 经度差 × 4 分钟 */
  const ms = d.getTime() + corrMin * 60000;
  const dir = corrMin >= 0 ? '+' : '-';
  return {
    date: new Date(ms),
    desc: place + '（东经 ' + lon + '°）：北京时间 ' + (corrMin >= 0 ? '+' : '') + corrMin + ' 分钟',
    minutes: corrMin
  };
}

function openWuyun() {
  if (!CUR.patient) { _ptModal('☯ 五运六气', '<p class="hint">请先选择患者</p>'); return; }
  WY_HIST = []; WY_CUR_ID = 0; WY_CMP_SEL = []; WY_HIST_OPEN = false;
  const html = _wyHtml();
  _ptModal('☯ 五运六气 - ' + (CUR.patient.name || ''), html);
  wyPreview();
  wyLoadHist(true);
}

function _wyHtml() {
  if (!CUR.patient) return '<p class="hint">请先选择患者</p>';
  const p = CUR.patient;
  /* 出生信息：优先身份证 7-14 位，其次病历 birthdate，再次年龄推算 */
  let idBirth = '';
  const idc = String(p.id_card || '').replace(/\D/g, '');
  if (idc.length === 18) idBirth = idc.slice(6, 10) + '-' + idc.slice(10, 12) + '-' + idc.slice(12, 14);
  if (!idBirth && p.birthdate) idBirth = String(p.birthdate).slice(0, 10);
  const age = parseInt(String(p.age || '').replace(/\D/g, ''), 10) || 0;
  const now = new Date();
  if (!idBirth && age > 0 && age < 120) {
    const y = now.getFullYear() - age;
    idBirth = y + '-01-01'; /* 年龄推算默认 1 月 1 日，页面可改 */
  }
  const html = `
    <div class="card" style="margin-bottom:10px">
      <h3>出生信息（用于排盘）</h3>
      <div class="body" style="font-size:13px">
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <label>出生日期 <input id="wyBirth" type="date" value="${idBirth}" onchange="wyPreview()" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit"></label>
          <label>历法 <select id="wyCal" onchange="wyPreview()" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <option value="lunar" selected>农历</option><option value="solar">公历</option></select></label>
          <label>出生时辰 <select id="wyHour" onchange="wyPreview()" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <option value="">未知</option>
            ${['早子(0-1)','丑(1-3)','寅(3-5)','卯(5-7)','辰(7-9)','巳(9-11)','午(11-13)','未(13-15)','申(15-17)','酉(17-19)','戌(19-21)','亥(21-23)','晚子(23-24)'].map((t,i)=>`<option value="${i}">${t}时</option>`).join('')}
          </select></label>
          <label>出生地点 <input id="wyPlace" placeholder="如：厦门" list="wyCities" oninput="wyPreview()" style="width:80px;padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <datalist id="wyCities">${Object.keys(_wyLonMap).map(c=>`<option value="${c}">`).join('')}</datalist>
          </label>
        </div>
        <div id="wyTrue" style="color:#666;margin-top:6px;font-size:12px">真太阳时：填写出生地点后按经度估算（每经度差 1° ≈ 4 分钟）</div>
        <div id="wyLunar" style="color:#888;margin-top:2px;font-size:12px"></div>
        <div style="margin-top:10px;text-align:center;display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
          <button class="btn primary" onclick="wyCalc()" style="padding:8px 28px;font-size:14px">☰ 开始测算</button>
          <button class="btn" onclick="wyDetail()" style="padding:8px 20px;font-size:14px;background:#b26a00;color:#fff;border:none">📜 五运六气详细测算</button>
        </div>
        <div class="hint" style="font-size:11px;color:#999;margin-top:6px;text-align:center">点击测算会自动保存出生信息与本次排盘；再次打开直接读取最近一次，重新测算会新增一条历史</div>
      </div>
    </div>
    <div id="wyHist"></div>
    <div id="wyCmp"></div>
    <div id="wyResult"></div>
    <div id="wyDetail"></div>`;
  return html;
}

function wySuggest() {
  /* 占位：datalist 已提供城市联想 */
}

function wyCalc() {
  const box = document.getElementById('wyResult');
  const r = _wyResolve();
  if (!r || r.error) { if (box) box.innerHTML = '<p class="hint">' + _wyEsc((r && r.error) || '请先填写出生信息') + '</p>'; return; }
  if (!box) return;
  box.innerHTML = '<p class="hint">☰ 正在排盘…</p>';
  const fd = new FormData();
  fd.append('solar', r.solarDate);
  fd.append('time', r.clockTime);
  fd.append('lon', r.lon);
  fd.append('sex', r.sex);
  fetch(A + 'bazi_paipan', { method: 'POST', body: fd })
    .then(res => res.json())
    .then(j => {
      if (!j.ok) { box.innerHTML = '<p class="hint">' + _wyEsc(j.error || '排盘失败') + '</p>'; return; }
      box.innerHTML = renderPan(j.pan, r.birth, r.cal, r.place, r.hourIdx, r.solarDate);
      wySaveRecord({ birth: r.birth, cal: r.cal, hourIdx: r.hourIdx, place: r.place, solarDate: r.solarDate, clockTime: r.clockTime, lon: r.lon, sex: r.sex, pan: j.pan });
    })
    .catch(e => { box.innerHTML = '<p class="hint">网络异常：' + _wyEsc(e.message) + '</p>'; });
}

function renderPan(p, birth, cal, place, hourIdx, solarDate) {
  const P = p.pillars;
  const SS = p.shi_shen || {};
  const CG = p.canggan || {};
  const NY = p.nayin || {};
  const SH = p.shensha || {};
  const DY = p.dayun || { list: [] };

  const dayGanIdx = '甲乙丙丁戊己庚辛壬癸'.indexOf(P.day[0]);
  function css(cang) {
    const G = '甲乙丙丁戊己庚辛壬癸';
    const oi = G.indexOf(cang);
    const dw = Math.floor(dayGanIdx / 2), ow = Math.floor(oi / 2);
    const dy = dayGanIdx % 2 === 0, oy = oi % 2 === 0;
    let rel;
    if (ow === dw) rel = '比';
    else if (ow === (dw + 1) % 5) rel = '食';
    else if (ow === (dw + 4) % 5) rel = '印';
    else if (ow === (dw + 2) % 5) rel = '财';
    else rel = '官';
    const names = {'比':['比肩','劫财'],'食':['食神','伤官'],'财':['偏财','正财'],'官':['七杀','正官'],'印':['偏印','正印']};
    return names[rel][dy === oy ? 0 : 1];
  }

  const kw = (SH.kongwang || []).join('/');
  const nyDay = NY.day + (kw && (SH.kongwang || []).includes(P.day[1]) ? ' (空亡)' : '');
  const lunarStr = cal === 'lunar' ? '农历 ' + birth : '公历 ' + solarDate;
  const gzLabel = p.sex === '男' ? '乾造' : '坤造';
  const topLine = (CUR.patient && CUR.patient.name ? CUR.patient.name + ' ' : '') + gzLabel + ' · ' + lunarStr + ' ' + p.time;

  const cols = [
    { label: '年柱', gan: P.year[0], zhi: P.year[1], ss: SS.year, cg: CG.year, ny: NY.year },
    { label: '月柱', gan: P.month[0], zhi: P.month[1], ss: SS.month, cg: CG.month, ny: NY.month },
    { label: '日柱', gan: P.day[0], zhi: P.day[1], ss: '日干', cg: CG.day, ny: nyDay, isDay: true },
    { label: '时柱', gan: P.hour[0], zhi: P.hour[1], ss: SS.hour, cg: CG.hour, ny: NY.hour }
  ];

  const now = new Date();
  const nowYearRef = now.getFullYear();
  const dyCols = DY.list || [];
  const birthYear = parseInt(p.solar.slice(0, 4), 10);
  const LJ = p.liunian || [];

  /* 统一 8 列网格：左标签列 + 8 个等宽列。四柱每柱跨 2 列，大运每柱 1 列，流年每运 1 列 → 上下同宽对齐 */
  const N = 8;
  const rowG = `display:grid;grid-template-columns:52px repeat(${N},minmax(0,1fr));align-items:center;width:100%;box-sizing:border-box`;
  const lab = 'color:#666;font-weight:bold;font-size:12px;white-space:nowrap;padding:2px 0';
  const cell = 'text-align:center;min-width:0;padding:1px 2px;overflow:hidden';
  const wxC = ch => {
    if ('甲乙寅卯'.indexOf(ch) >= 0) return '#2e7d32';
    if ('丙丁巳午'.indexOf(ch) >= 0) return '#c62828';
    if ('庚辛申酉'.indexOf(ch) >= 0) return '#1e5aa8';
    if ('壬癸亥子'.indexOf(ch) >= 0) return '#222222';
    return '#8d6e3a';
  };
  const ssC = s => {
    if (/官|杀/.test(s)) return '#8d6e3a';
    if (/财/.test(s)) return '#c62828';
    if (/食|伤/.test(s)) return '#2e7d32';
    if (/印/.test(s)) return '#6a1b9a';
    return '#1e5aa8';
  };

  const rows = [];

  /* 1. 乾造/坤造 + 四柱纳音 */
  rows.push(`<div style="${rowG}">
    <div style="${lab}">${gzLabel}：</div>
    ${cols.map(c => `<div style="${cell};grid-column:span 2;font-size:12px;color:#8d6e3a;font-weight:600">${c.ny}</div>`).join('')}
  </div>`);

  /* 2. 十神 */
  rows.push(`<div style="${rowG}">
    <div style="${lab}"></div>
    ${cols.map(c => `<div style="${cell};grid-column:span 2;font-size:13px;color:#333;font-weight:600;padding:2px 0">${c.ss}</div>`).join('')}
  </div>`);

  /* 3. 天干大字 */
  rows.push(`<div style="${rowG}">
    <div style="${lab}"></div>
    ${cols.map(c => `<div style="${cell};grid-column:span 2;font-size:30px;font-weight:700;line-height:1.15;color:${wxC(c.gan)}">${c.gan}</div>`).join('')}
  </div>`);

  /* 4. 地支大字 */
  rows.push(`<div style="${rowG}">
    <div style="${lab}"></div>
    ${cols.map(c => `<div style="${cell};grid-column:span 2;font-size:30px;font-weight:700;line-height:1.15;color:${wxC(c.zhi)}">${c.zhi}</div>`).join('')}
  </div>`);

  /* 5. 藏干（五行色 + 括号内十神按类着色） */
  rows.push(`<div style="${rowG};align-items:start">
    <div style="${lab}"></div>
    ${cols.map(c => `<div style="${cell};grid-column:span 2;font-size:12px;line-height:1.55;padding:2px 0">${(c.cg || []).map(g => `<div style="white-space:nowrap"><span style="color:${wxC(g)};font-weight:700">${g}</span> <span style="font-size:11px;color:${ssC(css(g))}">${css(g)}</span></div>`).join('')}</div>`).join('')}
  </div>`);

  /* 6. 长生 */
  rows.push(`<div style="${rowG}">
    <div style="${lab}">长生：</div>
    ${['year','month','day','hour'].map(k => `<div style="${cell};grid-column:span 2;font-size:12px;color:#333">${(p.changsheng || {})[k] || '—'}</div>`).join('')}
  </div>`);

  /* 7. 空亡 */
  rows.push(`<div style="${rowG}">
    <div style="${lab}">空亡：</div>
    ${['year','month','day','hour'].map(k => `<div style="${cell};grid-column:span 2;font-size:12px;color:#333">${((p.kongwang_each || {})[k] || []).join('')}</div>`).join('')}
  </div>`);

  const hasDy = dyCols.length > 0;

  return `
    <div class="card" style="margin-bottom:10px">
      <div style="padding:10px;border-bottom:1px solid var(--line,#eee)">
        <div style="font-size:14px;font-weight:bold">${topLine}</div>
        <div style="font-size:12px;color:#666;margin-top:4px">真太阳时 ${p.zhen} · ${p.shichen}${p.tight ? ' · <span style=\'color:#c62828\'>压线险</span>' : ''} · 排盘 ${nowYearRef}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}</div>
      </div>
      <div style="overflow-x:auto;padding:8px 10px 10px">
        <div style="min-width:430px">
          ${rows.join('')}
          ${hasDy ? `
          <div style="${rowG};border-top:1px solid #e6e6e6;margin-top:6px;padding-top:4px">
            <div style="${lab}">大运：</div>
            ${dyCols.map(d => `<div style="${cell};font-size:15px;font-weight:700;color:#222">${d.gz}</div>`).join('')}
          </div>
          <div style="${rowG}">
            <div style="${lab}">实岁：</div>
            ${dyCols.map(d => `<div style="${cell};font-size:11px;color:#444;padding:2px 0">${d.start + 1}</div>`).join('')}
          </div>
          <div style="${rowG}">
            <div style="${lab}">农历：</div>
            ${dyCols.map(d => `<div style="${cell};font-size:11px;color:#444;padding:2px 0">${d.year || (birthYear + d.start)}</div>`).join('')}
          </div>
          ${LJ.length ? `
          <div style="${rowG};border-top:1px solid #e6e6e6;margin-top:6px;padding-top:4px">
            <div style="${lab}">流年：</div>
            ${LJ.map(L => `<div style="${cell};font-size:12px;font-weight:600;color:#222;padding:2px 0;white-space:nowrap">${L.list[0] || ''}</div>`).join('')}
          </div>
          ${Array.from({ length: 9 }, (_, r) => `<div style="${rowG}">
            <div style="${lab};color:#c62828;padding-left:2px">${r + 2}</div>
            ${LJ.map(L => `<div style="${cell};font-size:12px;color:#222;padding:2px 0;white-space:nowrap">${L.list[r + 1] || ''}</div>`).join('')}
          </div>`).join('')}
          ` : ''}
          ` : ''}
        </div>
      </div>
    </div>
    ${yunqiHtml(p.yunqi)}
    ${ssListHtml(SH)}
    <p class="hint" style="font-size:11px;color:#999;margin-top:8px">按真太阳时校正（施宣赫【太素八部】p18–21）；大运起运岁数为简化口径（每10年一运），传统术数仅供参考。</p>`;
}

function wyWxC(ch) {
  if ('甲乙寅卯'.indexOf(ch) >= 0) return '#2e7d32';
  if ('丙丁巳午'.indexOf(ch) >= 0) return '#c62828';
  if ('庚辛申酉'.indexOf(ch) >= 0) return '#1e5aa8';
  if ('壬癸亥子'.indexOf(ch) >= 0) return '#222222';
  return '#8d6e3a';
}

function yunqiHtml(yq) {
  if (!yq || !yq.birth || !yq.current) return '';
  const b = yq.birth, c = yq.current;
  const esc = s => String(s == null ? '' : s).replace(/[&<>]/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[m]));
  const chip = (k, v) => `<span style="display:inline-block;background:#f6f8f5;border:1px solid #e3e9e0;border-radius:4px;padding:1px 6px;margin:2px 4px 2px 0;font-size:12px;white-space:nowrap"><span style="color:#888">${k}</span> <b style="color:#222">${esc(v)}</b></span>`;
  const secH = 'font-weight:700;font-size:13px;color:#2e7d32;margin:8px 0 3px;padding-left:6px;border-left:3px solid #2e7d32';
  const label = 'color:#777;font-weight:600';
  const triBox = tri => `<div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:4px;margin:4px 0">${tri.map(t => `<div style="border:1px solid #e3e9e0;border-radius:5px;padding:3px 4px;text-align:center;background:#fafcfa"><div style="font-size:11px;color:#888">${esc(t.role)} · ${esc(t.tag)}</div><div style="font-size:12px;font-weight:700;color:${wyWxC(t.wx)}">${esc(t.wx)} — ${esc(t.org)}</div></div>`).join('')}</div>`;
  const bq = b.qiwei ? `<div><span style="${label}">出生气位：</span>${esc(b.qiwei.name)} · 主气 <b>${esc(b.qiwei.zhu)}</b> · 客气 <b>${esc(b.qiwei.ke)}</b>（${esc(b.qiwei.relation)}）</div>` : '';
  const bal = b.balance || {};
  return `
    <div class="card" style="margin-bottom:10px">
      <h3 style="font-size:14px;padding:8px 10px 0">五运六气 · 体质与身体情况 <span style="font-weight:400;font-size:11px;color:#999">（毛小妹思路）</span></h3>
      <div style="padding:4px 10px 10px;font-size:12px;line-height:1.75;color:#333">
        <div style="${secH}">一、先天运气（出生年 ${esc(b.gz)}）· ${esc(b.suiyun.type)}</div>
        <div>
          ${chip('岁运', b.suiyun.label)}
          ${chip('司天（上半年）', b.sitian.qi + ' · ' + b.sitian.xing)}
          ${chip('在泉（下半年）', b.zaiquan.qi + ' · ' + b.zaiquan.xing)}
          ${chip('病性', b.bixing)}
        </div>
        <div style="margin-top:3px"><span style="${label}">六气扶抑：</span>司天${esc(bal.sitian_note)}；在泉${esc(bal.zaiquan_note)} → <b>${esc(bal.level)}</b></div>
        <div style="margin-top:4px"><span style="${label}">平衡三角（定位）：</span></div>
        ${triBox(b.triangle || [])}
        <div><span style="${label}">体质特点：</span>${esc(b.desc)}</div>
        ${bq}
        <div style="margin-top:8px;padding-top:6px;border-top:1px dashed #e5e5e5">
          <div style="${secH}">二、${esc(yq.cur_year)} 年流年运气 <span style="font-weight:400;font-size:11px;color:#999">${esc(c.gz)}年 · 岁首以立春为界</span></div>
          <div>
            ${chip('岁运', c.suiyun.label)}
            ${chip('司天（上半年）', c.sitian.qi + ' · ' + c.sitian.xing)}
            ${chip('在泉（下半年）', c.zaiquan.qi + ' · ' + c.zaiquan.xing)}
            ${chip('病性', c.bixing)}
          </div>
          <div style="margin-top:3px"><span style="${label}">流年压力脏腑：</span>${esc((c.pressure_org || (c.triangle || []).map(t => t.org)).join('、'))}</div>
        </div>
        <div style="margin-top:3px"><span style="${label}">与先天短板交集：</span><b style="color:#c62828">${esc((c.focus_org || []).join('、') || '—')}</b> → 今年重点防护</div>
        <div style="margin-top:3px"><span style="${label}">易见不适：</span>${esc((c.focus_symptoms || []).join('；'))}</div>
        <div style="margin-top:4px"><span style="${label}">调护参考：</span></div>
        <ul style="margin:2px 0 0 16px;padding:0">${(c.advice || []).map(a => `<li style="margin:1px 0">${esc(a)}</li>`).join('')}</ul>
        <div class="hint" style="font-size:11px;color:#999;margin-top:6px">按毛小妹《五运六气体质学》“出生年运气禀赋（定位/定性）+ 当年运气叠加”推演；仅供体质调护参考，不构成诊断，须四诊合参。</div>
      </div>
    </div>`;
}

function ssListHtml(SH) {
  const ssList = [];
  if (SH.tianren && SH.tianren.length) ssList.push('天乙贵人(' + SH.tianren.join('/') + ')');
  if (SH.yangren) ssList.push('羊刃(' + SH.yangren + ')');
  if (SH.yima) ssList.push('驿马(' + SH.yima + ')');
  if (SH.kuigang) ssList.push('魁罡');
  if (SH.huagai) ssList.push('华盖(' + SH.huagai + ')');
  if (SH.kongwang && SH.kongwang.length) ssList.push('空亡(' + SH.kongwang.join('/') + ')');
  return `<div class="card" style="margin-bottom:10px">
    <h3>神煞</h3>
    <div class="body" style="font-size:13px;line-height:1.9">
      ${ssList.length ? ssList.map(s => '<div>· ' + s + '</div>').join('') : '<div class="hint">四柱未见明显神煞</div>'}
    </div>
  </div>`;
}

/* ===== 测算记录：点击测算即保存；复开自动读取最近一次；历史保留可回看 ===== */
var WY_HIST = [];    /* 当前患者历史列表（元数据，不含 pan） */
var WY_CUR_ID = 0;   /* 正在查看的记录 id */
var _wyHourNames = ['早子', '丑', '寅', '卯', '辰', '巳', '午', '未', '申', '酉', '戌', '亥', '晚子'];

function _wyEsc(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
function _wyHourText(v) {
  if (v === '' || v == null) return '时辰未知';
  const i = parseInt(v, 10);
  if (isNaN(i) || i < 0 || i > 12) return '时辰未知';
  const seg = i === 0 ? '0-1' : (i === 12 ? '23-24' : (i * 2 - 1) + '-' + (i * 2 + 1));
  return _wyHourNames[i] + '时(' + seg + ')';
}
function _wyHourClock(h) {
  if (h === '' || h == null) return '12:00';
  const idx = parseInt(h, 10);
  if (isNaN(idx)) return '12:00';
  const start = idx === 0 ? 0 : idx === 12 ? 23 : idx * 2 - 1;
  return String(start).padStart(2, '0') + ':30';
}

/* 出生信息预览：农历↔公历 + 真太阳时（只提示，不改输入） */
function wyPreview() {
  const $ = id => document.getElementById(id);
  const birth = $('wyBirth') ? $('wyBirth').value : '';
  const cal = $('wyCal') ? $('wyCal').value : 'lunar';
  const h = $('wyHour') ? $('wyHour').value : '';
  const place = ($('wyPlace') && $('wyPlace').value.trim()) || '';
  const tEl = $('wyTrue'), lEl = $('wyLunar');
  if (lEl) {
    if (!birth) lEl.textContent = '';
    else if (cal === 'lunar') {
      const parts = birth.split('-').map(Number);
      let s = null;
      try { s = solarLunar.lunar2solar(parts[0], parts[1], parts[2]); } catch (e) { s = null; }
      lEl.textContent = (s && s.cYear)
        ? ('农历 ' + birth + ' → 公历 ' + s.cYear + '-' + String(s.cMonth).padStart(2, '0') + '-' + String(s.cDay).padStart(2, '0') + ' · ' + _wyHourText(h))
        : '农历日期无效，请检查年份/闰月';
    } else {
      lEl.textContent = '公历 ' + birth + ' · ' + _wyHourText(h);
    }
  }
  if (tEl) {
    const base = '真太阳时：';
    const clock = _wyHourClock(h);
    if (!place) { tEl.textContent = base + '未填出生地点，按北京时间 ' + clock + ' 计算'; return; }
    const lon = _wyLonMap[place];
    if (!lon) { tEl.textContent = base + '未收录「' + place + '」经度，按东经 120°（北京时间 ' + clock + '）计算'; return; }
    const corr = Math.round((lon - 120) * 4);
    const total = parseInt(clock.slice(0, 2), 10) * 60 + parseInt(clock.slice(3), 10) + corr;
    const t = ((total % 1440) + 1440) % 1440;
    const trueClock = String(Math.floor(t / 60)).padStart(2, '0') + ':' + String(t % 60).padStart(2, '0');
    tEl.textContent = base + '北京时间 ' + clock + ' → ' + trueClock + '（' + place + ' 东经 ' + lon + '°：' + (corr >= 0 ? '+' : '') + corr + ' 分钟）';
  }
}

function _wyPid() { return (CUR.patient && Number(CUR.patient.id)) || 0; }

/* 拉取历史列表；autoRender=true 时自动打开最近一条（复开直接看到上次结果） */
function wyLoadHist(autoRender) {
  const pid = _wyPid();
  if (!pid) {
    const box = document.getElementById('wyHist');
    if (box) box.innerHTML = '';
    return;
  }
  fetch(A + 'wuyun_list&patient_id=' + pid)
    .then(r => r.json())
    .then(j => {
      WY_HIST = (j && j.records) || [];
      wyRenderHist();
      const res = document.getElementById('wyResult');
      if (autoRender && WY_HIST.length && res && !res.innerHTML.trim()) {
        wyOpenHist(WY_HIST[0].id, true);
      }
    })
    .catch(() => {});
}

var WY_CMP_SEL = [];    /* 勾选待对比的纪录 id（最多 2 条） */
var WY_HIST_OPEN = false; /* 历史超过 5 条是否展开全部 */

function wyRenderHist() {
  const box = document.getElementById('wyHist');
  if (!box) return;
  if (!WY_HIST.length) { box.innerHTML = ''; return; }
  /* 旧的勾选可能含已删记录，清掉无效 id，保持顺序稳定 */
  WY_CMP_SEL = WY_CMP_SEL.filter(id => WY_HIST.some(r => Number(r.id) === Number(id)));
  const showN = WY_HIST_OPEN ? WY_HIST.length : 5;
  const rows = WY_HIST.slice(0, showN).map(r => {
    const rid = Number(r.id);
    const act = rid === Number(WY_CUR_ID);
    const sel = WY_CMP_SEL.indexOf(rid) >= 0;
    const calTxt = (r.cal === 'solar' ? '公历 ' : '农历 ') + r.birth;
    const meta = [calTxt, _wyHourText(r.hour_idx), r.place || ''].filter(Boolean).join(' · ');
    return `<div onclick="wyOpenHist(${rid})" title="点击查看这次测算" style="display:flex;align-items:center;gap:6px;padding:5px 8px;border-radius:6px;cursor:pointer;margin:3px 0;border:1px solid ${act ? '#2e7d32' : '#e6e6e6'};background:${act ? '#f2f8f2' : '#fff'};font-size:12px">
      <input type="checkbox" ${sel ? 'checked' : ''} onclick="event.stopPropagation()" onchange="wyPickCmp(${rid}, this.checked)" title="勾选两条用于对比" style="flex:none;width:14px;height:14px;min-width:0;margin:0;padding:0;cursor:pointer">
      <span style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><b>${_wyEsc(String(r.created_at || '').slice(0, 16))}</b> · ${_wyEsc(meta)}${r.uname ? ' · ' + _wyEsc(r.uname) : ''}</span>
      <span style="flex:none;color:${act ? '#2e7d32' : '#888'};font-weight:${act ? 700 : 400}">${act ? '当前' : '查看'}</span>
      <span onclick="wyDelHist(${rid}, event)" title="删除这条记录" style="flex:none;color:#bbb;padding:0 2px;font-size:14px;line-height:1">✕</span></div>`;
  }).join('');
  const more = WY_HIST.length > 5
    ? `<button class="btn gray sm" style="padding:1px 8px;font-size:11px" onclick="WY_HIST_OPEN=!WY_HIST_OPEN;wyRenderHist()">${WY_HIST_OPEN ? '收起' : '展开全部（' + WY_HIST.length + ' 条）'}</button>`
    : '';
  const cmpBtn = `<button class="btn sm ${WY_CMP_SEL.length === 2 ? 'primary' : 'gray'}" style="padding:1px 8px;font-size:11px;${WY_CMP_SEL.length === 2 ? '' : 'opacity:.55'}" ${WY_CMP_SEL.length === 2 ? '' : 'disabled'} onclick="wyDoCompare()">对比所选（${WY_CMP_SEL.length}/2）</button>`;
  const clearBtn = WY_CMP_SEL.length
    ? `<button class="btn gray sm" style="padding:1px 8px;font-size:11px" onclick="WY_CMP_SEL=[];wyRenderHist()">清空勾选</button>` : '';
  box.innerHTML = `<div class="card" style="margin-bottom:10px">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;padding:8px 10px 0">
      <div style="font-size:14px;font-weight:700">测算历史 <span style="font-weight:400;font-size:11px;color:#999">共 ${WY_HIST.length} 次 · 点击回看，重新测算会新增一条；勾选两条可对比</span></div>
      <div style="display:flex;align-items:center;gap:6px">${clearBtn}${cmpBtn}${more}</div>
    </div>
    <div style="padding:6px 10px 10px;max-height:${WY_HIST_OPEN ? 'none' : '160px'};overflow:auto">${rows}</div></div>`;
}

function wyPickCmp(id, on) {
  id = Number(id);
  if (on) {
    if (WY_CMP_SEL.indexOf(id) < 0) WY_CMP_SEL.push(id);
    if (WY_CMP_SEL.length > 2) WY_CMP_SEL.shift(); /* 最多两条：再勾新的挤掉最早勾的 */
  } else {
    WY_CMP_SEL = WY_CMP_SEL.filter(x => x !== id);
  }
  wyRenderHist();
}

function wyCloseCmp() {
  const box = document.getElementById('wyCmp');
  if (box) box.innerHTML = '';
}

/* 删除一条历史记录（确认后删除；删的是当前查看的且还有别的 → 自动打开最新一条） */
function wyDelHist(id, ev) {
  if (ev) { ev.stopPropagation(); ev.preventDefault(); }
  const r = WY_HIST.find(x => Number(x.id) === Number(id));
  if (!r) return;
  const label = String(r.created_at || '').slice(0, 16) + ' ' + (r.cal === 'solar' ? '公历 ' : '农历 ') + r.birth;
  if (!confirm('删除这条测算记录？\n' + label + '\n删除后不可恢复。')) return;
  const pid = _wyPid();
  const fd = new FormData();
  fd.append('patient_id', pid);
  fd.append('id', id);
  fetch(A + 'wuyun_del', { method: 'POST', body: fd })
    .then(res => res.json())
    .then(j => {
      if (!j || !j.ok) { alert((j && j.error) || '删除失败'); return; }
      WY_CMP_SEL = WY_CMP_SEL.filter(x => Number(x) !== Number(id));
      WY_HIST = WY_HIST.filter(x => Number(x.id) !== Number(id));
      if (WY_CMP_SEL.length < 2) wyCloseCmp();
      if (Number(id) === Number(WY_CUR_ID)) {
        WY_CUR_ID = 0;
        if (WY_HIST.length) { wyRenderHist(); wyOpenHist(WY_HIST[0].id, true); }
        else {
          const res = document.getElementById('wyResult');
          if (res) res.innerHTML = '<p class="hint">该患者暂无测算记录，填写出生信息后点击「开始测算」。</p>';
          wyRenderHist();
        }
      } else {
        wyRenderHist();
      }
    })
    .catch(() => alert('网络异常，删除失败'));
}

/* 取一条记录的关键字段做对比行 */
function _wyCmpRows(rec, pan) {
  const P = pan.pillars || {}, SS = pan.shi_shen || {}, YQ = pan.yunqi || {};
  const b = YQ.birth || {}, c = YQ.current || {};
  const calTxt = (rec.cal === 'solar' ? '公历 ' : '农历 ') + rec.birth;
  const pil = k => P[k] || '—';
  return [
    ['记录时间', String(rec.created_at || '').slice(0, 16)],
    ['测算人', rec.uname || '—'],
    ['出生信息', calTxt + ' ' + _wyHourText(rec.hour_idx) + (rec.place ? ' · ' + rec.place : '')],
    ['公历 / 排盘', (rec.solar || '—') + ' ' + (rec.clock || '')],
    ['性别', rec.sex === 'female' ? '女（坤造）' : '男（乾造）'],
    ['四柱', [pil('year'), pil('month'), pil('day'), pil('hour')].join(' ')],
    ['十神', [SS.year || '—', SS.month || '—', '日干', SS.hour || '—'].join(' ')],
    ['先天岁运', b.suiyun ? (b.suiyun.label + '（' + b.suiyun.type + '）') : '—'],
    ['先天司天 / 在泉', (b.sitian && b.zaiquan) ? (b.sitian.qi + ' / ' + b.zaiquan.qi) : '—'],
    ['先天病性', b.bixing || '—'],
    ['六气扶抑', (b.balance && b.balance.level) || '—'],
    ['流年岁运', c.gz ? (c.gz + ' ' + (c.suiyun ? c.suiyun.label : '')) : '—'],
    ['流年司天 / 在泉', (c.sitian && c.zaiquan) ? (c.sitian.qi + ' / ' + c.zaiquan.qi) : '—'],
    ['流年病性', c.bixing || '—'],
    ['流年重点脏腑', (c.focus_org || []).join('、') || '—']
  ];
}

/* 对比勾选的两条排盘：逐项并排，差异项黄色高亮 */
function wyDoCompare() {
  if (WY_CMP_SEL.length !== 2) return;
  const ids = WY_CMP_SEL.slice();
  const pid = _wyPid();
  const get = id => fetch(A + 'wuyun_get&id=' + id + '&patient_id=' + pid).then(r => r.json());
  Promise.all([get(ids[0]), get(ids[1])]).then(([ja, jb]) => {
    const box = document.getElementById('wyCmp');
    if (!box) return;
    if (!ja || !ja.ok || !jb || !jb.ok) { alert('读取记录失败'); return; }
    const A1 = ja.record, B1 = jb.record;
    const ra = _wyCmpRows(A1, ja.pan), rb = _wyCmpRows(B1, jb.pan);
    const rows = ra.map((x, i) => {
      const l = x[1], r = rb[i] ? rb[i][1] : '';
      const diff = l !== r;
      const td = (v, key) => `<td style="padding:3px 6px;border:1px solid #eee;${diff ? 'background:#fff3c4;font-weight:600' : ''}">${_wyEsc(v)}</td>`;
      return `<tr><td style="padding:3px 6px;border:1px solid #eee;color:#777;white-space:nowrap;background:#fafafa">${_wyEsc(x[0])}</td>${td(l, true)}${td(r, true)}</tr>`;
    }).join('');
    const th = (rec, tag) => `<th style="padding:4px 6px;border:1px solid #eee;background:#f6f8f5;text-align:left;font-size:12px">${tag} · ${_wyEsc(String(rec.created_at || '').slice(0, 16))}</th>`;
    box.innerHTML = `<div class="card" style="margin-bottom:10px">
      <div style="display:flex;align-items:center;justify-content:space-between;padding:8px 10px 0">
        <div style="font-size:14px;font-weight:700">两次排盘对比 <span style="font-weight:400;font-size:11px;color:#999">黄色为差异项</span></div>
        <button class="btn gray sm" style="padding:1px 8px;font-size:11px" onclick="wyCloseCmp()">关闭对比</button>
      </div>
      <div style="padding:6px 10px 10px;overflow:auto">
        <table style="border-collapse:collapse;width:100%;font-size:12px">
          <tr><th style="padding:4px 6px;border:1px solid #eee;background:#f6f8f5;text-align:left;width:92px">项目</th>${th(A1, 'A')}${th(B1, 'B')}</tr>
          ${rows}
        </table>
        <div class="hint" style="font-size:11px;color:#999;margin-top:4px">左右顺序按勾选先后；仅对比关键项（出生信息 / 四柱 / 十神 / 五运六气 / 流年重点），完整排盘请点对应记录查看。</div>
      </div></div>`;
    if (box.scrollIntoView) box.scrollIntoView({ block: 'nearest' });
  }).catch(() => alert('网络异常，读取记录失败'));
}

/* 把记录里的出生信息回填到表单 */
function wyFillForm(rec) {
  const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v == null ? '' : String(v); };
  set('wyBirth', rec.birth);
  set('wyCal', rec.cal === 'solar' ? 'solar' : 'lunar');
  set('wyHour', rec.hour_idx == null ? '' : rec.hour_idx);
  set('wyPlace', rec.place || '');
  wyPreview();
}

/* 打开某一条历史测算（silent=true 时不弹错，用于自动读取最近一条） */
function wyOpenHist(id, silent) {
  const pid = _wyPid();
  fetch(A + 'wuyun_get&id=' + id + '&patient_id=' + pid)
    .then(r => r.json())
    .then(j => {
      if (!j || !j.ok) { if (!silent) alert((j && j.error) || '读取测算记录失败'); return; }
      const r = j.record;
      WY_CUR_ID = Number(r.id) || 0;
      wyFillForm(r);
      const box = document.getElementById('wyResult');
      if (box) box.innerHTML = renderPan(j.pan, r.birth, r.cal === 'solar' ? 'solar' : 'lunar', r.place || '', r.hour_idx == null ? '' : String(r.hour_idx), r.solar);
      wyRenderHist();
    })
    .catch(() => { if (!silent) alert('网络异常，读取测算记录失败'); });
}

/* 保存一次测算（失败不打断排盘展示） */
function wySaveRecord(rec) {
  const pid = _wyPid();
  if (!pid) return;
  const fd = new FormData();
  fd.append('patient_id', pid);
  fd.append('birth', rec.birth);
  fd.append('cal', rec.cal);
  fd.append('hour_idx', rec.hourIdx);
  fd.append('place', rec.place);
  fd.append('solar', rec.solarDate);
  fd.append('clock', rec.clockTime);
  fd.append('lon', rec.lon);
  fd.append('sex', rec.sex);
  fd.append('pan', JSON.stringify(rec.pan));
  fetch(A + 'wuyun_save', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(j => {
      if (j && j.ok) { WY_CUR_ID = Number(j.id) || 0; wyLoadHist(false); }
      else if (window.console) console.warn('测算记录未保存：', (j && j.error) || '未知原因');
    })
    .catch(() => {});
}

/* ===== 五运六气详细测算（施宣赫【太素八部】· 一甲子逐年白话披露） ===== */
function _wyResolve() {
  const $ = id => document.getElementById(id);
  const birth = $('wyBirth') ? $('wyBirth').value : '';
  const cal = $('wyCal') ? $('wyCal').value : 'lunar';
  const hourIdx = $('wyHour') ? $('wyHour').value : '';
  const place = ($('wyPlace') && $('wyPlace').value.trim()) || '';
  const sex = CUR.patient && CUR.patient.gender === '女' ? 'female' : 'male';
  if (!birth) return { error: '请先填写出生日期' };
  let solarDate = birth;
  if (cal === 'lunar') {
    const parts = birth.split('-').map(Number);
    let s = null;
    try { s = solarLunar.lunar2solar(parts[0], parts[1], parts[2]); } catch (e) { s = null; }
    if (!s || !s.cYear) return { error: '农历日期无效，请检查年份/闰月' };
    solarDate = s.cYear + '-' + String(s.cMonth).padStart(2, '0') + '-' + String(s.cDay).padStart(2, '0');
  }
  let clockTime = '12:00';
  if (hourIdx !== '') {
    const idx = parseInt(hourIdx, 10);
    const start = idx === 0 ? 0 : idx === 12 ? 23 : idx * 2 - 1;
    clockTime = String(start).padStart(2, '0') + ':30';
  }
  const lon = _wyLonMap[place] || 120;
  return { birth, cal, hourIdx, place, sex, solarDate, clockTime, lon };
}

function wyDetail() {
  const $ = id => document.getElementById(id);
  const box = $('wyDetail');
  const r = _wyResolve();
  if (!r || r.error) { if (box) box.innerHTML = '<p class="hint">' + _wyEsc((r && r.error) || '请先填写出生信息') + '</p>'; return; }
  if (!box) return;
  box.innerHTML = '<div class="card"><div class="body" style="font-size:13px;color:#666">正在按施宣赫【太素八部】做详细测算（含一甲子 60 年逐年披露，约需 1–2 秒）…</div></div>';
  const fd = new FormData();
  fd.append('solar', r.solarDate); fd.append('time', r.clockTime);
  fd.append('lon', r.lon); fd.append('sex', r.sex);
  fetch(A + 'xiaming_detail', { method: 'POST', body: fd })
    .then(res => res.json())
    .then(j => {
      if (!j || !j.ok) { box.innerHTML = '<p class="hint">' + _wyEsc((j && j.error) || '详细测算失败') + '</p>'; return; }
      box.innerHTML = renderXiaming(j.detail, r);
      const boxEl = document.querySelector('#mPtTab .box');
      if (boxEl) boxEl.style.width = 'min(920px, 96vw)'; /* 详细报告内容多，弹窗加宽便于阅读 */
      if (box.scrollIntoView) box.scrollIntoView({ block: 'start' });
    })
    .catch(e => { box.innerHTML = '<p class="hint">网络异常：' + _wyEsc(e.message) + '</p>'; });
}

var _WY_JX_COLOR = { '吉': '#2e7d32', '偏吉': '#558b2f', '平': '#757575', '偏慎': '#e65100', '需留意': '#c62828' };

function renderXiaming(d, r) {
  if (!d || !d.base) return '<p class="hint">详细测算数据为空</p>';
  const E = _wyEsc;
  const base = d.base;
  const P = base.pillars || {}, SS = base.shishen || {}, CC = base.canggan || {}, NY = base.nayin || {};
  const CS = base.changsheng || {}, KW = (base.kongwang || []).join('/');
  const cols = [['year', '年柱'], ['month', '月柱'], ['day', '日柱'], ['hour', '时柱']];
  const cell = (v, ch) => `<td style="padding:3px 4px;border:1px solid #e6ebe5;text-align:center;font-size:12px">${ch ? `<span style="color:${wyWxC(v[0] || '')};font-weight:700">${E(v)}</span>` : E(v)}</td>`;
  const pillarTable = `
    <table style="border-collapse:collapse;width:100%;table-layout:fixed">
      <tr><td style="border:1px solid #e6ebe5;background:#f7faf6;font-size:11px;color:#888;padding:3px 4px">十神</td>${cols.map(([k]) => cell(SS[k] || '—')).join('')}</tr>
      <tr><td style="border:1px solid #e6ebe5;background:#f7faf6;font-size:11px;color:#888;padding:3px 4px">天干</td>${cols.map(([k]) => cell((P[k] || '')[0] || '—', true)).join('')}</tr>
      <tr><td style="border:1px solid #e6ebe5;background:#f7faf6;font-size:11px;color:#888;padding:3px 4px">地支</td>${cols.map(([k]) => cell((P[k] || '')[1] || '—', true)).join('')}</tr>
      <tr><td style="border:1px solid #e6ebe5;background:#f7faf6;font-size:11px;color:#888;padding:3px 4px">藏干</td>${cols.map(([k]) => cell((CC[k] || []).join(' '))).join('')}</tr>
      <tr><td style="border:1px solid #e6ebe5;background:#f7faf6;font-size:11px;color:#888;padding:3px 4px">纳音</td>${cols.map(([k]) => cell(NY[k] || '—')).join('')}</tr>
      <tr><td style="border:1px solid #e6ebe5;background:#f7faf6;font-size:11px;color:#888;padding:3px 4px">长生</td>${cols.map(([k]) => cell(CS[k] || '—')).join('')}</tr>
      <tr><td style="border:1px solid #e6ebe5;background:#f7faf6;font-size:11px;color:#888;padding:3px 4px">空亡</td><td colspan="4" style="border:1px solid #e6ebe5;text-align:center;font-size:12px;padding:3px 4px">${E(KW || '—')}</td></tr>
    </table>`;

  const eight = (d.eight || []).map(e => `
    <div style="padding:7px 0;border-bottom:1px dashed #e8e8e8">
      <div style="font-weight:700;color:#2e7d32;font-size:13px">第${'一二三四五六七八'[e.no - 1] || e.no}部 · ${E(e.title)} <span style="font-weight:400;font-size:11px;color:#aaa">[${E(e.ref || '')}]</span></div>
      <div style="font-size:12.5px;line-height:1.85;color:#333;margin-top:2px">${E(e.text)}</div>
    </div>`).join('');

  const health = d.health || {};
  const healthHtml = `
    <div style="font-size:12.5px;line-height:1.85;color:#333">${E(health.text || '')}</div>
    <div style="margin-top:4px">${(health.organ_summary || []).map(x => `<div style="font-size:12px;line-height:1.8">· ${E(x)}</div>`).join('')}</div>
    <div style="margin-top:5px;background:#f6faf5;border:1px solid #e2ece0;border-radius:5px;padding:5px 8px">
      <div style="font-size:12px;font-weight:700;color:#2e7d32;margin-bottom:2px">调护参考</div>
      ${(health.tips || []).map(x => `<div style="font-size:12px;line-height:1.8">· ${E(x)}</div>`).join('')}
    </div>`;

  const liuqin = (d.liuqin || []).map(l => `
    <div style="padding:5px 0;border-bottom:1px dashed #eee;font-size:12.5px;line-height:1.8">
      <b style="color:#37474f">${E(l.role)}</b> <span style="font-size:11px;color:${l.present ? '#2e7d32' : '#999'};border:1px solid ${l.present ? '#c8e0c4' : '#e0e0e0'};border-radius:3px;padding:0 4px">${E(l.star)}${l.present ? ' · ' + l.count + '见' : ' · 不显'}</span>
      <div style="color:#444">${E(l.text)}</div>
    </div>`).join('');

  const dayun = (d.dayun || []).map(dy => {
    const c = _WY_JX_COLOR[dy.jixiong] || '#757575';
    return `<div style="border:1px solid #e6ebe5;border-radius:5px;padding:6px 8px;margin:5px 0;background:#fff">
      <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
        <b style="font-size:13px">${E(dy.gz)}大运</b>
        <span style="font-size:11.5px;color:#888">${dy.start}–${dy.end}岁（${dy.start_year}–${dy.end_year}）· ${E(dy.shishen)}</span>
        <span style="background:${c};color:#fff;border-radius:3px;padding:0 5px;font-size:11px">${E(dy.jixiong)}</span>
        ${(dy.tags || []).map(t => `<span style="color:#c62828;border:1px solid #f3c2c2;border-radius:3px;padding:0 4px;font-size:11px">${E(t)}</span>`).join('')}
      </div>
      <div style="font-size:12.5px;line-height:1.8;color:#333;margin-top:2px">${E(dy.summary)}</div>
      <div style="font-size:12px;line-height:1.75;color:#00695c">健康：${E(dy.health)}</div>
      <div style="font-size:12px;line-height:1.75;color:#6a1b9a">家人：${E(dy.family)}</div>
    </div>`;
  }).join('');

  const years = d.years || [];
  const keyYears = years.filter(y => y.key);
  const groups = [];
  let curG = null;
  years.forEach(y => {
    if (!curG || curG.idx !== y.dayun_idx) {
      curG = { idx: y.dayun_idx, rows: [], gz: y.dayun_gz, startAge: y.age, isCur: false };
      groups.push(curG);
    }
    curG.rows.push(y);
    if (y.is_current) curG.isCur = true;
  });
  const yearRow = y => {
    const c = _WY_JX_COLOR[y.jixiong] || '#757575';
    const tags = (y.tags || []).map(t => `<span style="color:#c62828;border:1px solid #f3c2c2;border-radius:3px;padding:0 4px;font-size:11px">${E(t)}</span>`).join('');
    return `<div style="border-left:3px solid ${c};padding:5px 8px;margin:5px 0;background:${y.is_current ? '#fff8e1' : '#fff'};border-radius:4px;font-size:12px;line-height:1.75">
      <div style="display:flex;flex-wrap:wrap;gap:5px;align-items:center">
        <b>${y.year} ${E(y.gz)}</b>
        <span style="color:#888;font-size:11.5px">${y.age}岁 · ${E(y.shishen)} · 大运${E(y.dayun_gz)}</span>
        <span style="background:${c};color:#fff;border-radius:3px;padding:0 5px;font-size:11px">${E(y.jixiong)}</span>
        ${y.key ? '<span style="background:#c62828;color:#fff;border-radius:3px;padding:0 5px;font-size:11px">关键</span>' : ''}
        ${y.is_current ? '<span style="background:#f9a825;color:#fff;border-radius:3px;padding:0 5px;font-size:11px">今年</span>' : ''}
        ${tags}
      </div>
      <div><b style="color:#37474f">事件：</b>${E(y.event)}</div>
      <div><b style="color:#00695c">健康：</b>${E(y.health)}</div>
      <div><b style="color:#6a1b9a">家人：</b>${E(y.family)}</div>
    </div>`;
  };
  const yearGroups = groups.map(g => {
    const first = g.rows[0], last = g.rows[g.rows.length - 1];
    return `<details ${g.isCur ? 'open' : ''} style="margin:6px 0;border:1px solid #e6ebe5;border-radius:5px;padding:4px 8px;background:#fbfdfb">
      <summary style="cursor:pointer;font-size:12.5px;font-weight:700;color:#2e7d32;padding:2px 0">${E(g.gz)}大运 · ${first.age}–${last.age}岁（${first.year}–${last.year}）${g.isCur ? ' · 含今年' : ''}</summary>
      <div style="margin-top:3px">${g.rows.map(yearRow).join('')}</div>
    </details>`;
  }).join('');

  const keyHtml = keyYears.length
    ? `<div style="font-size:12px;line-height:1.85;background:#fff6f6;border:1px solid #f5d5d5;border-radius:5px;padding:5px 8px;margin-bottom:4px">
        <b style="color:#c62828">关键年份（${keyYears.length} 个，带「关键」标记）</b>：
        ${keyYears.map(y => `<span style="white-space:nowrap">${y.year}${E(y.gz)}（${y.age}岁·${E((y.tags || []).join('/'))}）</span>`).join('、')}
      </div>` : '';

  return `
    <div class="card" style="margin-bottom:10px">
      <h3 style="font-size:15px;padding:10px 10px 0">五运六气详细测算 · 施宣赫【太素八部】</h3>
      <div style="padding:4px 10px 10px;font-size:12px;color:#555;line-height:1.8">
        <div>${E(CUR.patient && CUR.patient.name || '')} ${E(base.sex === '女' ? '坤造（女命）' : '乾造（男命）')} · 公历 ${E(r.solarDate)} ${E(r.clockTime)} · 真太阳时 ${E(base.zhen || '')}（${E(base.shichen || '')}）${r.place ? ' · ' + E(r.place) : ''}</div>
        <div style="margin-top:5px">${pillarTable}</div>
      </div>
    </div>

    <div class="card" style="margin-bottom:10px">
      <h3 style="font-size:14px;padding:8px 10px 0">太素八部 · 逐部白话</h3>
      <div style="padding:2px 10px 10px">${eight}</div>
    </div>

    <div class="card" style="margin-bottom:10px">
      <h3 style="font-size:14px;padding:8px 10px 0">健康重点（五行体质 + 先天五运六气）</h3>
      <div style="padding:4px 10px 10px">${healthHtml}</div>
    </div>

    <div class="card" style="margin-bottom:10px">
      <h3 style="font-size:14px;padding:8px 10px 0">家人（六亲）逐位说明</h3>
      <div style="padding:2px 10px 10px">${liuqin}</div>
    </div>

    <div class="card" style="margin-bottom:10px">
      <h3 style="font-size:14px;padding:8px 10px 0">大运走势（8 步，每步 10 年）</h3>
      <div style="padding:4px 10px 10px">${dayun}</div>
    </div>

    <div class="card" style="margin-bottom:10px">
      <h3 style="font-size:14px;padding:8px 10px 0">一甲子逐年披露 <span style="font-weight:400;font-size:11px;color:#999">${base.birth_year}–${base.birth_year + 59} 年 · 共 60 年 · 展开每组查看</span></h3>
      <div style="padding:4px 10px 10px">
        ${keyHtml}
        ${yearGroups}
        <div class="hint" style="font-size:11px;color:#999;margin-top:6px">${E(d.disclaimer || '')} 本次详细测算为即时计算，不写入「测算历史」；历史只保存「开始测算」的排盘结果。</div>
      </div>
    </div>`;
}
