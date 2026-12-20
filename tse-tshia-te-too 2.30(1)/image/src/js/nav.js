// 手機的「返回」鍵（和瀏覽器的上一頁）：依序關掉最上層的東西——彈出視窗、圖層面板、路線圖、行程詳細。
// 做法：打開一層就 history.pushState 一筆；按返回（popstate）時關掉最上面那層。
// 用畫面上的按鈕關掉時，把那筆歷史也拿掉（history.go），避免要按好幾次返回才離開。
// 最底層沒有東西時不攔截，按返回就是正常離開網站。
(function (App) {
  'use strict';

  var stack = [];      // [{ name, onBack, opener }]
  var skipPop = 0;     // 自己呼叫 history.go 造成的 popstate，不當成使用者按返回

  function indexOf(name) {
    for (var i = stack.length - 1; i >= 0; i--) if (stack[i].name === name) return i;
    return -1;
  }

  // 用按鈕關掉一層後，常常馬上又打開另一層（例如點了彈出視窗裡的「路線」）：
  // 先記著要退幾筆（pending），同一輪裡又打開的話就沿用那筆歷史，不用先退再進
  var pending = 0, timer = null;
  function flush() {
    timer = null;
    if (pending <= 0) return;
    var n = pending;
    pending = 0;
    skipPop++;
    try { history.go(-n); } catch (e) { skipPop--; }
  }
  function later() { if (!timer) timer = setTimeout(flush, 0); }

  /** 打開一層：name 相同的已經在最上面就只更新關閉的方法（例如換看另一個方案） */
  function push(name, onBack) {
    var top = stack[stack.length - 1];
    if (top && top.name === name) { top.onBack = onBack; return; }
    var i = indexOf(name);
    if (i >= 0) stack.splice(i, 1);
    // 誰打開的：關掉這一層後焦點回到它（鍵盤、讀屏使用者不會迷路）
    var opener = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
    stack.push({ name: name, onBack: onBack, opener: opener });
    try {
      if (pending > 0) { pending--; history.replaceState({ tse: stack.length, layer: name }, ''); }
      else history.pushState({ tse: stack.length, layer: name }, '');
    } catch (e) { /* 不能用歷史紀錄就算了 */ }
  }

  /** 用畫面上的按鈕關掉某一層：連同它上面的層一起從歷史拿掉 */
  function done(name) {
    var i = indexOf(name);
    if (i < 0) return;
    var closed = stack[i];
    pending += stack.length - i;
    stack.length = i;
    later();
    refocus(closed);
  }

  /** 關掉一層後把焦點還給打開它的元件（元件還在畫面上、焦點沒有被別人接走才還） */
  function refocus(layer) {
    var el = layer && layer.opener;
    if (!el) return;
    setTimeout(function () {
      var now = document.activeElement;
      var shown = function (x) { return x.isConnected && x.getClientRects().length > 0; };  // fixed 的元件 offsetParent 是 null，用 getClientRects 判斷
      if (!shown(el)) return;
      if (now && now !== document.body && shown(now)) return;
      try { el.focus({ preventScroll: true }); } catch (e) { /* 不能聚焦就算了 */ }
    }, 30);
  }

  /** 換分頁：全部清掉 */
  function reset() {
    if (!stack.length) return;
    pending += stack.length;
    stack = [];
    later();
  }

  window.addEventListener('popstate', function () {
    if (skipPop > 0) { skipPop--; return; }
    var top = stack.pop();
    if (top) { top.onBack(); refocus(top); }
  });

  // Esc：一次只關最上面那一層（候選清單、彈出視窗、預覽、圖層、路線圖、行程詳細……），焦點回到打開它的地方。
  // 候選清單、預覽這種自己處理 Esc 的元件會先 preventDefault；導航不用 Esc 結束（避免誤按），表單也不會被清空。
  window.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || e.defaultPrevented || e.isComposing) return;
    var top = stack[stack.length - 1];
    if (!top || top.name === 'navi') return;
    e.preventDefault();
    try { history.back(); } catch (err) { stack.pop(); top.onBack(); refocus(top); }
  });

  App.nav = { push: push, done: done, reset: reset, depth: function () { return stack.length; }, top: function () { return stack.length ? stack[stack.length - 1].name : null; } };
})(window.App);
