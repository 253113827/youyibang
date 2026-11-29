/* 有医帮 · 三栏工作台移动端视图切换（阶段二第 8 项）
 * 配套 mobile-3col.css：窄屏下把「左队列 / 中详情 / 右汇总」改为单栏 + 底部切换条。
 * 桌面端不注入、不改任何行为（所有逻辑以 matchMedia 窄屏为前置条件）。
 * 用法：页面引入本文件即可，无需改动原有 DOM 结构。
 */
(function () {
  var MQ = '(max-width:760px)';
  function isM() {
    try { return window.matchMedia(MQ).matches; } catch (e) { return false; }
  }
  function setView(v) {
    document.body.dataset.view = v;
    var bar = document.querySelector('.m3bar');
    if (!bar) return;
    Array.prototype.forEach.call(bar.querySelectorAll('button'), function (b) {
      b.classList.toggle('on', b.getAttribute('data-v') === v);
    });
  }
  window.M3 = { setView: setView };

  function init() {
    if (!document.querySelector('.workspace')) return;
    if (isM()) setView('queue');

    var bar = document.createElement('div');
    bar.className = 'm3bar';
    /* 汇总标签取右栏卡片标题（收费=日结 / 发药=今日发药），取不到则用「汇总」 */
    var t = document.querySelector('.col.right .card h3');
    /* 只取标题首段（「日结 2026-11-30」→「日结」），避免把日期带进按钮 */
    var raw = t ? t.textContent.trim() : '';
    var dayLabel = (raw.split(/\s+/)[0] || '汇总').slice(0, 4);
    var items = [['queue', '队列'], ['mid', '详情'], ['day', dayLabel]];
    bar.innerHTML = items.map(function (x) {
      return '<button data-v="' + x[0] + '" onclick="M3.setView(\'' + x[0] + '\')">' + x[1] + '</button>';
    }).join('');
    document.body.appendChild(bar);
    Array.prototype.forEach.call(bar.querySelectorAll('button'), function (b) {
      b.classList.toggle('on', b.getAttribute('data-v') === document.body.dataset.view);
    });

    /* 点队列项 → 自动切到详情（窄屏下避免用户再点一次底部 tab） */
    document.addEventListener('click', function (e) {
      if (!isM()) return;
      var q = e.target && e.target.closest ? e.target.closest('.qitem') : null;
      if (q) setTimeout(function () { setView('mid'); }, 120);
    });

    /* 队列首次加载会自动选中第一条并填充详情 → 同样切到详情 */
    var mid = document.getElementById('mid');
    if (mid && window.MutationObserver) {
      var obs = new MutationObserver(function () {
        if (!isM()) return;
        if (!mid.querySelector('.empty') && mid.textContent.trim() !== '') setView('mid');
      });
      obs.observe(mid, { childList: true, subtree: true });
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
