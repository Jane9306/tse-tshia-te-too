// 手機版的版面：搜尋列放在畫面最上面、地圖在中間、結果在下面的面板（像 Google 地圖）。
// 電腦版不動（全部在左邊的面板）。做法：手機時把搜尋表單、「規劃行程／查路線」、查路線的輸入框搬到 #mobile-top，
// 換回電腦版（或打開看板、路線動態）時再搬回原來的位置。
(function (App) {
  'use strict';

  var top, homes = [];
  var observer = null;

  function isMobile() { return App.sheet && !App.sheet.isWide(); }

  /** 把一個元素搬到上面，原來的位置留一個記號，之後搬回去 */
  function park(el) {
    if (!el || el.parentNode === top) return;
    var mark = document.createComment('mobile-home');
    el.parentNode.insertBefore(mark, el);
    homes.push([el, mark]);
    top.appendChild(el);
  }
  function unpark() {
    homes.forEach(function (x) {
      if (x[1].parentNode) {
        x[1].parentNode.insertBefore(x[0], x[1]);
        x[1].parentNode.removeChild(x[1]);
      }
    });
    homes = [];
  }

  /** 面板裡有沒有東西可以看（沒有的話整個收起來，地圖露出來） */
  function panelHasContent() {
    var lookup = App.lookup && App.lookup.mode() === 'lookup';
    var box = lookup ? document.getElementById('lookup-results') : document.getElementById('journey-results');
    var err = document.getElementById('search-error');
    return (box && box.childElementCount > 0) || (err && !err.hidden);
  }

  function update() {
    if (!top) return;
    var onSearch = App.state && App.state.tab === 'search' && !document.getElementById('view-search').hidden;
    var app = document.getElementById('app');
    if (isMobile() && onSearch) {
      park(document.querySelector('.lookup-seg'));
      park(document.getElementById('search-form'));
      park(document.querySelector('.lookup-box'));
      var box = top.querySelector('.lookup-box');
      if (box) box.hidden = !(App.lookup && App.lookup.mode() === 'lookup');  // 「規劃行程」時不顯示查路線的輸入框
      top.hidden = false;
      var empty = !panelHasContent();
      app.classList.toggle('is-sheet-empty', empty);
      if (!empty && App.sheet.current() === 'peek' && !app.dataset.userPeek) App.sheet.snap('half');
    } else {
      unpark();
      top.hidden = true;
      app.classList.remove('is-sheet-empty');
    }
    measure();
  }

  /** 上面那塊有多高：地圖的按鈕、比例尺、置中都要避開 */
  function measure() {
    var h = top && !top.hidden ? top.getBoundingClientRect().height + 8 : 0;
    document.getElementById('app').style.setProperty('--top-h', Math.round(h) + 'px');
    var changed = Math.abs((App.mobileTop.height || 0) - h) > 2;
    App.mobileTop.height = h;
    if (changed && App.sheet && !App.sheet.isWide()) App.sheet.snap(App.sheet.current());  // 面板高度跟著上面那塊重算
    else if (App.sheet && App.sheet.padMap) App.sheet.padMap();
  }

  App.mobileTop = { height: 0, update: update };

  App.on('ready', function () {
    top = document.getElementById('mobile-top');
    // 內容變了（有結果、錯誤訊息、表單展開收合）就重新排
    observer = new MutationObserver(function () { requestAnimationFrame(update); });
    ['journey-results', 'lookup-results', 'search-error', 'mobile-top'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) observer.observe(el, { childList: true, subtree: id === 'mobile-top', attributes: id === 'search-error' });
    });
    window.addEventListener('resize', function () { requestAnimationFrame(update); });
    if (window.ResizeObserver) new ResizeObserver(measure).observe(top);
    update();
  });
  App.on('tab', function () { setTimeout(update, 0); });
  App.on('lookup-mode', function () { setTimeout(update, 0); });
  App.on('view', function () { setTimeout(update, 0); });

  // iPhone 的 Safari：手指在「地圖上」兩指縮放時，只縮放地圖、不要整個網頁跟著放大。
  // 只攔地圖範圍裡的手勢；面板、搜尋列等其他地方照常可以用系統的縮放（視力不好的人需要）。
  function onMap(e) {
    var t = e.target;
    return t && t.closest && t.closest('.map-wrap') && !t.closest('.ol-popup');
  }
  ['gesturestart', 'gesturechange', 'gestureend'].forEach(function (name) {
    document.addEventListener(name, function (e) { if (onMap(e)) e.preventDefault(); }, { passive: false });
  });
  // 兩指以上碰在地圖上：不讓瀏覽器把它當成網頁縮放（Android Chrome 也適用）
  document.addEventListener('touchmove', function (e) {
    if (e.touches.length > 1 && onMap(e)) e.preventDefault();
  }, { passive: false });

  // 手機鍵盤打開、收起：可視範圍變了就重新排版；收起後把網頁捲回頂端（iOS 有時會停在一半）
  if (window.visualViewport) {
    var lastH = window.visualViewport.height;
    window.visualViewport.addEventListener('resize', function () {
      var hNow = window.visualViewport.height;
      document.documentElement.style.setProperty('--vvh', Math.round(hNow) + 'px');
      if (hNow > lastH + 120 && !document.activeElement.matches('input, textarea, select')) window.scrollTo(0, 0);
      lastH = hNow;
      requestAnimationFrame(update);
    });
  }
})(window.App);
