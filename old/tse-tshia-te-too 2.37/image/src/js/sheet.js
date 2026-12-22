// 手機版的底部面板：拖曳上方的小橫條，停在「低、中、高」三個高度（像 Google 地圖、One UI 的底部面板）。
// 電腦版的面板固定在左邊，這裡只負責告訴地圖「左邊被面板蓋住了」，讓置中的東西不會被擋到。
(function (App) {
  'use strict';

  var wide = window.matchMedia('(min-width: 900px)');
  // 手機橫放（矮又寬）：搜尋列和面板放在左邊一欄，地圖在右邊
  var side = window.matchMedia('(max-width: 899px) and (max-height: 500px) and (orientation: landscape)');
  var ORDER = ['peek', 'half', 'full'];
  var panel, current = 'half';

  function heightOf(name) {
    var h = window.innerHeight;
    if (side && side.matches) {  // 橫放：面板填滿左欄搜尋列下面的空間
      var t = (App.mobileTop && App.mobileTop.height) || 0;
      return name === 'peek' ? Math.min(120, h - t - 12) : h - t - 12;
    }
    if (name === 'peek') return Math.min(236, Math.round(h * 0.34));
    var topH = (App.mobileTop && App.mobileTop.height) || 0;  // 手機上面的搜尋列
    if (name === 'half') return Math.round(Math.min(h * 0.55, h - topH - 120));  // 中間高度：扣掉底部分頁列後至少看得到一整張方案卡
    return h - Math.max(48, topH + 8);
  }

  function setHeight(px) {
    panel.style.setProperty('--sheet-h', Math.round(px) + 'px');
    layoutTools(px);
  }

  /**
   * 手機直放：地圖工具（我的位置、看全程、圖層…）貼在面板或底部分頁列上方 10px，跟著面板上下；
   * 中間的空間放不下全部按鈕時只留主要的＋「更多」；連兩顆都放不下（面板拉到最高）就先藏起來。
   */
  function layoutTools(sheetPx) {
    var app = document.getElementById('app');
    if (!app) return;
    var bottomMode = !wide.matches && !side.matches && !app.classList.contains('is-present');
    app.classList.toggle('is-tools-bottom', bottomMode);
    if (!bottomMode) { app.classList.remove('is-tools-compact', 'is-tools-hidden'); return; }
    var vh = window.innerHeight;
    var tab = document.querySelector('.tabbar');
    var tabOb = tab && tab.getClientRects().length ? Math.max(0, vh - tab.getBoundingClientRect().top) : 0;  // 分頁列是 fixed：offsetParent 一定是 null，不能拿來判斷
    var empty = app.classList.contains('is-sheet-empty') || app.classList.contains('is-previewing');
    var sheetOb = empty ? 0 : (sheetPx != null ? sheetPx : heightOf(current));
    var pb = document.getElementById('preview-bar');
    var barOb = pb ? Math.max(0, vh - pb.getBoundingClientRect().top) : 0;
    var ob = Math.round(Math.max(tabOb, sheetOb, barOb));
    app.style.setProperty('--bottom-ob', ob + 'px');
    var topH = (App.mobileTop && App.mobileTop.height) || 0;
    var avail = vh - ob - topH - 10 - 12;
    var tools = document.querySelector('.map-tools');
    if (!tools) return;
    // 放得下幾顆就放幾顆：依重要順序（我的位置、看全程、圖層、回到預設視野、展示模式），其餘收進「更多」往左展開
    var BTN = 49;
    var order = ['tool-loc', 'tool-trip', 'tool-layers', 'tool-home', 'tool-present'];
    var btns = order.map(function (c) { return tools.querySelector('.' + c); }).filter(function (b) { return b && !b.hidden; });
    var cap = Math.floor(avail / BTN);
    var compact = cap < btns.length;
    var keep = compact ? Math.max(0, cap - 1) : btns.length;
    var k = 0;
    btns.forEach(function (b, i) {
      var over = i >= keep;
      b.classList.toggle('is-overflow', over);
      b.style.right = over ? (56 + (k++) * 54) + 'px' : '';
    });
    app.classList.toggle('is-tools-compact', compact);
    app.classList.toggle('is-tools-hidden', cap < 2);
    if (!compact) tools.classList.remove('is-more');
  }

  /** 地圖被面板蓋住的地方：置中、縮放到範圍時避開 */
  function padMap() {
    if (!App.map || !App.map.setPadding) return;
    var app = document.getElementById('app');
    if (app.classList.contains('is-present')) App.map.setPadding([16, 70, 16, 16]);  // 展示模式：沒有面板
    else if (wide.matches) App.map.setPadding([16, 76, 16, app.classList.contains('is-collapsed') ? 16 : panel.offsetWidth + 32]);
    else if (side.matches) App.map.setPadding([16, 70, 16, panel.offsetWidth + 24]);
    else {
      var topH = (App.mobileTop && App.mobileTop.height) || 48;
      var bottom = document.getElementById('app').classList.contains('is-sheet-empty') ? 90 : heightOf(current) + 12;
      var pb = document.getElementById('preview-bar');  // 手機預覽的摘要卡也蓋住地圖下面
      if (pb) bottom = Math.max(bottom, window.innerHeight - pb.getBoundingClientRect().top + 12);
      App.map.setPadding([topH + 8, 60, bottom, 16]);  // 右邊留給地圖工具
    }
    layoutTools();
  }

  function snap(name) {
    if (ORDER.indexOf(name) < 0) return;
    current = name;
    panel.dataset.snap = name;
    if (!wide.matches) setHeight(heightOf(name));
    padMap();
    App.emit('sheet-snap', name);
  }

  function nearest(px, velocity) {
    var heights = ORDER.map(heightOf);
    if (Math.abs(velocity) > 0.5) {  // 用力滑：往滑的方向跳一格
      var i = ORDER.indexOf(current);
      var target = velocity < 0 ? Math.min(i + 1, 2) : Math.max(i - 1, 0);
      return ORDER[target];
    }
    var best = 0;
    heights.forEach(function (h, i) { if (Math.abs(h - px) < Math.abs(heights[best] - px)) best = i; });
    return ORDER[best];
  }

  function startDrag(e) {
    if (wide.matches || e.button > 0) return;
    var startY = e.clientY;
    var startH = panel.getBoundingClientRect().height;
    var lastY = startY, lastT = performance.now(), v = 0, moved = false;
    panel.classList.add('is-dragging');
    function move(ev) {
      var dy = ev.clientY - startY;
      if (Math.abs(dy) > 5) moved = true;
      var now = performance.now();
      v = (ev.clientY - lastY) / Math.max(now - lastT, 1);
      lastY = ev.clientY;
      lastT = now;
      setHeight(Math.max(120, Math.min(heightOf('full'), startH - dy)));
    }
    function up() {
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
      window.removeEventListener('pointercancel', up);
      panel.classList.remove('is-dragging');
      if (!moved) {  // 點一下：低 → 中 → 高 → 中
        snap(current === 'full' ? 'half' : ORDER[ORDER.indexOf(current) + 1]);
        return;
      }
      snap(nearest(panel.getBoundingClientRect().height, v));
    }
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
    window.addEventListener('pointercancel', up);
  }

  /** 清單已經捲到最上面、手指再往下拉：拉的是面板（收合），不是清單 */
  function pullFromList(body) {
    var x0 = 0, y0 = 0, h0 = 0, dragging = false, lastY = 0, lastT = 0, v = 0, startTop = 0;
    body.addEventListener('touchstart', function (e) {
      if (wide.matches || e.touches.length !== 1) return;
      startTop = body.scrollTop;  // 手指放下時清單不在最上面：這一次只捲清單，捲到頂也不會順勢把面板收掉
      x0 = e.touches[0].clientX;
      y0 = lastY = e.touches[0].clientY;
      lastT = performance.now();
      h0 = panel.getBoundingClientRect().height;
      dragging = false;
    }, { passive: true });
    body.addEventListener('touchmove', function (e) {
      if (wide.matches || e.touches.length !== 1) return;
      var y = e.touches[0].clientY, dy = y - y0;
      if (!dragging) {
        if (Math.abs(dy) < 8 || Math.abs(e.touches[0].clientX - x0) > Math.abs(dy) || !e.cancelable) return;
        if (e.target.closest('.live-modes, .tt-times, .bus-fleet, input, textarea')) return;  // 橫向捲動的地方、輸入框不要搶（下拉選單只有點一下才打開，拖曳照樣拉面板）
        // 往上滑：面板還沒拉到最高，就先把面板拉高（像 Google 地圖、Apple 地圖），拉到最高以後才捲清單
        // 往下滑：清單在最上面時把面板往下收
        if (dy < 0 ? (current === 'full' || startTop > 0) : (startTop > 0 || body.scrollTop > 0 || current === 'peek')) return;
        dragging = true;
        panel.classList.add('is-dragging');
      }
      if (e.cancelable) e.preventDefault();
      var now = performance.now();
      v = (y - lastY) / Math.max(now - lastT, 1);
      lastY = y;
      lastT = now;
      setHeight(Math.max(120, Math.min(heightOf('full'), h0 - dy)));
    }, { passive: false });
    function end() {
      if (!dragging) return;
      dragging = false;
      panel.classList.remove('is-dragging');
      snap(nearest(panel.getBoundingClientRect().height, v));
    }
    body.addEventListener('touchend', end);
    body.addEventListener('touchcancel', end);
  }

  App.sheet = {
    init: function () {
      panel = document.getElementById('panel');
      pullFromList(document.getElementById('panel-body'));
      panel.addEventListener('pointerdown', function (e) {
        if (e.target.closest('.sheet-grab, [data-drag]')) startDrag(e);
      });
      var grab = document.getElementById('sheet-grab');
      grab.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowUp') { e.preventDefault(); snap(ORDER[Math.min(ORDER.indexOf(current) + 1, 2)]); }
        if (e.key === 'ArrowDown') { e.preventDefault(); snap(ORDER[Math.max(ORDER.indexOf(current) - 1, 0)]); }
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); snap(current === 'full' ? 'half' : ORDER[ORDER.indexOf(current) + 1]); }
      });
      App.on('sheet-snap', function (name) { grab.setAttribute('aria-label', '面板高度：' + { peek: '低', half: '中', full: '高' }[name] + '（按一下切換）'); });
      window.addEventListener('resize', function () { snap(current); });
      side.addEventListener('change', function () { snap(current); });
      wide.addEventListener('change', function () {
        if (wide.matches) panel.style.removeProperty('--sheet-h');
        snap(current);
      });
      snap(current);
    },
    snap: snap,
    padMap: function () { if (panel) padMap(); },
    layoutTools: function () { if (panel) layoutTools(); },
    current: function () { return current; },
    isWide: function () { return wide.matches; }
  };
})(window.App);
