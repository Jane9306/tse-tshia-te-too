// 後台：登入後每 15 秒更新一次資料庫、資料下載、TDX 用量、背景記錄的狀態
(function (App) {
  'use strict';
  var h = App.h;
  var TABLE_NAMES = {
    custom_route: '使用者自訂路線', custom_route_leg: '自訂路線的每一段',
    place: '搜尋表', tra_station: '臺鐵車站', thsr_station: '高鐵車站', metro_station: '捷運車站', metro_line: '捷運路線', metro_exit: '捷運出口',
    bus_route: '公車路線', bus_stop: '公車站牌', bus_route_stop: '路線站序', bus_service_hours: '公車首末班', bike_station: '公共自行車站',
    transfer_hub: '轉乘站區', transfer_path: '轉乘步行', terminal: '機場港口', bus_trail: '公車軌跡', trip_pattern: '大家常這樣走',
    bike_history: '自行車紀錄', bike_stats: '自行車統計', crowd_history: '擁擠度紀錄', crowd_stats: '擁擠度統計', seed_log: '下載紀錄'
  };
  var timer = null;

  function bytes(n) {
    if (n == null) return '—';
    if (n < 1024 * 1024) return (n / 1024).toFixed(0) + ' KB';
    if (n < 1024 * 1024 * 1024) return (n / 1024 / 1024).toFixed(1) + ' MB';
    return (n / 1024 / 1024 / 1024).toFixed(2) + ' GB';
  }
  function num(n) { return n == null ? '—' : Number(n).toLocaleString('zh-TW'); }
  function when(iso) { return iso ? String(iso).replace('T', ' ').slice(5, 16) : '—'; }
  function card(title, kids, wide) { return h('section', { class: 'card admin-card' + (wide ? ' is-wide' : '') }, [h('h2', null, title)].concat(kids)); }
  function kv(rows) {
    return h('dl', { class: 'admin-kv' }, rows.reduce(function (a, r) { a.push(h('dt', null, r[0]), h('dd', { class: r[2] || '' }, r[1])); return a; }, []));
  }

  function render(d) {
    var $r = $('#report').empty().prop('hidden', false);
    $('#login').prop('hidden', true);
    $('#logout').prop('hidden', false);
    $('#updated').text(when(d.generated) + ' 更新');

    var db = d.database;
    var big = h('div', { class: 'admin-stats' }, [
      stat(num(rows(db, 'place')), '可搜尋的站點'), stat(num(rows(db, 'bus_stop')), '公車站牌'),
      stat(num(rows(db, 'bike_history')), '自行車紀錄'), stat(num(rows(db, 'trip_pattern')), '大家常這樣走')
    ]);
    $r.append(card('總覽', [big, kv([['資料庫', db.connected ? db.driver + (db.bytes ? '・' + bytes(db.bytes) : '') : '連不上', db.connected ? '' : 'is-bad'],
      ['快取檔案', num(d.cache.files) + ' 個・' + bytes(d.cache.bytes)],
      ['範圍', d.config.cities + ' 個縣市' + (d.config.intercity ? '＋公路客運' : '') + '・捷運 ' + d.config.metro.length + ' 個系統']])], true));

    var seed = d.seed.state || {};
    $r.append(card('資料下載', [
      kv([['狀態', seed.state === '建置中' ? '下載中：' + (seed.step || '') : seed.finished ? seed.state + '（' + when(seed.finished) + '）' : (seed.state || '—'),
          seed.state === '建置中' ? 'is-busy' : (seed.warnings && seed.warnings.length ? 'is-bad' : '')],
        ['進度', seed.total ? (seed.done || 0) + ' / ' + seed.total + ' 步' : '—']]),
      // 沒抓到的步驟放最上面，紅字
      seed.warnings && seed.warnings.length ? h('div', { class: 'admin-warn' }, [h('b', null, '沒抓到的資料（' + seed.warnings.length + '）'),
        h('ul', null, seed.warnings.map(function (w) { return h('li', null, w); }))]) : null,
      h('ul', { class: 'admin-steps' }, d.seed.steps.slice(0, 8).map(stepRow)),
      d.seed.steps.length > 8 ? h('details', { class: 'admin-more' }, [h('summary', null, '其他 ' + (d.seed.steps.length - 8) + ' 步'),
        h('ul', { class: 'admin-steps' }, d.seed.steps.slice(8).map(stepRow))]) : null,
      h('div', { class: 'admin-actions' }, [action('重新下載全部資料', 'reseed'), action('重建捷運路線', 'rebuild_metro'), action('清除快取', 'clear_cache')])
    ]));

    var u = d.tdx.usage || {};
    // 每個 TDX 帳號這個月估計用了幾點（同帳號的金鑰共用點數；以 TDX 會員中心「訂閱計點總覽」為準）
    var accRows = (d.tdx.accounts || []).map(function (a) {
      return ['帳號「' + a.account + '」', a.points + '／' + a.limit + ' 點（' + a.percent + '%）・' + num(a.calls) + ' 次・' + a.mb + ' MB・金鑰 ' + a.keys.join('、') +
        (a.guarded ? '・已暫停使用' : ''), a.guarded || a.percent >= 80 ? 'is-bad' : 'is-ok'];
    });
    $r.append(card('TDX', [kv([['金鑰', d.tdx.configured ? '已設定' : '沒有設定', d.tdx.configured ? 'is-ok' : 'is-bad'],
      ['今天', num(u.today) + ' 次'], ['本月', num(u.this_month) + ' 次'], ['每分鐘上限', num(d.tdx.per_minute) + ' 次'],
      ['讀到幾組金鑰', (d.tdx.keys || []).length + '／' + (d.tdx.max_keys || 12) + ' 組', (d.tdx.keys || []).length > 1 ? 'is-ok' : '']]
      .concat(accRows)
      .concat((d.tdx.keys || []).map(function (k) {
        return ['金鑰 ' + k.key, k.name + '・' + k.account + '・' + (k.rejected ? '被 TDX 拒絕，30 分鐘後再試・' : k.resting ? '休息中・' : '') +
          '最近一分鐘 ' + k.last_minute + ' 次・本月 ' + num(k.month_calls) + ' 次', k.rejected ? 'is-bad' : ''];
      }))),
      h('p', { class: 'fineprint' }, '點數是本機估計（1,500 次或 150MB = 1 點），從開始記錄的那天算起' + (d.tdx.guard ? '；帳號用到 ' + Math.round(d.tdx.guard * 100) + '% 會先暫停使用' : '') + '。實際用量以 TDX 會員中心為準。')]));

    var rec = d.recorder || {};
    var bikeRows = Object.keys(rec.bike || {}).map(function (c) {
      var b = rec.bike[c];
      return [((rec.names || {})[c] || c) + '自行車', b.error ? '失敗：' + b.error : num(b.stations) + ' 站・' + when(b.at) +
        (b.source === 'open' ? '・市政府開放資料（不扣 TDX 點數）' : b.source === 'tdx' ? '・TDX' : ''), b.error ? 'is-bad' : ''];
    });
    var alive = rec.heartbeat && (Date.now() - new Date(rec.heartbeat).getTime() < 120000);
    $r.append(card('背景記錄', [kv([['服務', alive ? '執行中' : rec.heartbeat ? '停了（最後 ' + when(rec.heartbeat) + '）' : '還沒啟動', alive ? 'is-ok' : 'is-bad']]
      .concat(bikeRows).concat([['擁擠度', rec.crowd ? (rec.crowd.error ? '失敗：' + rec.crowd.error : num(rec.crowd.trains) + ' 班車・' + when(rec.crowd.at)) : d.trtc.configured ? '—' : '沒有設定北捷帳號'],
        ['自行車', num(rec.bike_rows) + ' 筆紀錄・' + num(rec.bike_stats) + ' 格統計'], ['擁擠度統計', num(rec.crowd_rows) + ' 筆・' + num(rec.crowd_stats) + ' 格']]))]));

    // 北捷：已設定、最近成功、本次錯誤分開寫（成功之後又失敗才算「本次錯誤」）
    var t = d.trtc || {};
    var trtcRows = [['北捷 API', t.configured ? '已設定' : '沒有設定', t.configured ? 'is-ok' : '']];
    if (t.configured) {
      trtcRows.push(['北捷最近成功', t.updated ? when(t.updated) + (t.rows != null ? '・' + num(t.rows) + ' 筆、對到 ' + num(t.mapped) + ' 筆' : '') : '還沒有成功過', t.updated ? '' : 'is-bad']);
      var errNow = !!t.error && (!t.updated || (t.error_at && t.error_at > t.updated));
      trtcRows.push(['北捷本次錯誤', errNow ? t.error + (t.error_at ? '（' + when(t.error_at) + '）' : '') : '沒有', errNow ? 'is-bad' : '']);
    }
    $r.append(card('外部資料', [kv(trtcRows.concat([
      ['雙北公車開放資料', openBusText(d.open_bus)], ['公車軌跡', d.bus_trail_last ? '最後 ' + when(d.bus_trail_last) : '—'],
      ['OpenStreetMap 路線', d.config.osm_shapes ? '開啟' : '關閉'], ['Google', d.config.google ? '已設定' : '沒有設定'], ['CARTO 底圖', d.config.carto ? '已設定' : '沒有設定（淺色、彩色高解析度底圖不會出現）']]
      .concat((d.ship || []).map(function (x) {
        return [x.label, x.error ? '錯誤（' + when(x.error_at) + '）：' + x.error : x.path ? '正常（' + x.path + '）' : '還沒用過', x.error ? 'is-bad' : x.path ? 'is-ok' : ''];
      }))))]));

    $r.append(card('大家常這樣走', d.trips.length ? [h('ol', { class: 'admin-trips' }, d.trips.map(function (t) {
      return h('li', null, [h('span', null, t.signature.replace(/\|/g, ' → ').replace(/(bus|metro|tra|thsr|lightrail|bike|ferry):/g, '')), h('b', null, t.times + ' 次')]);
    }))] : [h('p', { class: 'muted' }, '還沒有人在路線規劃按「我選這條・匿名回饋」')]));

    var customs = d.custom_routes || [];
    $r.append(card('使用者自訂路線', customs.length ? [h('p', { class: 'muted' }, '存好就公開給起訖點附近的人參考；有問題的路線可以先隱藏（大家看不到、資料還在），或直接刪除。'),
      h('ol', { class: 'admin-trips admin-custom' }, customs.map(function (c) {
        var path = c.rides.map(function (r) { return (r.mode === 'bike' ? 'YouBike' : r.line) + '（' + r.from + '→' + r.to + '）'; }).join(' → ');
        var hide = h('button', { type: 'button', class: 'pop-btn', onclick: function () {
          App.api('admin.php', { action: 'custom_hide', id: c.id, hidden: !c.hidden }, { method: 'POST' }).then(load, function (err) { hide.textContent = err.message; });
        } }, c.hidden ? '恢復顯示' : '隱藏');
        var del = h('button', { type: 'button', class: 'pop-btn', onclick: function () {
          if (!del.dataset.armed) { del.dataset.armed = '1'; del.textContent = '再按一次刪除'; setTimeout(function () { delete del.dataset.armed; del.textContent = '刪除'; }, 4000); return; }
          App.api('admin.php', { action: 'custom_delete', id: c.id }, { method: 'POST' }).then(load, function (err) { del.textContent = err.message; });
        } }, '刪除');
        return h('li', { class: c.hidden ? 'is-hidden' : '' }, [
          h('span', null, [h('b', null, c.from + ' → ' + c.to), h('br'), h('span', { class: 'muted' }, path),
            h('br'), h('span', { class: 'muted' }, '約 ' + c.minutes + ' 分・存 ' + c.saved + ' 次・用 ' + c.used + ' 次・' + when(c.created) + (c.hidden ? '・已隱藏' : ''))]),
          h('span', { class: 'admin-custom-actions' }, [hide, del])]);
      }))] : [h('p', { class: 'muted' }, '還沒有人存自訂路線')], true));

    $r.append(card('資料表', [h('table', { class: 'admin-table' }, [h('tbody', null, db.tables.map(function (t) {
      return h('tr', null, [h('td', null, TABLE_NAMES[t.table] || t.table), h('td', { class: 'muted' }, t.table), h('td', { class: 'num' }, num(t.rows))]);
    }))])], true));
  }

  function rows(db, name) { var t = db.tables.filter(function (x) { return x.table === name; })[0]; return t ? t.rows : null; }
  function stat(value, label) { return h('div', { class: 'admin-stat' }, [h('b', null, value), h('span', null, label)]); }
  function openBusText(o) {
    if (!o) return '—';
    var parts = Object.keys(o).filter(function (k) { return o[k] && typeof o[k] === 'object'; }).map(function (k) { return k + (o[k].error ? ' 錯誤' : ' 正常'); });
    return parts.join('、') || '—';
  }
  function stepRow(s) {
    return h('li', null, [h('b', null, s.step), h('span', { class: /失敗|錯誤/.test(s.result || '') ? 'is-bad' : 'muted' }, s.result || ''), h('time', null, when(s.finished))]);
  }
  function action(label, name) {
    return h('button', { type: 'button', class: 'pop-btn', onclick: function (e) {
      var btn = e.currentTarget;
      if (name === 'reseed' && !confirmLike(btn)) return;
      btn.disabled = true;
      App.api('admin.php', { action: name }, { method: 'POST' }).then(function (r) { btn.textContent = r.message || '完成'; load(); }, function (err) { btn.textContent = err.message; });
    } }, label);
  }
  /** 重新下載要按兩次（避免誤按；不用瀏覽器的確認視窗） */
  function confirmLike(btn) {
    if (btn.dataset.armed) return true;
    btn.dataset.armed = '1';
    btn.textContent = '再按一次確定重新下載';
    setTimeout(function () { delete btn.dataset.armed; btn.textContent = '重新下載全部資料'; }, 4000);
    return false;
  }

  function showLogin(msg) {
    clearTimeout(timer);
    $('#report').prop('hidden', true);
    $('#logout').prop('hidden', true);
    $('#login').prop('hidden', false);
    $('#login-error').text(msg || '').prop('hidden', !msg);
  }

  function load() {
    clearTimeout(timer);
    App.api('admin.php', { action: 'status' }).then(function (d) {
      render(d);
      timer = setTimeout(load, 15000);
    }, function (err) {
      if (/登入/.test(err.message)) showLogin();
      else if (/還沒啟用/.test(err.message)) { showLogin(err.message); $('#login button, #password').prop('disabled', true); }
      else { $('#updated').text('更新失敗：' + err.message); timer = setTimeout(load, 15000); }
    });
  }

  $('#login').on('submit', function (e) {
    e.preventDefault();
    App.api('admin.php', { action: 'login', password: $('#password').val() }, { method: 'POST' }).then(function () {
      $('#password').val('');
      load();
    }, function (err) { showLogin(err.message); });
  });
  $('#logout').on('click', function () { App.api('admin.php', { action: 'logout' }, { method: 'POST' }).then(function () { showLogin(); }); });
  load();
})(window.App);
