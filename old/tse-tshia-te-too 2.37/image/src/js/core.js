// 共用小工具：時間格式、運具顏色、存在瀏覽器裡的設定、呼叫後端 PHP。
// 所有程式都放在 window.App 底下，不會跟其他函式庫撞名。
window.App = window.App || {};

(function (App) {
  'use strict';

  // ---------- 時間、距離（一律用台灣時間顯示） ----------
  var TZ = 'Asia/Taipei';
  var clockFmt = new Intl.DateTimeFormat('zh-TW', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });  // 24 小時制，半夜是 00:05 不是 24:05
  var dayKeyFmt = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
  var dayLongFmt = new Intl.DateTimeFormat('zh-TW', { timeZone: TZ, month: 'numeric', day: 'numeric', weekday: 'short' });

  App.fmt = {
    time: function (iso) {
      if (!iso) return '--:--';
      var d = new Date(iso);
      return isNaN(d.getTime()) ? '--:--' : clockFmt.format(d).replace(/^24/, '00');
    },
    duration: function (seconds) {
      if (seconds == null || !isFinite(seconds)) return '';
      var mins = Math.max(1, Math.round(seconds / 60));
      if (mins < 60) return mins + ' 分';
      var h = Math.floor(mins / 60), m = mins % 60;
      return m ? h + ' 小時 ' + m + ' 分' : h + ' 小時';
    },
    distance: function (m) {
      if (m == null || !isFinite(m)) return '';
      return m < 1000 ? (Math.round(m / 10) * 10 || m) + ' 公尺' : (m / 1000).toFixed(1) + ' 公里';
    },
    /** 「今天」「明天」或「12/5（六）」 */
    day: function (iso, now) {
      if (!iso) return '';
      var d = new Date(iso);
      if (isNaN(d.getTime())) return '';
      now = now || new Date();
      var k = dayKeyFmt.format(d);
      if (k === dayKeyFmt.format(now)) return '今天';
      if (k === dayKeyFmt.format(new Date(now.getTime() + 86400000))) return '明天';
      return dayLongFmt.format(d).replace(/\s/g, '');
    },
    fare: function (fare, partial) {
      if (fare == null) return '';
      return (partial ? '約 ' : '') + 'NT$' + Number(fare).toLocaleString('zh-TW') + (partial ? ' 起' : '');
    },
    secondsBetween: function (a, b) {
      if (!a || !b) return null;
      var s = (new Date(b).getTime() - new Date(a).getTime()) / 1000;
      return isFinite(s) ? s : null;
    },
    /** datetime-local 輸入框用的格式：2026-12-05T08:30（台灣時間） */
    localInput: function (date) {
      var parts = {};
      new Intl.DateTimeFormat('en-CA', {
        timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false
      }).formatToParts(date).forEach(function (p) { parts[p.type] = p.value; });
      return parts.year + '-' + parts.month + '-' + parts.day + 'T' + (parts.hour === '24' ? '00' : parts.hour) + ':' + parts.minute;
    },
    addMinutes: function (iso, minutes) {
      return App.fmt.localInput(new Date(new Date(iso).getTime() + minutes * 60000));
    }
  };

  // ---------- 運具的名稱、代表字、顏色 ----------
  var MODE_INFO = {
    walk: { label: '步行', glyph: '走', color: '#7A8B93', ink: '#FFFFFF' },
    wait: { label: '等車', glyph: '等', color: '#B7C3C8', ink: '#1C2A32' },
    station: { label: '進出站', glyph: '站', color: '#7A8B93', ink: '#FFFFFF' },
    bike: { label: 'YouBike', glyph: '單', color: '#E8A800', ink: '#2A2100' },
    bus: { label: '公車', glyph: '公', color: '#0E8A9A', ink: '#FFFFFF' },
    metro: { label: '捷運', glyph: '捷', color: '#6E4BB0', ink: '#FFFFFF' },
    lightrail: { label: '輕軌', glyph: '輕', color: '#3E9C6A', ink: '#FFFFFF' },
    tra: { label: '臺鐵', glyph: '鐵', color: '#1F5FAD', ink: '#FFFFFF' },
    thsr: { label: '高鐵', glyph: '高', color: '#E0661C', ink: '#FFFFFF' },
    ferry: { label: '渡輪', glyph: '船', color: '#455A64', ink: '#FFFFFF' },
    cable: { label: '纜車', glyph: '纜', color: '#5B8C2A', ink: '#FFFFFF' },
    air: { label: '航空', glyph: '機', color: '#2B6CD6', ink: '#FFFFFF' },
    flight: { label: '飛機', glyph: '機', color: '#2B6CD6', ink: '#FFFFFF' },
    ship: { label: '船舶', glyph: '船', color: '#455A64', ink: '#FFFFFF' },
    transit: { label: '大眾運輸', glyph: '車', color: '#4C5D66', ink: '#FFFFFF' }
  };
  var KIND_GLYPH = { place: '地', here: '我', pin: '點' };

  App.modes = {
    INFO: MODE_INFO,
    HUB_COLOR: '#1C2A32',
    PLACE_KIND_LABEL: {
      thsr: '高鐵', tra: '臺鐵', metro: '捷運', lightrail: '輕軌', bus: '公車', bike: 'YouBike',
      hub: '轉乘站區', place: '地點', here: '我的位置', pin: '地圖上的點', air: '機場', ferry: '港口'
    },
    info: function (mode) { return MODE_INFO[mode] || MODE_INFO.transit; },
    /** 淺色底要用深色字才看得清楚 */
    textOn: function (hex) {
      var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
      if (!m) return '#FFFFFF';
      var n = parseInt(m[1], 16);
      var lum = [n >> 16, (n >> 8) & 255, n & 255].map(function (v) {
        var c = v / 255;
        return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
      });
      return 0.2126 * lum[0] + 0.7152 * lum[1] + 0.0722 * lum[2] > 0.42 ? '#1C2A32' : '#FFFFFF';
    },
    isQuiet: function (mode) { return mode === 'walk' || mode === 'wait' || mode === 'station'; },
    /**
     * 小字標籤的底色：白字在路線色上對比不到 4.5:1（例如公車青綠 #0E8A9A 只有 4.1）就稍微加深，
     * 地圖上的路線線條仍用原本的路線色。
     */
    chipBg: function (hex) {
      var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
      if (!m || App.modes.textOn(hex) !== '#FFFFFF') return hex;
      var n = parseInt(m[1], 16), c = [n >> 16, (n >> 8) & 255, n & 255];
      var L = function (x) { var l = x.map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2]; };
      for (var i = 0; i < 12 && 1.05 / (L(c) + 0.05) < 4.6; i++) c = c.map(function (v) { return Math.round(v * 0.95); });
      return '#' + c.map(function (v) { return ('0' + v.toString(16)).slice(-2); }).join('').toUpperCase();
    },
    legColor: function (leg) { return leg.color || App.modes.info(leg.mode).color; },
    legTitle: function (leg) {
      if (leg.mode === 'walk') return '步行';
      if (leg.mode === 'wait') return '等車';
      if (leg.mode === 'station') return leg.name || '進站';
      if (leg.mode === 'bike') return 'YouBike';
      // 臺鐵、高鐵：寫車種＋車次（「自強 152 次」「高鐵 0123 次」），不是「基隆-嘉義」這種區間名稱
      if ((leg.mode === 'tra' || leg.mode === 'thsr') && leg.train_no) return (leg.train_type || (leg.mode === 'thsr' ? '高鐵' : '')) + ' ' + leg.train_no + ' 次';
      return leg.line || leg.name || App.modes.info(leg.mode).label;
    },
    /** 站點種類 → 圓角方塊裡的字和顏色 */
    placeGlyph: function (kind) {
      if (kind === 'hub') return { glyph: '轉', color: App.modes.HUB_COLOR, ink: '#FFFFFF' };
      if (KIND_GLYPH[kind]) return { glyph: KIND_GLYPH[kind], color: '#4C5D66', ink: '#FFFFFF' };
      var info = App.modes.info(kind);
      return { glyph: info.glyph, color: info.color, ink: info.ink };
    },
    /** 候選清單第二行：系統、站碼、縣市（同名的站分得出來：「臺北捷運　BL18　臺北市」「臺中捷運　G8　臺中市」） */
    placeDetail: function (p) {
      var label = App.modes.PLACE_KIND_LABEL[p.kind];
      var parts = [label && p.kind !== 'place' ? (p.operator || label) : p.operator];
      if (p.codes && p.codes.length) parts.push(p.codes.join('／'));
      else if (p.lines && p.lines.length) parts.push(p.lines.slice(0, 6).join('、') + (p.lines.length > 6 ? '…' : ''));
      if (p.city_name && (!p.operator || p.operator.indexOf(p.city_name.slice(0, 2)) < 0)) parts.push(p.city_name);
      if (p.distance != null) parts.push(App.fmt.distance(p.distance));
      return parts.filter(Boolean).join('　');
    }
  };

  // ---------- 存在這個瀏覽器裡的資料（常用地點、行程、設定） ----------
  var PREFIX = 'ttm.';
  App.store = {
    load: function (key, fallback) {
      try {
        var raw = localStorage.getItem(PREFIX + key);
        return raw === null ? fallback : JSON.parse(raw);
      } catch (e) {
        return fallback;
      }
    },
    save: function (key, value) {
      try { localStorage.setItem(PREFIX + key, JSON.stringify(value)); } catch (e) { /* 存不了也沒關係 */ }
    }
  };

  // ---------- 呼叫後端 PHP（課堂上的 jQuery AJAX） ----------
  /**
   * App.api('search.php', { q: '公館' }) 回傳 Promise。
   * 失敗時 reject 一個 Error，message 是 PHP 回傳的 detail；資料還在準備（HTTP 202）時 error.loading = true。
   */
  App.api = function (file, data, options) {
    options = options || {};
    return new Promise(function (resolve, reject) {
      var xhr = $.ajax({
        url: 'api/' + file,
        type: options.method || 'GET',
        data: options.method === 'POST' ? JSON.stringify(data || {}) : data,
        contentType: options.method === 'POST' ? 'application/json; charset=utf-8' : undefined,
        dataType: 'json',
        timeout: options.timeout || 60000,
        success: function (result, status, jq) {
          if (jq.status === 202) {
            var e = new Error((result && result.detail) || '資料準備中，稍後再試');
            e.loading = true;
            reject(e);
          } else {
            resolve(result);
          }
        },
        error: function (jq, status) {
          if (status === 'abort') {
            var aborted = new Error('取消');
            aborted.aborted = true;
            return reject(aborted);
          }
          var detail = jq.responseJSON && jq.responseJSON.detail;
          var err = new Error(detail || (status === 'timeout' ? '伺服器太久沒回應' : '連不上伺服器（' + (jq.status || '沒有回應') + '）'));
          err.status = jq.status;
          reject(err);
        }
      });
      if (options.signal) options.signal.onabort = function () { xhr.abort(); };
    });
  };

  // ---------- 建立 HTML 元素（用 textContent，資料裡的文字不會被當成程式碼） ----------
  /** App.h('div', { class: 'x', onclick: fn }, ['文字', App.h('b', null, '粗體')]) */
  App.h = function (tag, attrs, children) {
    var el = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var v = attrs[k];
        if (v == null || v === false) return;
        if (k.indexOf('on') === 0 && typeof v === 'function') el.addEventListener(k.slice(2), v);
        else if (k === 'style' && typeof v === 'object') {
          Object.keys(v).forEach(function (prop) {  // --c 這種 CSS 變數要用 setProperty
            if (prop.indexOf('--') === 0) el.style.setProperty(prop, v[prop]);
            else el.style[prop] = v[prop];
          });
        }
        else if (k === 'html') el.innerHTML = v; // 只給程式裡寫死的圖示（SVG）用
        else el.setAttribute(k, v === true ? '' : v);
      });
    }
    [].concat(children == null ? [] : children).forEach(function (c) {
      if (c == null || c === false) return;
      el.appendChild(c instanceof Node ? c : document.createTextNode(String(c)));
    });
    return el;
  };

  /** 小圖示（SVG 路徑都是程式裡寫死的） */
  // ---------- 重畫畫面後，鍵盤焦點回到「同一個」按鈕（驗收單 P1：切換指定抵達、展開選項、從看板返回後焦點跑到頁首） ----------
  /** 記下焦點所在元素的特徵：id／data-fkey 優先，否則用標籤、角色、名稱 */
  App.focusKey = function (el) {
    if (!el || el === document.body || el === document.documentElement || !el.tagName) return null;
    return { id: el.id || '', fkey: el.getAttribute('data-fkey') || '', tag: el.tagName, role: el.getAttribute('role') || '',
      label: el.getAttribute('aria-label') || '', text: (el.textContent || '').trim().slice(0, 40), name: el.getAttribute('name') || '',
      cls: (el.className && el.className.baseVal == null ? String(el.className) : '').split(/\s+/).filter(function (c) { return c && !/^is-/.test(c); }).sort().join(' ') };
  };
  /** 依特徵找回元素並聚焦（不捲動）；找到回傳 true */
  App.restoreFocus = function (key, root) {
    if (!key) return false;
    root = root || document;
    var el = key.id ? document.getElementById(key.id) : null;
    if (!el && key.fkey) el = root.querySelector('[data-fkey="' + key.fkey.replace(/"/g, '') + '"]');
    if (!el) {
      var cands = Array.prototype.filter.call(root.querySelectorAll(key.tag), function (x) {
        if (x.offsetParent === null && getComputedStyle(x).position !== 'fixed') return false;  // 看不到的不算
        var k = App.focusKey(x);
        return k.role === key.role && k.label === key.label && k.name === key.name && k.cls === key.cls;
      });
      el = cands.filter(function (x) { return (x.textContent || '').trim().slice(0, 40) === key.text; })[0] || (cands.length === 1 ? cands[0] : null);
    }
    if (!el || typeof el.focus !== 'function') return false;
    el.focus({ preventScroll: true });
    return document.activeElement === el;
  };
  /** 包住會重畫 root 的函式：焦點原本在 root 裡面，重畫後放回同一個元素 */
  App.keepFocus = function (root, fn) {
    var host = typeof root === 'string' ? document.querySelector(root) : root;
    var active = document.activeElement;
    var key = host && active && host.contains(active) ? App.focusKey(active) : null;
    var r = fn();
    if (key) App.restoreFocus(key, typeof root === 'string' ? document.querySelector(root) || document : host);
    return r;
  };

  App.icon = function (path, viewBox) {
    var span = document.createElement('span');
    span.innerHTML = '<svg viewBox="' + (viewBox || '0 0 24 24') + '" aria-hidden="true"><path d="' + path + '"/></svg>';
    return span.firstChild;
  };

  /** 圓角方塊：運具代表字，例如「公」「捷」 */
  App.chip = function (kind, extraClass) {
    var g = App.modes.placeGlyph(kind);
    return App.h('span', { class: 'kind-chip' + (extraClass ? ' ' + extraClass : ''), style: { background: g.color, color: g.ink },
      'aria-hidden': 'true' }, App.placeIcon(kind, g, 15) || g.glyph);
  };

  /** 車站種類的小圖示（SVG 正面剪影）；沒有圖示的種類回傳 null */
  App.placeIcon = function (kind, g, height) {
    var V = App.vehicles;
    var k = V && V.placeKind(kind);
    if (!k) return null;
    g = g || App.modes.placeGlyph(kind);
    return V.glyph(k, g.ink, g.color, height || 15, true);
  };

  /** 簡單的事件中心：App.on('board', fn)、App.emit('board', place) */
  var handlers = {};
  App.on = function (name, fn) { (handlers[name] = handlers[name] || []).push(fn); };
  /** 測試、除錯用：每種事件有幾個接收者（重複綁定時這個數字會一直變大） */
  App.listenerCounts = function () { var o = {}; Object.keys(handlers).forEach(function (k) { o[k] = handlers[k].length; }); return o; };
  App.emit = function (name) {
    var args = [].slice.call(arguments, 1);
    (handlers[name] || []).forEach(function (fn) { fn.apply(null, args); });
  };
})(window.App);
