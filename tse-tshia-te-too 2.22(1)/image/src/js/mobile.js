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
      if (!empty && App.sheet.current() === 'peek' && !app.dataset.userPeek && !app.classList.contains('is-popup-peek')) App.sheet.snap('half');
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
    // 整張查詢表單（到「搜尋行程」按鈕）需要多高：首頁上限 62% 放不下時放寬到剛好放得下，下面的常用地點再捲
    var card = top && !top.hidden && top.querySelector('.search-card');
    if (card) {
      var tr = top.getBoundingClientRect();
      top.style.setProperty('--top-need', Math.ceil(card.getBoundingClientRect().bottom - tr.top + top.scrollTop + 10) + 'px');
    } else if (top) top.style.removeProperty('--top-need');
    document.getElementById('app').style.setProperty('--top-h', Math.round(h) + 'px');
    var changed = Math.abs((App.mobileTop.height || 0) - h) > 2;
    App.mobileTop.height = h;
    if (changed && App.sheet && !App.sheet.isWide()) App.sheet.snap(App.sheet.current());  // 面板高度跟著上面那塊重算
    else if (App.sheet && App.sheet.padMap) App.sheet.padMap();
  }

  App.mobileTop = { height: 0, update: update };

  /**
   * 搜尋建議清單：最多到「看得到的範圍」底部（鍵盤上緣），超過就在清單裡捲動，不會被鍵盤蓋住。
   * 看得到的範圍用 visualViewport（鍵盤打開時會變矮）。
   */
  App.fitDropdown = function (box) {
    if (!box || box.hidden) return;
    var vv = window.visualViewport;
    var bottom = vv ? vv.offsetTop + vv.height : window.innerHeight;
    var top = box.getBoundingClientRect().top;
    box.style.maxHeight = Math.max(120, Math.floor(bottom - top - 12)) + 'px';
    box.style.overflowY = 'auto';
  };
  function refitDropdowns() {
    document.querySelectorAll('.suggest, [role=listbox]').forEach(function (el) {
      var b = el.closest('.suggest-box, .suggest') || el;
      if (!b.hidden && b.offsetParent) App.fitDropdown(b);
    });
  }

  App.on('ready', function () {
    top = document.getElementById('mobile-top');
    // 內容變了（有結果、錯誤訊息、表單展開收合）就重新排
    observer = new MutationObserver(function () { requestAnimationFrame(update); });
    ['journey-results', 'lookup-results', 'search-error', 'mobile-top'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) observer.observe(el, { childList: true, subtree: id === 'mobile-top', attributes: id === 'search-error' });
    });
    window.addEventListener('resize', function () { requestAnimationFrame(update); requestAnimationFrame(refitDropdowns); });
    if (window.ResizeObserver) { var ro = new ResizeObserver(measure); ro.observe(top); var sf = document.getElementById('search-form'); if (sf) ro.observe(sf); }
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
    if (e.touches.length > 1 && onMap(e) && e.cancelable) e.preventDefault();
  }, { passive: false });

  // 點搜尋列打字時：記下面板原本的高度，收鍵盤（離開輸入框）後恢復，不會亂跳
  var snapBeforeKb = null;
  document.addEventListener('focusin', function (e) {
    if (!isMobile() || !e.target.matches || !e.target.matches('#mobile-top input')) return;
    if (snapBeforeKb === null) snapBeforeKb = App.sheet.current();
  });
  document.addEventListener('focusout', function (e) {
    if (!isMobile() || !e.target.matches || !e.target.matches('#mobile-top input')) return;
    setTimeout(function () {
      if (document.activeElement && document.activeElement.matches && document.activeElement.matches('#mobile-top input')) return;  // 換到另一個輸入框
      var s = snapBeforeKb;
      snapBeforeKb = null;
      if (s && !document.getElementById('app').classList.contains('is-sheet-empty') && App.sheet.current() !== s) App.sheet.snap(s);
    }, 250);
  });

  // 手機鍵盤打開、收起：可視範圍變了就重新排版；收起後把網頁捲回頂端（iOS 有時會停在一半）
  if (window.visualViewport) {
    var lastH = window.visualViewport.height;
    window.visualViewport.addEventListener('resize', function () {
      var hNow = window.visualViewport.height;
      document.documentElement.style.setProperty('--vvh', Math.round(hNow) + 'px');
      if (hNow > lastH + 120 && !document.activeElement.matches('input, textarea, select')) window.scrollTo(0, 0);
      lastH = hNow;
      requestAnimationFrame(update);
      requestAnimationFrame(refitDropdowns);
    });
  }
})(window.App);
