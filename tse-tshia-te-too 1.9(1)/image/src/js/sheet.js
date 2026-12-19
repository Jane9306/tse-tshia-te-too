// 手機版的底部面板：拖曳上方的小橫條，停在「低、中、高」三個高度（像 Google 地圖、One UI 的底部面板）。
// 電腦版的面板固定在左邊，這裡只負責告訴地圖「左邊被面板蓋住了」，讓置中的東西不會被擋到。
(function (App) {
  'use strict';

  var wide = window.matchMedia('(min-width: 900px)');
  var ORDER = ['peek', 'half', 'full'];
  var panel, current = 'half';

  function heightOf(name) {
    var h = window.innerHeight;
    if (name === 'peek') return Math.min(236, Math.round(h * 0.34));
    if (name === 'half') return Math.round(h * 0.52);
    return h - 48;
  }

  function setHeight(px) {
    panel.style.setProperty('--sheet-h', Math.round(px) + 'px');
  }

  /** 地圖被面板蓋住的地方：置中、縮放到範圍時避開 */
  function padMap() {
    if (!App.map || !App.map.setPadding) return;
    if (wide.matches) App.map.setPadding([16, 76, 16, panel.offsetWidth + 32]);
    else App.map.setPadding([56, 16, heightOf(current) + 12, 16]);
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

  App.sheet = {
    init: function () {
      panel = document.getElementById('panel');
      panel.addEventListener('pointerdown', function (e) {
        if (e.target.closest('.sheet-grab, [data-drag]')) startDrag(e);
      });
      document.getElementById('sheet-grab').addEventListener('keydown', function (e) {
        if (e.key === 'ArrowUp') snap(ORDER[Math.min(ORDER.indexOf(current) + 1, 2)]);
        if (e.key === 'ArrowDown') snap(ORDER[Math.max(ORDER.indexOf(current) - 1, 0)]);
      });
      window.addEventListener('resize', function () { snap(current); });
      wide.addEventListener('change', function () {
        if (wide.matches) panel.style.removeProperty('--sheet-h');
        snap(current);
      });
      snap(current);
    },
    snap: snap,
    current: function () { return current; },
    isWide: function () { return wide.matches; }
  };
})(window.App);
