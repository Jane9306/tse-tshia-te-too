// 查詢分頁的表單：出發地、目的地、時間、選項，加上常用地點和最近搜尋。
// 按「搜尋行程」後交給 journey.js（路線規劃結果、行程詳細）。
(function (App) {
  'use strict';

  var ALL_MODES = [3, 4, 6, 7, 5, 8, 9];  // TDX 運具代碼：3 高鐵 4 臺鐵 6 捷運 7 輕軌 5 公車 8 渡輪 9 纜車
  var MODE_CODES = { 3: 'thsr', 4: 'tra', 6: 'metro', 7: 'lightrail', 5: 'bus', 8: 'ferry', 9: 'cable' };
  var TRANSFER_CHOICES = [0, 3, 5, 10];
  var DEFAULT_OPTIONS = { modes: ALL_MODES.slice(), bikeStart: false, bikeEnd: false, minTransfer: 0 };
  /** r12.1：YouBike 分成「起點騎」「終點騎」兩個開關；舊的設定（bike：頭尾都騎）轉成兩個都開 */
  function upgradeOptions(o) {
    o = $.extend({}, DEFAULT_OPTIONS, o || {});
    if (o.bike != null) {
      if (o.bike && o.bikeStart !== true && o.bikeEnd !== true) { o.bikeStart = true; o.bikeEnd = true; }
      delete o.bike;
    }
    return o;
  }
  var DEFAULT_FAVORITES = [{ key: 'home', label: '住家', place: null }, { key: 'school', label: '學校', place: null }];
  var TIME_MODES = [{ id: 'now', label: '現在出發' }, { id: 'depart', label: '指定出發' }, { id: 'arrive', label: '指定抵達' }];

  var S = App.search = {
    ALL_MODES: ALL_MODES,
    DEFAULT_OPTIONS: DEFAULT_OPTIONS,
    from: null,
    to: null,
    timeMode: 'now',
    when: '',
    options: null,  // 下面用 upgradeOptions 讀
    favorites: App.store.load('favorites', DEFAULT_FAVORITES),
    recent: App.store.load('recent', []),
    summary: null,   // 有結果時表單收成一行摘要；按「修改」才展開
    busy: false,
    optionsOpen: false,
    expanded: false,  // 手機首頁：按了「你想去哪裡？」才展開整張表單
    folded: false     // 手機：打開圖層面板時暫時收起表單（填到一半的內容保留）
  };
  var inputs = {};
  S.options = upgradeOptions(App.store.load('search-options', DEFAULT_OPTIONS));
  S.upgradeOptions = upgradeOptions;

  /** 選項的一句話摘要，例如「不搭高鐵、公車・可騎 YouBike 到車站・轉乘至少 5 分」 */
  S.optionsText = function (o) {
    if (!o) return '';
    if (o.travel === 'walk') return '步行';
    var parts = [];
    var off = ALL_MODES.filter(function (m) { return o.modes.indexOf(m) < 0; })
      .map(function (m) { return App.modes.info(MODE_CODES[m]).label; });
    if (off.length) parts.push('不搭' + off.join('、'));
    if (o.bikeStart && o.bikeEnd) parts.push('起點、終點騎 YouBike');
    else if (o.bikeStart) parts.push('起點騎 YouBike');
    else if (o.bikeEnd) parts.push('終點騎 YouBike');
    if (o.minTransfer) parts.push('轉乘至少 ' + o.minTransfer + ' 分');
    return parts.join('・');
  };

  /** 「現在出發」「今天 08:30 出發」「明天 09:00 前抵達」 */
  S.whenText = function (q) {
    if (q.timeMode === 'now') return '現在出發';
    var d = new Date(q.when);
    if (isNaN(d.getTime())) return '';
    var iso = d.toISOString();
    return App.fmt.day(iso) + ' ' + App.fmt.time(iso) + ' ' + (q.timeMode === 'arrive' ? '前抵達' : '出發');
  };

  function refreshCompact() { if (document.querySelector('#search-form .search-compact')) render(); }
  S.setFrom = function (p) { S.from = p; if (inputs.from) inputs.from.set(p); markers(); updateButton(); refreshCompact(); };
  S.setTo = function (p) { S.to = p; if (inputs.to) inputs.to.set(p); markers(); updateButton(); refreshCompact(); };
  S.saveFavorites = function (list) { S.favorites = list; App.store.save('favorites', list); };

  function markers() {
    App.map.setMarkers({ from: S.from, to: S.to });
  }

  /** 還缺什麼：按鈕不灰掉不說原因，直接寫缺哪一個（Samsung 深色模式下灰色按鈕很難分辨能不能按） */
  function missingText() {
    if (S.from && S.to) return '';
    return !S.from && !S.to ? '請選出發地和目的地' : !S.from ? '還沒選出發地' : '還沒選目的地';
  }
  function updateButton() {
    var miss = missingText();
    $('#search-btn').prop('disabled', S.busy).toggleClass('is-incomplete', !!miss).attr('aria-describedby', miss ? 'search-miss' : null)
      .text(S.busy ? '查詢中…' : '搜尋行程');
    $('#search-miss').text(miss).prop('hidden', !miss);
  }

  // ---------- 手機首頁：一條「你想去哪裡？」（地圖露出 65–75%），點了才展開 ----------
  var wideMq = window.matchMedia('(min-width: 900px)');
  function isMobile() { return !wideMq.matches; }
  /** 出發地是預設的「我的位置」（使用者自己沒填過）：首頁還是當成空的表單（手機收成一條搜尋列、地圖露出來） */
  function fromIsDefault() { return !S.from || (S.from.id === 'here' && (S.from.pending || S.from.auto)); }
  function isCompact() {
    if (!isMobile() || S.summary) return false;
    if (S.folded) return true;
    var hasRes = App.journey && App.journey.hasResults && App.journey.hasResults();
    return !S.expanded && fromIsDefault() && !S.to && !hasRes;
  }
  function compactClass() {
    var plan = !App.lookup || App.lookup.mode() === 'plan';
    var app = document.getElementById('app');
    app.classList.toggle('is-home-compact', isCompact() && plan);
    app.classList.toggle('has-search-sum', !!S.summary && plan && isMobile());
  }
  S.expand = function (focusRole) {
    S.expanded = true;
    S.folded = false;
    render();
    var r = focusRole || (S.from && !S.to ? 'to' : !S.from && S.to ? 'from' : 'to');
    setTimeout(function () { if (inputs[r]) inputs[r].focus(); }, 40);
  };
  /** 圖層面板打開／關上：手機暫時收起、再展開表單；草稿不動 */
  S.fold = function (on) {
    if (!isMobile() || S.summary) return;
    if (on && $('#search-form .search-card').length === 0) return;  // 已經是精簡的
    S.folded = !!on;
    var ae = document.activeElement;
    if (on && ae && ae.matches && ae.matches('#search-form input')) ae.blur();  // 收鍵盤
    render();
  };
  function compactBar() {
    var draft = S.from || S.to;
    var label = draft ? (S.from ? S.from.name : '出發地？') + ' → ' + (S.to ? S.to.name : '目的地？') : '你想去哪裡？';
    var bar = App.h('button', { type: 'button', class: 'sc-bar', 'aria-label': draft ? '繼續填寫：' + label : '你想去哪裡？輸入目的地',
      onclick: function () { S.expand(); } }, [
      App.h('span', { class: 'sc-ico', 'aria-hidden': 'true', html: '<svg viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="6"/><path d="M15 15l5.5 5.5"/></svg>' }),
      App.h('span', { class: 'sc-text' + (draft ? ' is-draft' : '') }, label)]);
    var look = App.h('button', { type: 'button', class: 'sc-lookup', onclick: function () { if (App.lookup) App.lookup.setMode('lookup'); } },
      [App.icon('M5 16V6a3 3 0 0 1 3-3h8a3 3 0 0 1 3 3v10M5 12h14M8 20l1-3M16 20l-1-3'), App.h('span', null, '查路線')]);
    var favs = S.favorites.filter(function (f) { return f.place; }).map(function (f) {
      return App.h('button', { type: 'button', class: 'fav-chip', title: '到' + f.place.name, onclick: function () { S.setTo(f.place); S.expand('from'); } },
        [favIcon(f.key), App.h('span', null, f.label)]);
    });
    var rec = S.recent.slice(0, 2).map(function (r) {
      return App.h('button', { type: 'button', class: 'fav-chip is-recent', title: r.from.name + ' 到 ' + r.to.name,
        onclick: function () { S.setFrom(r.from); S.setTo(r.to); S.expanded = true; render(); submit(); } }, [App.h('span', null, r.to.name)]);
    });
    return App.h('div', { class: 'search-compact' }, [
      App.h('div', { class: 'sc-row' }, [bar, look]),
      favs.length || rec.length ? App.h('div', { class: 'sc-chips', 'aria-label': '常用地點與最近搜尋' }, favs.concat(rec)) : null
    ]);
  }

  function favIcon(key) {
    var d = key === 'home' ? 'M2 8 8 2.5 14 8M4 7v6.5h3V10h2v3.5h3V7'
      : key === 'school' ? 'M1 6l7-3.5L15 6 8 9.5zM4 7.5V11c1 1.2 2.4 1.8 4 1.8s3-.6 4-1.8V7.5'
        : 'M8 14s5-4.6 5-8.2A5 5 0 0 0 3 5.8C3 9.4 8 14 8 14z';
    var extra = key === 'home' || key === 'school' ? '' : '<circle cx="8" cy="6" r="1.8"/>';
    var span = document.createElement('span');
    span.innerHTML = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="' + d + '"/>' + extra + '</svg>';
    return span.firstChild;
  }
  S.favIcon = favIcon;

  function arrow() {
    var span = document.createElement('span');
    span.innerHTML = '<svg viewBox="0 0 20 10" aria-label="到"><path d="M1 5h17M14 1l4 4-4 4"/></svg>';
    return span.firstChild;
  }
  S.arrow = arrow;

  // ---------- 選項 ----------
  function optionsBox() {
    var o = S.options;
    var summary = S.optionsText(o);
    var box = App.h('div', { class: 'opts' });
    var toggle = App.h('button', { type: 'button', class: 'opts-toggle', 'aria-expanded': S.optionsOpen ? 'true' : 'false',
      html: '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 4h7M12 4h2M2 12h2M7 12h7"/><circle cx="10.5" cy="4" r="1.6"/><circle cx="5.5" cy="12" r="1.6"/></svg>' });
    toggle.appendChild(App.h('span', null, '選項'));
    toggle.appendChild(App.h('span', { class: 'opts-sum' }, summary || '全部交通工具'));
    toggle.addEventListener('click', function () { S.optionsOpen = !S.optionsOpen; render(); });
    box.appendChild(toggle);
    if (!S.optionsOpen) return box;

    var set = function (next) {
      S.options = next;
      App.store.save('search-options', next);
      render();
    };
    var modes = App.h('div', { class: 'opts-modes' }, ALL_MODES.map(function (m) {
      var kind = MODE_CODES[m], info = App.modes.info(kind), on = o.modes.indexOf(m) >= 0;
      var btn = App.h('button', { type: 'button', class: 'mode-chip', 'aria-pressed': on ? 'true' : 'false',
        style: { '--c': info.color, '--ci': info.ink } }, [
        App.vehicles.isVehicle(kind) ? App.vehicles.glyph(kind, on ? info.ink : info.color, on ? info.color : 'var(--panel)', 10) : null,
        info.label
      ]);
      btn.addEventListener('click', function () {
        if (on && o.modes.length === 1) return;  // 至少留一種
        set($.extend({}, o, { modes: on ? o.modes.filter(function (x) { return x !== m; }) : o.modes.concat([m]) }));
      });
      return btn;
    }));
    // YouBike：起點騎（騎到比較快的車站上車）、終點騎（下車後騎到目的地），分開開關
    var bikeSwitch = function (key, label, tip) {
      var input = App.h('input', { type: 'checkbox', role: 'switch', checked: !!o[key], 'aria-checked': o[key] ? 'true' : 'false' });
      input.addEventListener('change', function () { var x = {}; x[key] = input.checked; set($.extend({}, o, x)); });
      return App.h('label', { class: 'opts-check opts-switch' + (o[key] ? ' is-on' : '') }, [input, App.h('span', { title: tip }, label),
        App.h('b', { class: 'opts-state', 'aria-hidden': 'true' }, o[key] ? '開' : '關')]);
    };
    var transfer = App.h('select', null, TRANSFER_CHOICES.map(function (m) {
      return App.h('option', { value: m, selected: m === o.minTransfer }, m ? m + ' 分鐘' : '不限');
    }));
    transfer.addEventListener('change', function () { set($.extend({}, o, { minTransfer: Number(transfer.value) })); });
    box.appendChild(App.h('div', { class: 'opts-body' }, [
      App.h('p', { class: 'opts-label' }, '交通工具'), modes,
      bikeSwitch('bikeStart', '起點騎 YouBike', '從出發地騎 YouBike 到比較快的車站上車；也會比較走路的走法，留比較快的'),
      bikeSwitch('bikeEnd', '終點騎 YouBike', '下車後騎 YouBike 到目的地；也會比較走路的走法，留比較快的'),
      App.h('label', { class: 'opts-row' }, [App.h('span', null, '轉乘至少留'), transfer]),
      summary ? App.h('button', { type: 'button', class: 'link-btn opts-reset', onclick: function () { set($.extend({}, DEFAULT_OPTIONS)); } }, '恢復預設') : null
    ]));
    return box;
  }

  // ---------- 整個表單 ----------
  /** 重畫查詢表單；焦點原本在表單裡就放回同一個按鈕（鍵盤操作不會跳回頁首） */
  function render() {
    App.keepFocus('#search-form', draw);
  }
  function draw() {
    var $host = $('#search-form').empty();
    compactClass();
    if (isCompact()) { $host.append(compactBar()); return; }
    if (S.summary) {
      var q = S.summary;
      var edit = App.h('button', { type: 'button', class: 'btn-secondary',
        html: '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M10.5 2.5l3 3L6 13H3v-3z"/></svg>修改' });
      edit.addEventListener('click', function () { S.edit(); });
      $host.append(App.h('div', { class: 'search-sum' }, [
        App.h('div', { class: 'search-sum-text' }, [
          App.h('p', { class: 'search-sum-route' }, [App.h('span', null, q.from.name), arrow(), App.h('span', null, q.to.name)]),
          App.h('p', { class: 'search-sum-when' }, [S.whenText(q), S.optionsText(q.options)].filter(Boolean).join('・'))
        ]),
        edit
      ]));
      return;
    }

    inputs.from = App.placeInput({ label: '出發地', marker: 'origin', placeholder: '出發地：車站、地址或地標', value: S.from,
      favorites: function () { return S.favorites; }, near: function () { return S.to; }, onChange: function (p) { S.from = p; markers(); updateButton(); afterPick('from', p); } });
    inputs.to = App.placeInput({ label: '目的地', marker: 'destination', placeholder: '目的地', value: S.to,
      favorites: function () { return S.favorites; }, near: function () { return S.from; }, onChange: function (p) { S.to = p; markers(); updateButton(); afterPick('to', p); } });
    inputs.from.set(S.from);
    inputs.to.set(S.to);
    var swap = App.h('button', { type: 'button', class: 'swap-btn', 'aria-label': '交換出發地和目的地',
      html: '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M6 3v14M6 3 3 6M6 3l3 3M14 17V3M14 17l-3-3M14 17l3-3"/></svg>' });
    swap.addEventListener('click', function () {
      var f = S.from;
      S.setFrom(S.to);
      S.setTo(f);
    });

    var seg = App.h('div', { class: 'seg', role: 'radiogroup', 'aria-label': '時間' }, TIME_MODES.map(function (m) {
      var b = App.h('button', { type: 'button', role: 'radio', 'aria-checked': S.timeMode === m.id ? 'true' : 'false',
        class: S.timeMode === m.id ? 'is-on' : '' }, m.label);
      b.addEventListener('click', function () {
        S.timeMode = m.id;
        if (m.id !== 'now' && !S.when) S.when = App.fmt.localInput(new Date(Date.now() + 15 * 60000));
        render();
      });
      return b;
    }));
    var when = S.timeMode !== 'now' ? whenPicker(S.timeMode === 'arrive' ? '抵達' : '出發') : null;

    // 導航方式：大眾運輸（TDX 規劃）或步行
    var travel = S.options.travel === 'walk' ? 'walk' : 'transit';
    var travelSeg = App.h('div', { class: 'travel-seg', role: 'radiogroup', 'aria-label': '導航方式' }, [['transit', '大眾運輸', 'M7 3h10a3 3 0 0 1 3 3v9a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a3 3 0 0 1 3-3zM4 11h16M8 21l2-4M16 21l-2-4M8 14h.01M16 14h.01'],
      ['walk', '步行', 'M13 4.5a1.5 1.5 0 1 0 0-.01M10 21l2-6 3 3v3M8 12l2-4h4l2 4M12 15l-1-4']].map(function (m) {
      var b = App.h('button', { type: 'button', role: 'radio', 'aria-checked': travel === m[0] ? 'true' : 'false', class: 'travel-btn' + (travel === m[0] ? ' is-on' : '') },
        [App.icon(m[2]), App.h('span', null, m[1])]);
      b.addEventListener('click', function () {
        S.options = $.extend({}, S.options, { travel: m[0] });
        App.store.save('search-options', S.options);
        render();
      });
      return b;
    }));

    var form = App.h('form', { class: 'search', 'aria-label': '查詢行程' }, [
      App.h('div', { class: 'search-card' }, [
        travelSeg,
        App.h('div', { class: 'od' }, [App.h('div', { class: 'od-inputs' }, [inputs.from.el, inputs.to.el]), swap]),
        App.h('fieldset', { class: 'time-row' }, [App.h('legend', { class: 'visually-hidden' }, '出發時間'), seg, when]),
        travel === 'walk' ? null : optionsBox(),
        App.h('p', { class: 'search-miss', id: 'search-miss', hidden: true, 'aria-live': 'polite' }),
        App.h('button', { type: 'submit', class: 'btn-primary search-btn', id: 'search-btn' }, '搜尋行程')
      ]),
      // 手機：表單是空的時候可以收回去，讓地圖露出來
      isMobile() && fromIsDefault() && !S.to && !(App.journey && App.journey.hasResults && App.journey.hasResults())
        ? App.h('button', { type: 'button', class: 'link-btn sc-collapse', onclick: function () { S.expanded = false; render(); } }, '收起，看地圖') : null
    ]);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!S.busy && missingText()) {  // 缺起點或終點：說缺哪個、游標移過去
        var r = !S.from ? 'from' : 'to';
        $('#search-miss').text(missingText()).prop('hidden', false);
        if (inputs[r]) inputs[r].focus();
        return;
      }
      submit();
    });
    if (!App.journey || !App.journey.hasResults()) form.appendChild(shortcuts());
    $host.append(form);
    updateButton();
  }
  S.render = render;

  /**
   * 日期＋時（00–23）＋分：一律 24 小時制。
   * 手機內建的日期時間選擇器會照手機設定顯示「下午 1:00」，網頁沒辦法改，所以自己做三個下拉選單。
   */
  var WEEK = '日一二三四五六';
  function pad2(n) { return (n < 10 ? '0' : '') + n; }
  function dayLabel(key, i) {
    var wd = WEEK[new Date(key + 'T12:00:00+08:00').getUTCDay()];
    var md = Number(key.slice(5, 7)) + '/' + Number(key.slice(8, 10)) + '（' + wd + '）';
    return (i === 0 ? '今天 ' : i === 1 ? '明天 ' : i === 2 ? '後天 ' : '') + md;
  }
  function whenPicker(word) {
    if (!S.when) S.when = App.fmt.localInput(new Date(Date.now() + 15 * 60000));
    var cur = S.when, date = cur.slice(0, 10), hh = cur.slice(11, 13), mm = cur.slice(14, 16);
    var days = [];
    for (var i = 0; i < 14; i++) {
      var key = App.fmt.localInput(new Date(Date.now() + i * 86400000)).slice(0, 10);
      days.push({ v: key, t: dayLabel(key, i) });
    }
    if (!days.some(function (d) { return d.v === date; })) days.unshift({ v: date, t: dayLabel(date, -1) });
    var hours = [], mins = [];
    for (var h = 0; h < 24; h++) hours.push({ v: pad2(h), t: pad2(h) });
    for (var m = 0; m < 60; m += 5) mins.push({ v: pad2(m), t: pad2(m) });
    if (Number(mm) % 5) mins.push({ v: mm, t: mm });
    mins.sort(function (a, b) { return a.v - b.v; });

    function sel(cls, label, list, value) {
      return App.h('select', { class: cls, 'aria-label': word + label, required: true }, list.map(function (o) {
        return App.h('option', { value: o.v, selected: o.v === value ? 'selected' : null }, o.t);
      }));
    }
    var d = sel('when-date', '日期', days, date), hs = sel('when-h', '時（24 小時制）', hours, hh), ms = sel('when-m', '分', mins, mm);
    function sync() { S.when = d.value + 'T' + hs.value + ':' + ms.value; }
    [d, hs, ms].forEach(function (x) { x.addEventListener('change', sync); });
    return App.h('div', { class: 'when', role: 'group', 'aria-label': word + '時間' }, [
      d, App.h('div', { class: 'when-clock' }, [hs, App.h('span', { class: 'when-colon', 'aria-hidden': 'true' }, ':'), ms])
    ]);
  }

  function shortcuts() {
    var favs = App.h('div', { class: 'fav-row', 'aria-label': '常用地點' }, S.favorites.map(function (f) {
      var b = App.h('button', { type: 'button', class: 'fav-chip' + (f.place ? '' : ' is-empty'), title: f.place ? f.place.name : '設定' + f.label },
        [favIcon(f.key), App.h('span', null, f.label), f.place ? null : App.h('span', { class: 'fav-set' }, '設定')]);
      b.addEventListener('click', function () {
        if (!f.place) return App.emit('edit-favorites');
        if (!S.from) S.setFrom(f.place);
        else S.setTo(f.place);
      });
      return b;
    }));
    var box = App.h('div', { class: 'shortcuts' }, favs);
    if (S.recent.length) {
      box.appendChild(App.h('div', { class: 'recent' }, [
        App.h('div', { class: 'recent-head' }, [App.h('h3', null, '最近搜尋'),
          App.h('button', { type: 'button', class: 'link-btn recent-clear', title: '只清除最近搜尋；住家、學校、儲存的行程不受影響',
            'aria-label': '清除最近搜尋（住家、學校、儲存的行程不受影響）', onclick: function () {
            S.recent = [];
            App.store.save('recent', []);
            render();
            App.toast('已清除最近搜尋（住家、學校、行程都還在）');
          } }, '清除')]),
        App.h('ul', null, S.recent.slice(0, 5).map(function (r) {
          var b = App.h('button', { type: 'button' }, [App.h('span', null, r.from.name), arrow(), App.h('span', null, r.to.name)]);
          b.addEventListener('click', function () { S.setFrom(r.from); S.setTo(r.to); });
          return App.h('li', null, b);
        }))
      ]));
    }
    return box;
  }

  /**
   * 少點幾下（趕車時單手也好用）：選好出發地 → 游標自動跳到目的地；
   * 兩個都選好 → 收起鍵盤、直接規劃。之後要改時間或條件，按「修改」再查一次就好。
   */
  function afterPick(role, p) {
    if (!p) return;
    if (role === 'from' && !S.to && inputs.to) { setTimeout(function () { inputs.to.focus(); }, 60); return; }
    if (role === 'to' && !S.from && inputs.from) { setTimeout(function () { inputs.from.focus(); }, 60); return; }
    if (S.from && S.to) {
      if (inputs.from) inputs.from.blur();
      if (inputs.to) inputs.to.blur();
      setTimeout(submit, 60);
    }
  }

  // ---------- 出發地預設「我的位置」（r12.1） ----------
  // 一打開就填上「我的位置」；已經允許定位就馬上取得位置，還沒允許的等按「搜尋行程」時才問（不會一打開網頁就跳出詢問）
  var HERE_NAME = '我的位置';
  function herePending() { return { id: 'here', name: HERE_NAME, kind: 'here', pending: true }; }
  S.locateHere = function () {
    return new Promise(function (resolve, reject) {
      if (!('geolocation' in navigator)) return reject(new Error('這個瀏覽器不能定位，請輸入出發地'));
      navigator.geolocation.getCurrentPosition(function (pos) {
        resolve({ id: 'here', name: HERE_NAME, kind: 'here', lat: pos.coords.latitude, lon: pos.coords.longitude });
      }, function (err) {
        reject(new Error(err.code === 1 ? '沒有定位權限：請在瀏覽器允許定位，或輸入出發地' : '定位失敗：請輸入出發地（定位需要 https 網址）'));
      }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
    });
  };
  function defaultHere() {
    if (S.from) return;
    S.from = herePending();
    try {  // 已經允許過定位：馬上取得位置（地圖上出現起點）
      if (navigator.permissions && navigator.permissions.query) {
        navigator.permissions.query({ name: 'geolocation' }).then(function (st) {
          if (st.state !== 'granted') return;
          S.locateHere().then(function (p) { if (S.from && S.from.pending) { p.auto = true; S.setFrom(p); } }, function () {});
        }, function () {});
      }
    } catch (e) { /* 不支援就等按搜尋時再問 */ }
  }

  function submit() {
    if (!S.from || !S.to || S.busy) return;
    if (S.from.pending) {  // 出發地還是「我的位置」但還沒有座標：現在才定位（按鈕按下去才問權限）
      S.setBusy(true);
      $('#search-btn').text('正在取得你的位置…');
      S.locateHere().then(function (p) {
        S.setBusy(false);
        S.setFrom(p);
        submit();
      }, function (err) {
        S.setBusy(false);
        S.setFrom(null);
        if (S.summary) { S.summary = null; }
        render();
        $('#search-miss').text(err.message).prop('hidden', false);
        if (inputs.from) inputs.from.focus();
      });
      return;
    }
    if (S.from.lat === S.to.lat && S.from.lon === S.to.lon) {
      App.emit('search-error', '出發地和目的地是同一個地方。');
      return;
    }
    var q = { from: S.from, to: S.to, timeMode: S.timeMode, when: S.when || App.fmt.localInput(new Date()), options: S.options };
    S.recent = [{ from: q.from, to: q.to, at: new Date().toISOString() }].concat(S.recent.filter(function (r) {
      return !(r.from.id === q.from.id && r.to.id === q.to.id);
    })).slice(0, 8);
    App.store.save('recent', S.recent);
    App.setCity(App.nearestCity(q.from.lat, q.from.lon));
    App.emit('search', q);
  }
  S.submit = submit;
  /** 展開表單修改起訖、時間（結果先留著）；手機把上面的搜尋列捲回最上面 */
  S.edit = function () {
    S.summary = null;
    render();
    var top = document.getElementById('mobile-top');
    if (top) top.scrollTop = 0;
  };

  S.setBusy = function (busy) {
    S.busy = busy;
    updateButton();
  };

  App.on('ready', function () {
    defaultHere();
    render();
    // 轉手機、轉電腦：精簡搜尋列跟著換
    var onMq = function () { render(); };
    if (wideMq.addEventListener) wideMq.addEventListener('change', onMq); else if (wideMq.addListener) wideMq.addListener(onMq);
    App.on('lookup-mode', compactClass);
    App.on('search', function () { S.expanded = true; S.folded = false; });
    // 拖曳地圖上的起點、終點圖釘：放開後換地點；已經查過路線就用新的地點重新查（另一端不動）
    App.on('pin-moved', function (role, place) {
      var had = !!S.summary;
      if (role === 'from') S.setFrom(place);
      else S.setTo(place);
      if (had && S.from && S.to) { S.summary = null; render(); submit(); }
      else render();
    });
    App.on('pin-named', function (role, place) {  // 查到附近的站名：只換顯示的名字
      var cur = role === 'from' ? S.from : S.to;
      if (cur && cur.id === place.id) { cur.name = place.name; if (inputs[role]) inputs[role].set(cur); if (S.summary) render(); }
    });
    // 地圖上長按、看板上按「出發」「抵達」
    App.on('pick', function (role, place) {
      if (role === 'from') S.setFrom(place);
      else S.setTo(place);
      S.summary = null;
      App.emit('close-overlays');
      App.setTab('search');
      render();
    });
  });
})(window.App);
