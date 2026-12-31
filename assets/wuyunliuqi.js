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
  if (!idBirth) {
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
  const zhiOf = (gz) => gz ? gz[1] : '';
  /* 检查四柱五行缺失（八字有缺就写缺） */
  const WUXING_G = {'甲':'木','乙':'木','丙':'火','丁':'火','戊':'土','己':'土','庚':'金','辛':'金','壬':'水','癸':'水'};
  const WUXING_Z = {'子':'水','丑':'土','寅':'木','卯':'木','辰':'土','巳':'火','午':'火','未':'土','申':'金','酉':'金','戌':'土','亥':'水'};
  const allChars = (P.year + P.month + P.day + P.hour).split('');
  const wxCount = {};
  allChars.forEach(c => {
    const w = WUXING_G[c] || WUXING_Z[c];
    if (w) wxCount[w] = (wxCount[w] || 0) + 1;
  });
  const missing = ['木','火','土','金','水'].filter(w => !wxCount[w]);

  /* 藏干行 */
  const cgRow = (pos) => (CG[pos] || []).join('、') || '—';
  /* 十神行 */
  const ssRow = (pos) => SS[pos] || '—';
  /* 神煞列表 */
  const ssList = [];
  if (SH.tianren && SH.tianren.length) ssList.push('天乙贵人(' + SH.tianren.join('/') + ')');
  if (SH.yangren) ssList.push('羊刃(' + SH.yangren + ')');
  if (SH.yima) ssList.push('驿马(' + SH.yima + ')');
  if (SH.kuigang) ssList.push('魁罡');
  if (SH.huagai) ssList.push('华盖(' + SH.huagai + ')');
  if (SH.kongwang && SH.kongwang.length) ssList.push('空亡(' + SH.kongwang.join('/') + ')');
  const missingStr = missing.length ? missing.map(w => w + '缺').join('、') : '五行不缺';

  return `
    <div class="card" style="margin-bottom:10px">
      <h3>八字排盘（${p.sex}命 · ${p.solar} ${p.time} · ${place || '东经120°'}）</h3>
      <div class="body" style="font-size:13px">
        <table style="width:100%;border-collapse:collapse;text-align:center;font-size:13px">
          <tr style="background:var(--bg,#f5f5f5)">
            <th style="padding:6px">四柱</th><th style="padding:6px">年柱</th><th style="padding:6px">月柱</th><th style="padding:6px">日柱</th><th style="padding:6px">时柱</th>
          </tr>
          <tr><td style="padding:6px;font-weight:bold">十神</td><td>${ssRow('year')}</td><td>${ssRow('month')}</td><td>日主</td><td>${ssRow('hour')}</td></tr>
          <tr style="border-top:1px solid var(--line,#eee)"><td style="padding:6px;font-weight:bold">天干</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.year[0]}</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.month[0]}</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.day[0]}</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.hour[0]}</td></tr>
          <tr><td style="padding:6px;font-weight:bold">地支</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.year[1]}</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.month[1]}</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.day[1]}</td><td style="font-size:18px;font-weight:bold;color:var(--primary)">${P.hour[1]}</td></tr>
          <tr style="border-top:1px solid var(--line,#eee)"><td style="padding:6px;font-weight:bold">藏干</td><td style="font-size:12px">${cgRow('year')}</td><td style="font-size:12px">${cgRow('month')}</td><td style="font-size:12px">${cgRow('day')}</td><td style="font-size:12px">${cgRow('hour')}</td></tr>
          <tr style="border-top:1px solid var(--line,#eee)"><td style="padding:6px;font-weight:bold">纳音</td><td style="font-size:12px">${NY.year}</td><td style="font-size:12px">${NY.month}</td><td style="font-size:12px">${NY.day}</td><td style="font-size:12px">${NY.hour}</td></tr>
        </table>
      </div>
    </div>
    <div class="card" style="margin-bottom:10px">
      <h3>真太阳时校正</h3>
      <div class="body" style="font-size:13px;line-height:1.8">
        <div>北京时间 ${p.time} → 经度差 ${p.lm_min > 0 ? '+' : ''}${p.lm_min} 分、均时差 ${p.eot_min > 0 ? '+' : ''}${p.eot_min} 分 → <b>真太阳时 ${p.zhen}</b>（${p.shichen}）</div>
        ${p.tight ? '<div style="color:#c62828">⚠ 距时辰边界较近（压线险±25分钟），时柱可能有出入，建议核对出生时刻</div>' : ''}
        ${hourIdx === '' ? '<div style="color:#c62828">⚠ 未填出生时辰，时柱按 12:00 平射；请尽量补齐时辰</div>' : ''}
        ${cal === 'lunar' ? '<div>出生日期按农历 ' + birth + ' 换算为公历 ' + solarDate + '</div>' : ''}
      </div>
    </div>
    <div class="card" style="margin-bottom:10px">
      <h3>五行与缺项</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        <div>五行分布：${['木','火','土','金','水'].map(w => w + ' ' + (wxCount[w] || 0)).join('　')}</div>
        <div style="margin-top:4px;color:${missing.length ? '#c62828' : 'var(--primary)'}"><b>${missingStr}</b>${missing.length ? '——传统认为缺项对应脏腑/性格可留意补养，须四诊合参' : ''}</div>
      </div>
    </div>
    <div class="card" style="margin-bottom:10px">
      <h3>神煞（夏光明书 p67–79 口径）</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        ${ssList.length ? ssList.map(s => '<div>· ' + s + '</div>').join('') : '<div class="hint">四柱未见明显神煞</div>'}
        <div style="color:#999;margin-top:6px;font-size:12px">神煞须结合旺衰喜忌，吉神不绝对、凶煞不恐吓 [夏光明 p67]</div>
      </div>
    </div>
    <p class="hint" style="font-size:11px;color:#999;margin-top:8px">排盘按真太阳时校正（夏光明书 p18–21），断语须结合四诊合参，传统术数仅供参考，不作诊断依据。</p>`;
}
