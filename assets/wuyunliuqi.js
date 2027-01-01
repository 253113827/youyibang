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
  const html = _wyHtml();
  _ptModal('☯ 五运六气 - ' + (CUR.patient.name || ''), html);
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
          <label>出生日期 <input id="wyBirth" type="date" value="${idBirth}" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit"></label>
          <label>历法 <select id="wyCal" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <option value="lunar" selected>农历</option><option value="solar">公历</option></select></label>
          <label>出生时辰 <select id="wyHour" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <option value="">未知</option>
            ${['早子(0-1)','丑(1-3)','寅(3-5)','卯(5-7)','辰(7-9)','巳(9-11)','午(11-13)','未(13-15)','申(15-17)','酉(17-19)','戌(19-21)','亥(21-23)','晚子(23-24)'].map((t,i)=>`<option value="${i}">${t}时</option>`).join('')}
          </select></label>
          <label>出生地点 <input id="wyPlace" placeholder="如：厦门" list="wyCities" oninput="wySuggest()" style="width:80px;padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <datalist id="wyCities">${Object.keys(_wyLonMap).map(c=>`<option value="${c}">`).join('')}</datalist>
          </label>
        </div>
        <div id="wyTrue" style="color:#666;margin-top:6px;font-size:12px">真太阳时：填写出生地点后按经度估算（每经度差 1° ≈ 4 分钟）</div>
        <div id="wyLunar" style="color:#888;margin-top:2px;font-size:12px"></div>
        <div style="margin-top:10px;text-align:center">
          <button class="btn primary" onclick="wyCalc()" style="padding:8px 32px;font-size:14px">☰ 开始测算</button>
        </div>
      </div>
    </div>
    <div id="wyResult"></div>`;
  return html;
}

function wySuggest() {
  /* 占位：datalist 已提供城市联想 */
}

function wyCalc() {
  const $ = (id) => document.getElementById(id);
  const birth = $('wyBirth') ? $('wyBirth').value : '';
  const cal = $('wyCal') ? $('wyCal').value : 'lunar';
  const hourIdx = $('wyHour') ? $('wyHour').value : '';
  const place = ($('wyPlace') && $('wyPlace').value.trim()) || '';
  const sex = CUR.patient && CUR.patient.gender === '女' ? 'female' : 'male';
  const box = $('wyResult');
  if (!birth || !box) return;

  /* 农历 → 公历 */
  let solarDate = birth;
  if (cal === 'lunar') {
    const parts = birth.split('-').map(Number);
    const s = solarLunar.lunar2solar(parts[0], parts[1], parts[2]);
    if (!s || !s.cYear) { box.innerHTML = '<p class="hint">日期无效</p>'; return; }
    solarDate = s.cYear + '-' + String(s.cMonth).padStart(2, '0') + '-' + String(s.cDay).padStart(2, '0');
  }
  /* 时辰序号 → 该时辰中间点的钟表时间（作为排盘基准）
   * 0=早子(0-1) 1=丑(1-3) ... 6=午(11-13) ... 12=晚子(23-24) */
  let clockTime = '12:00';
  if (hourIdx !== '') {
    const idx = parseInt(hourIdx, 10);
    const start = idx === 0 ? 0 : idx === 12 ? 23 : idx * 2 - 1;
    clockTime = String(start).padStart(2, '0') + ':30';
  }
  /* 地点 → 经度 */
  const lon = _wyLonMap[place] || 120;

  box.innerHTML = '<p class="hint">☰ 正在排盘…</p>';
  /* 调后端排盘 API */
  const fd = new FormData();
  fd.append('solar', solarDate);
  fd.append('time', clockTime);
  fd.append('lon', lon);
  fd.append('sex', sex);
  fetch(A + 'bazi_paipan', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(j => {
      if (!j.ok) { box.innerHTML = '<p class="hint">' + (j.error || '排盘失败') + '</p>'; return; }
      box.innerHTML = renderPan(j.pan, birth, cal, place, hourIdx, solarDate);
    })
    .catch(e => { box.innerHTML = '<p class="hint">网络异常：' + e.message + '</p>'; });
}

function renderPan(p, birth, cal, place, hourIdx, solarDate) {
  const P = p.pillars;
  const SS = p.shi_shen || {};
  const CG = p.canggan || {};
  const NY = p.nayin || {};
  const SH = p.shensha || {};
  const DY = p.dayun || { list: [] };
  const SX = {'子':'鼠','丑':'牛','寅':'虎','卯':'兔','辰':'龙','巳':'蛇','午':'马','未':'羊','申':'猴','酉':'鸡','戌':'狗','亥':'猪'};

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
  /* 日柱纳音后空亡标注 */
  const nyDay = NY.day + (kw && (SH.kongwang || []).includes(P.day[1]) ? ' (空亡)' : '');
  const lunarStr = cal === 'lunar' ? '农历 ' + birth : '公历 ' + solarDate;
  const gzLabel = p.sex === '男' ? '乾造' : '坤造';
  const topLine = (CUR.patient && CUR.patient.name ? CUR.patient.name + ' ' : '') + gzLabel + ' · ' + lunarStr + ' ' + p.time;

  const cols = [
    { label: '年柱', gan: P.year[0], zhi: P.year[1], ss: SS.year, cg: CG.year, ny: NY.year },
    { label: '月柱', gan: P.month[0], zhi: P.month[1], ss: SS.month, cg: CG.month, ny: NY.month },
    { label: '日柱', gan: P.day[0], zhi: P.day[1], ss: '日主', cg: CG.day, ny: nyDay, isDay: true },
    { label: '时柱', gan: P.hour[0], zhi: P.hour[1], ss: SS.hour, cg: CG.hour, ny: NY.hour }
  ];

  const now = new Date();
  const nowYearRef = now.getFullYear();
  const th = 'style="padding:5px;text-align:center;font-weight:bold;font-size:12px;white-space:nowrap;color:#666"';
  const tdC = 'style="padding:5px 4px;text-align:center;min-width:56px"';
  const dyCols = DY.list || [];
  const birthYear = parseInt(p.solar.slice(0, 4), 10);
  /* 大运行：干支（下带对应农历年起始年） */
  const dyHtml = dyCols.map(d =>
    `<td style="padding:4px 6px;text-align:center;min-width:56px">
      <div style="font-size:16px;font-weight:bold;color:var(--primary)">${d.gz}</div>
      <div style="color:#999;font-size:10px">${d.year || (birthYear + d.start)}</div>
    </td>`).join('');
  /* 实岁行 */
  const suiHtml = dyCols.map(d =>
    `<td style="padding:3px 6px;text-align:center;font-size:11px;color:#666">${d.start + 1}</td>`).join('');
  /* 农历年行 */
  const nyYearHtml = dyCols.map(d =>
    `<td style="padding:3px 6px;text-align:center;font-size:11px;color:#666">${d.year || (birthYear + d.start)}</td>`).join('');
  /* 流年数据 */
  const LJ = p.liunian || [];


  return `
    <div class="card" style="margin-bottom:10px">
      <div style="padding:10px;border-bottom:1px solid var(--line,#eee)">
        <div style="font-size:14px;font-weight:bold">${topLine}</div>
        <div style="font-size:12px;color:#666;margin-top:4px">真太阳时 ${p.zhen} · ${p.shichen}${p.tight ? ' · <span style=\'color:#c62828\'>压线险</span>' : ''} · 排盘 ${nowYearRef}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}</div>
      </div>
      <div style="overflow-x:auto">
      <table style="width:100%;border-collapse:collapse;font-size:13px">
        <tr style="background:var(--bg,#f7f7f7)">
          <td ${th}>十神</td>
          ${cols.map(c => `<td ${th}>${c.ss}</td>`).join('')}
        </tr>
        <tr>
          <td ${th}>天干</td>
          ${cols.map(c => `<td ${tdC}><span style="font-size:26px;font-weight:bold;color:var(--primary)">${c.gan}</span></td>`).join('')}
        </tr>
        <tr>
          <td ${th}>地支</td>
          ${cols.map(c => `<td ${tdC}><span style="font-size:26px;font-weight:bold;color:var(--primary)">${c.zhi}</span><span style="font-size:11px;color:#999;margin-left:2px">${SX[c.zhi]}</span></td>`).join('')}
        </tr>
        <tr>
          <td ${th}>藏干</td>
          ${cols.map(c => `<td ${tdC} style="font-size:12px">${c.cg.map(g => g + '<span style=\'color:#999;font-size:10px\'>(' + css(g) + ')</span>').join('<br>')}</td>`).join('')}
        </tr>
        <tr>
          <td ${th}>纳音</td>
          ${cols.map((c, i) => `<td ${tdC} style="font-size:11px">${i === 2 ? nyDay : c.ny}</td>`).join('')}
        </tr>
        <tr>
          <td ${th}>长生</td>
          ${['year','month','day','hour'].map(k => `<td ${tdC} style="font-size:12px">${(p.changsheng || {})[k] || '—'}</td>`).join('')}
        </tr>
        <tr>
          <td ${th}>空亡</td>
          ${['year','month','day','hour'].map(k => `<td ${tdC} style="font-size:11px;color:#999">${((p.kongwang_each || {})[k] || []).join('')}</td>`).join('')}
        </tr>
        ${dyCols.length ? `
        <tr style="background:var(--bg,#f7f7f7)">
          <td ${th} colspan="${dyCols.length + 1}" style="text-align:left;font-size:12px">大运（${DY.forward ? '顺' : '逆'}行）</td>
        </tr>
        <tr>
          <td ${th}>大运</td>
          ${dyHtml}
        </tr>
        <tr>
          <td ${th}>实岁</td>
          ${suiHtml}
        </tr>
        <tr>
          <td ${th}>农历</td>
          ${nyYearHtml}
        </tr>
      ` : ''}
      </table>
      </div>
    </div>
    ${LJ.length ? `
    <div class="card" style="margin-bottom:10px">
      <h3>流年（每大运10年）</h3>
      <div style="overflow-x:auto">
      <table style="border-collapse:collapse;font-size:12px;min-width:100%">
        <tr>
          <td style="padding:4px 8px;font-weight:bold;font-size:11px;color:#666">#</td>
          ${LJ.map((L, i) => `<td style="padding:4px 8px;font-weight:bold;font-size:11px;color:#666;text-align:center">${i + 1}</td>`).join('')}
        </tr>
        <tr>
          <td style="padding:4px 8px;font-weight:bold;font-size:11px;color:#666">起年</td>
          ${LJ.map(L => `<td style="padding:4px 8px;font-size:11px;color:#999;text-align:center">${L.start_year}</td>`).join('')}
        </tr>
        ${LJ.map((L, idx) => `
        <tr>
          <td style="padding:4px 8px;font-weight:bold;font-size:11px;color:#666">运${idx + 1}<br><span style="color:var(--primary);font-size:10px">${L.yun}</span></td>
          ${L.list.map(g => `<td style="padding:4px 8px;text-align:center;font-size:12px">${g}</td>`).join('')}
        </tr>`).join('')}
      </table>
      </div>
    </div>` : ''}
    ${ssListHtml(SH)}
    <p class="hint" style="font-size:11px;color:#999;margin-top:8px">按真太阳时校正（夏光明书 p18–21）；大运起运岁数为简化口径（每10年一运），传统术数仅供参考。</p>`;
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
