// 分享行程、地圖位置：做成網址（?from=…&to=…），先預覽要分享的內容，再用手機的分享選單或複製網址。
// 隱私：住家、學校、目前位置（GPS）不會自動放進網址；歷史紀錄、儲存的行程也不放。
// 打開分享網址時檢查每個參數（座標要在臺灣附近、名稱長度有限），不對的就略過。
(function (App) {
  'use strict';

  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }
  var BOX = { latMin: 20.5, latMax: 27, lonMin: 116.5, lonMax: 123.5 };  // 臺灣、金馬、澎湖

  // ---------- 小提示（操作成功、複製好了） ----------
  var toastTimer = null;
  App.toast = function (text) {
    var el = document.getElementById('toast');
    if (!el) {
      el = h('div', { id: 'toast', class: 'toast', role: 'status', 'aria-live': 'polite' });
      document.body.appendChild(el);
    }
    el.textContent = text;
    el.classList.add('is-on');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.classList.remove('is-on'); }, 2600);
  };

  /** 複製文字：可以用剪貼簿就用，不行就跳出可以手動複製的框 */
  App.copyText = function (text, done) {
    function fallback() { window.prompt('複製這段文字：', text); }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () { App.toast(done || '已複製'); }, fallback);
    } else fallback();
  };

  // ---------- 哪些地點不能放進網址 ----------
  function privateLabel(p) {
    if (!p) return null;
    if (p.kind === 'here' || p.id === 'here') return '我的位置';
    var fav = (App.search && App.search.favorites || []).filter(function (f) {
      return f.place && (f.place.id === p.id || (Math.abs(f.place.lat - p.lat) < 1e-5 && Math.abs(f.place.lon - p.lon) < 1e-5));
    })[0];
    return fav ? fav.label : null;
  }

  function placeParam(p) { return (+p.lat).toFixed(5) + ',' + (+p.lon).toFixed(5); }

  /** 行程網址；回傳 { url, lines（預覽要顯示的每一行）, dropped（因為隱私拿掉的） } */
  function tripLink(q) {
    var u = new URL(location.origin + location.pathname);
    var lines = [], dropped = [];
    [['from', 'fn', q.from, '起點'], ['to', 'tn', q.to, '終點']].forEach(function (x) {
      var hide = privateLabel(x[2]);
      if (hide) { dropped.push(x[3] + '是「' + hide + '」，不會放進網址，對方要自己選' + x[3]); return; }
      u.searchParams.set(x[0], placeParam(x[2]));
      u.searchParams.set(x[1], (x[2].name || '').slice(0, 60));
      lines.push(x[3] + '：' + (x[2].name || placeParam(x[2])));
    });
    if (q.timeMode === 'now') {
      u.searchParams.set('t', 'now');
      lines.push('時間：現在出發（對方打開時，用他那時候的時間重新查）');
    } else {
      u.searchParams.set('t', q.when.slice(0, 16));
      u.searchParams.set('m', q.timeMode === 'arrive' ? 'arrive' : 'depart');
      lines.push('時間：固定在 ' + App.search.whenText(q));
    }
    if (q.options && q.options.travel === 'walk') { u.searchParams.set('travel', 'walk'); lines.push('方式：步行'); }
    return { url: u.toString(), lines: lines, dropped: dropped };
  }

  function mapLink() {
    var c = App.map.center(), z = App.map.zoom();
    var u = new URL(location.origin + location.pathname);
    u.searchParams.set('map', c.lat.toFixed(5) + ',' + c.lon.toFixed(5) + ',' + z.toFixed(1));
    var base = App.map.basemap();
    u.searchParams.set('base', base);
    var on = App.live ? App.live.IDS.filter(function (id) { return App.live.isOn(id); }) : [];
    u.searchParams.set('layers', on.join(','));
    return { url: u.toString(), dropped: [], lines: ['地圖中心：緯度 ' + c.lat.toFixed(5) + '、經度 ' + c.lon.toFixed(5) + '，縮放 ' + z.toFixed(1),
      '底圖：' + ((App.map.BASEMAPS[base] || {}).label || base),
      '圖層：' + (on.length ? on.map(function (id) { return App.modes.info(id).label; }).join('、') : '全部關閉')] };
  }

  /** 預覽視窗：看清楚要分享什麼，再決定分享或複製 */
  function preview(title, link) {
    var dlg = h('dialog', { class: 'share-dialog', 'aria-labelledby': 'share-title' });
    var close = function () { dlg.close(); };
    dlg.appendChild(h('form', { method: 'dialog' }, [
      h('h2', { id: 'share-title' }, title),
      h('ul', { class: 'share-lines' }, link.lines.map(function (t) { return h('li', null, t); })),
      link.dropped.length ? h('p', { class: 'share-dropped' }, link.dropped.join('；')) : null,
      h('input', { class: 'share-url', type: 'text', readonly: 'readonly', value: link.url, 'aria-label': '分享網址', onfocus: function () { this.select(); } }),
      h('div', { class: 'share-actions' }, [
        h('button', { type: 'button', class: 'pop-btn', onclick: close }, '取消'),
        navigator.share ? h('button', { type: 'button', class: 'pop-btn is-primary', onclick: function () {
          navigator.share({ title: 'tse tshia te too 坐車地圖', text: title, url: link.url }).then(close, function () { /* 使用者取消 */ });
        } }, '分享…') : null,
        h('button', { type: 'button', class: 'pop-btn' + (navigator.share ? '' : ' is-primary'), onclick: function () { App.copyText(link.url, '網址已複製'); close(); } }, '複製網址')
      ])
    ]));
    var byNav = false;
    dlg.addEventListener('close', function () { if (!byNav) App.nav.done('share'); dlg.remove(); if (opener && opener.focus) opener.focus(); });
    var opener = document.activeElement;
    document.body.appendChild(dlg);
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
    App.nav.push('share', function () { byNav = true; dlg.close(); });
  }

  // ---------- 打開分享網址 ----------
  function parseCoord(v) {
    var m = /^(-?\d{1,3}\.\d{1,7}),(-?\d{1,3}\.\d{1,7})(?:,(\d{1,2}(?:\.\d)?))?$/.exec(v || '');
    if (!m) return null;
    var lat = +m[1], lon = +m[2];
    if (lat < BOX.latMin || lat > BOX.latMax || lon < BOX.lonMin || lon > BOX.lonMax) return null;
    return { lat: lat, lon: lon, zoom: m[3] ? Math.min(20, Math.max(6, +m[3])) : null };
  }
  function cleanName(v, fallback) {
    v = String(v || '').replace(/[\u0000-\u001F<>]/g, '').trim().slice(0, 60);
    return v || fallback;
  }

  /** 讀網址參數：回傳 { from, to, timeMode, when, travel, map }（不合法的參數就是 null） */
  function readUrl(search) {
    var p = new URLSearchParams(search);
    var out = { from: null, to: null, timeMode: 'now', when: '', travel: null, map: null };
    [['from', 'fn'], ['to', 'tn']].forEach(function (k) {
      var c = parseCoord(p.get(k[0]));
      if (c) out[k[0]] = { id: 'pin:' + c.lat + ',' + c.lon, kind: 'pin', lat: c.lat, lon: c.lon,
        name: cleanName(p.get(k[1]), c.lat.toFixed(5) + ', ' + c.lon.toFixed(5)) };
    });
    var t = p.get('t');
    if (t && t !== 'now' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(t) && !isNaN(new Date(t).getTime())) {
      out.timeMode = p.get('m') === 'arrive' ? 'arrive' : 'depart';
      out.when = t;
    }
    if (p.get('travel') === 'walk') out.travel = 'walk';
    var m = parseCoord(p.get('map'));
    if (m) out.map = m;
    var base = p.get('base');
    if (base && App.map && App.map.BASEMAPS[base]) out.base = base;
    if (p.has('layers')) {  // 不認得的圖層名稱略過
      var known = App.live ? App.live.IDS : [];
      out.layers = (p.get('layers') || '').split(',').filter(function (x) { return known.indexOf(x) >= 0; });
    }
    out.invalid = [];
    if (p.get('from') && !out.from) out.invalid.push('起點座標');
    if (p.get('to') && !out.to) out.invalid.push('終點座標');
    if (p.get('map') && !out.map) out.invalid.push('地圖位置');
    if (p.get('t') && p.get('t') !== 'now' && !out.when) out.invalid.push('時間');
    return out;
  }

  function applyUrl() {
    if (!location.search) return;
    var r = readUrl(location.search);
    if (r.invalid.length) App.toast('分享網址裡的' + r.invalid.join('、') + '看不懂，已略過');
    if (r.base) { App.map.setBasemap(r.base); $('#basemap-select').val(r.base); }
    if (r.layers && App.live) App.live.setLayers(r.layers);
    if (r.map) App.map.flyTo(r.map.lon, r.map.lat, r.map.zoom || 15);
    // 固定時間的行程已經過了：改成現在出發，並說明
    if (r.when && new Date(r.when).getTime() < Date.now() - 5 * 60000) {
      App.toast('分享的時間（' + r.when.replace('T', ' ') + '）已經過了，改成現在出發');
      r.timeMode = 'now';
      r.when = '';
    }
    if (r.from || r.to) {
      var S = App.search;
      if (r.from) S.setFrom(r.from);
      if (r.to) S.setTo(r.to);
      S.timeMode = r.timeMode;
      S.when = r.when;
      if (r.travel) S.options = $.extend({}, S.options, { travel: r.travel });
      S.summary = null;
      App.setTab('search');
      S.render();
      if (r.from && r.to) S.submit();
    }
    // 網址清掉參數，重新整理時不會再查一次
    if (history.replaceState) history.replaceState(null, '', location.pathname);
  }

  App.share = {
    readUrl: readUrl,
    tripLink: tripLink,
    button: function (q, j) {
      if (!q) return null;
      return h('button', { type: 'button', class: 'btn-secondary share-btn', onclick: function () {
        preview('分享這個行程' + (j ? '（' + App.fmt.time(j.depart) + ' 出發）' : ''), tripLink(q));
      } }, [App.icon('M12 3v12M7 8l5-5 5 5M5 14v6h14v-6'), h('span', null, '分享')]);
    },
    map: function () { preview('分享地圖位置', mapLink()); }
  };
  App.on('ready', function () { setTimeout(applyUrl, 0); });
})(window.App);
