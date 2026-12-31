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
  const hourIdx = $('wyHour') ? parseInt($('wyHour').value, 10) : NaN;
  const place = ($('wyPlace') && $('wyPlace').value.trim()) || '';
  const box = $('wyResult');
  const now = new Date();
  if (!birth || !box) return;

  /* === 第一步：把用户输入的日期统一转换为公历 === */
  let y, m, d, lunarDesc = '';
  if (cal === 'lunar') {
    const parts = birth.split('-').map(Number);
    /* 先按公历解释用户输入，转农历；若用户想按农历输入，直接调 lunar2solar */
    const s = solarLunar.lunar2solar(parts[0], parts[1], parts[2]);
    if (!s || !s.cYear) { box.innerHTML = '<p class="hint">日期无效，请重新选择</p>'; return; }
    y = s.cYear; m = s.cMonth; d = s.cDay;
    const back = solarLunar.solar2lunar(y, m, d);
    lunarDesc = `农历 ${back.yearCn}年${back.isLeap ? '闰' : ''}${back.monthCn}${back.dayCn}（${back.gzYear}年）→ 公历 ${y}-${String(m).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
  } else {
    const parts = birth.split('-').map(Number);
    y = parts[0]; m = parts[1]; d = parts[2];
    const back = solarLunar.solar2lunar(y, m, d);
    if (!back || !back.lYear) { box.innerHTML = '<p class="hint">日期无效</p>'; return; }
    lunarDesc = `公历 ${y}-${String(m).padStart(2,'0')}-${String(d).padStart(2,'0')} = 农历 ${back.yearCn}年${back.isLeap ? '闰' : ''}${back.monthCn}${back.dayCn}（${back.gzYear}年）`;
  }
  $('wyLunar').textContent = lunarDesc;

  /* === 第二步：按公历年份起大运（岁运） === */
  const gz = _wyGanzhi(y);
  const yun = _wyYun[gz.stem];
  const yy = _wyYY[gz.stem];
  const sitian = _wySuiqi[gz.branch];
  const zaiquan = _wyZaiquan[sitian] || '';
  const zang = _wyZang[yun] || '';

  /* === 第三步：年柱/日柱（solarlunar 提供）+ 真太阳时时柱 === */
  const solarDay = solarLunar.solar2lunar(y, m, d);
  const yearGz = solarDay.gzYear;   /* 如 戊辰 */
  const monthGz = solarDay.gzMonth; /* 如 庚申（农历月干支） */
  const dayGz = solarDay.gzDay;     /* 如 壬寅 */

  /* 真太阳时校正：出生时辰（时辰序号 0-12）+ 地点经度 */
  let hourGz = '—';
  let trueDesc = '真太阳时：未选时辰，无法推时柱';
  {
    const tEl0 = $('wyTrue');
    if (tEl0) tEl0.textContent = trueDesc;
  }
  if (!isNaN(hourIdx) && $('wyHour').value !== '') {
    /* 时辰序号：0=早子(0-1点)，1=丑(1-3)…11=亥(21-23)，12=晚子(23-24) */
    const hourStart = hourIdx === 0 ? 0 : hourIdx === 12 ? 23 : hourIdx * 2 - 1;
    /* 以北京时间 hourStart 点为基准做真太阳时校正 */
    const base = new Date(y, m - 1, d, hourStart, 0, 0);
    const ts = _wyTrueSolar(base, place || '北京');
    /* 校正后小时 → 时辰 */
    const h = ts.date.getHours();
    const zhiIdx = Math.floor(((h + 1) % 24) / 2); /* 23-1 → 子 */
    const zhi = _wyBranches[zhiIdx === 0 ? (h >= 23 ? 0 : 0) : zhiIdx];
    /* 日上起时：甲己日子时为甲子时 */
    const dayStemIdx = _wyStems.indexOf(dayGz[0]);
    const hourStemIdx = (dayStemIdx * 2 + zhiIdx) % 10;
    hourGz = _wyStems[hourStemIdx] + zhi;
    trueDesc = ts.desc + ' → 真太阳时 ' + ts.date.getHours() + ' 点 → ' + zhi + '时';
    const tEl = $('wyTrue');
    if (tEl) tEl.textContent = trueDesc;
  }

  /* === 第四步：今岁客气 + 同气相生提示 === */
  const gzNow = _wyGanzhi(now.getFullYear());
  const sitianNow = _wySuiqi[gzNow.branch];
  const zaiquanNow = _wyZaiquan[sitianNow] || '';
  const diet = {
    '少阴君火': '今岁君火当令，宜清淡清润，少辛辣炙煿，午间小憩养心。',
    '太阴湿土': '今岁湿土当令，少生冷甜腻，健脾祛湿（山药、薏米、陈皮）。',
    '少阳相火': '今岁相火偏旺，忌熬夜与辛辣炙煿，清润生津（梨、藕、银耳）。',
    '阳明燥金': '今岁燥金当令，宜润燥养肺（百合、蜂蜜、银耳），少辛辣香燥。',
    '太阳寒水': '今岁寒水当令，注意保暖防寒，温阳散寒（姜、桂圆），少生冷。',
    '厥阴风木': '今岁风木当令，少怒防风动，清淡疏肝（芹菜、佛手），忌酒酪。'
  };
  const tip = _wyTips[yun] || '';
  const dietTip = diet[sitianNow] || '';
  const rel = (yun === '火' && (sitianNow === '少阴君火' || sitianNow === '少阳相火')) ||
              (yun === '水' && sitianNow === '太阳寒水') ||
              (yun === '土' && sitianNow === '太阴湿土') ||
              (yun === '金' && sitianNow === '阳明燥金') ||
              (yun === '木' && sitianNow === '厥阴风木');

  box.innerHTML = `
    <div class="card" style="margin-bottom:10px">
      <h3>四柱（出生）</h3>
      <div class="body" style="font-size:13px;line-height:2">
        <div>年柱：<b>${yearGz}</b>　月柱：<b>${monthGz}</b>　日柱：<b>${dayGz}</b>　时柱：<b>${hourGz}</b></div>
        <div style="color:#666;font-size:12px">${trueDesc}</div>
      </div>
    </div>
    <div class="card" style="margin-bottom:10px">
      <h3>患者岁运（先天禀赋）</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        <div>出生年份：<b>${y}</b> 年（${gz.stem}${gz.branch}年）</div>
        <div>岁运：<b style="color:var(--primary)">${yun}运 · ${yy}</b>　　岁气：<b>${sitian}司天，${zaiquan}在泉</b></div>
        <div style="color:#666;margin-top:4px">${zang}系统偏 ${yun}——${tip}</div>
      </div>
    </div>
    <div class="card" style="margin-bottom:10px">
      <h3>今年岁气（${now.getFullYear()} 年，客气）</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        <div>今年：<b>${gzNow.stem}${gzNow.branch}年</b>，<b>${sitianNow}司天，${zaiquanNow}在泉</b></div>
        <div style="color:#666;margin-top:4px">${dietTip}</div>
        ${rel ? '<div style="color:#c62828;margin-top:4px">⚠ 出生岁运与今年岁气同气相应（' + yun + '），该脏腑负担偏重，体检与调养可侧重。</div>' : ''}
      </div>
    </div>
    <div class="card">
      <h3>养生建议（${yun}运体质 × ${sitianNow}岁气）</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        <div>① 体质调养：${tip}</div>
        <div>② 岁气宜忌：${dietTip}</div>
        <div>③ 起居：顺应四时，避免岁气偏盛之脏再受累；症状变化及时就诊。</div>
      </div>
    </div>
    <p class="hint" style="font-size:11px;color:#999;margin-top:8px">五运六气为中医传统推演方法，须结合当下四诊合参，不作诊断依据。</p>`;
}
