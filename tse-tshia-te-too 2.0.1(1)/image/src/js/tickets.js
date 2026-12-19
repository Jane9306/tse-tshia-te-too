// 訂票連結：臺鐵（台鐵e訂通）、高鐵（T Express）、國道客運、航空公司、渡輪
// 手機打開時，App 按鈕直接到 App Store 或 Google Play；電腦上兩個都列出來
(function (App) {
  'use strict';
  var h = App.h;
  var ua = navigator.userAgent || '';
  var IOS = /iPhone|iPad|iPod/.test(ua), ANDROID = /Android/.test(ua);
  function play(q) { return 'https://play.google.com/store/search?q=' + encodeURIComponent(q) + '&c=apps'; }

  var RAIL = {
    tra: { name: '臺鐵', web: 'https://tip.railway.gov.tw/tra-tip-web/tip/tip001/tip121/query', app: '台鐵e訂通',
      ios: 'https://apps.apple.com/tw/app/id1441617748', android: play('台鐵e訂通') },
    thsr: { name: '高鐵', web: 'https://irs.thsrc.com.tw/IMINT/', app: 'T Express',
      ios: 'https://apps.apple.com/tw/app/id468963664', android: play('台灣高鐵 T Express') }
  };
  var AIRLINES = {
    CAL: ['中華航空', 'https://www.china-airlines.com/'], EVA: ['長榮航空', 'https://www.evaair.com/'], SJX: ['星宇航空', 'https://www.starlux-airlines.com/'],
    TTW: ['台灣虎航', 'https://www.tigerairtw.com/'], UIA: ['立榮航空', 'https://www.uniair.com.tw/'], MDA: ['華信航空', 'https://www.mandarin-airlines.com/'],
    DAC: ['德安航空', 'https://www.dailyair.com.tw/']
  };
  var COACH = [['國光', 'https://www.kingbus.com.tw/'], ['統聯', 'https://www.ubus.com.tw/'], ['和欣', 'https://www.ebus.com.tw/'],
    ['葛瑪蘭', 'https://www.kamalan.com.tw/'], ['阿羅哈', 'https://www.aloha168.com.tw/'], ['豪泰', 'https://www.howtai.com.tw/']];

  function link(text, url, cls) {
    return h('a', { class: 'ticket-btn' + (cls ? ' ' + cls : ''), href: url, target: '_blank', rel: 'noopener noreferrer' }, text);
  }

  /** 一排訂票按鈕；沒有可以訂的回傳 null */
  function row(items) {
    items = items.filter(Boolean);
    return items.length ? h('div', { class: 'ticket-row' }, items) : null;
  }

  function rail(system) {
    var r = RAIL[system];
    if (!r) return null;
    var apps = IOS ? [link(r.app + ' App', r.ios)] : ANDROID ? [link(r.app + ' App', r.android)]
      : [link('App Store', r.ios, 'is-sub'), link('Google Play', r.android, 'is-sub')];
    return row([link(r.name + '網路訂票', r.web, 'is-primary')].concat(apps));
  }

  function airline(code, name) {
    var a = AIRLINES[code];
    if (a) return row([link(a[0] + '訂票', a[1], 'is-primary')]);
    return name && !/^其他|私人/.test(name) ? row([link(name + '訂票', 'https://www.google.com/search?q=' + encodeURIComponent(name + ' 訂票'), 'is-primary')]) : null;
  }

  /** 機場看板：今天有飛的航空公司（認得的才放） */
  function airlines(names) {
    var seen = {};
    var items = [];
    Object.keys(AIRLINES).forEach(function (k) {
      var a = AIRLINES[k];
      if (!seen[a[0]] && names.some(function (n) { return n && n.indexOf(a[0].slice(0, 2)) >= 0; })) {
        seen[a[0]] = true;
        items.push(link(a[0], a[1], items.length ? '' : ''));
      }
    });
    return items.length ? h('div', { class: 'ticket-row' }, [h('span', { class: 'ticket-label' }, '訂機票')].concat(items.slice(0, 5))) : null;
  }

  function coach(operator) {
    var m = COACH.filter(function (c) { return operator && operator.indexOf(c[0]) >= 0; })[0];
    return m ? row([link(m[0] + '客運訂票', m[1], 'is-primary')]) : null;
  }

  function ferry(route) {
    return row([link('查船票', 'https://www.google.com/search?q=' + encodeURIComponent((route || '') + ' 船票 訂票'), 'is-primary')]);
  }
  ferry.link = function (route) { return link('查船票', 'https://www.google.com/search?q=' + encodeURIComponent((route || '') + ' 船票 訂票'), 'is-primary'); };

  /** 行程裡的一段：臺鐵、高鐵、國道客運、渡輪 */
  function forLeg(leg) {
    if (leg.mode === 'tra' || leg.mode === 'thsr') return rail(leg.mode);
    if (leg.mode === 'bus') return /^\d{4}/.test(leg.line || '') ? coach(leg.operator) : null;  // 國道客運是四位數
    if (leg.mode === 'ferry') return ferry(leg.line || leg.name);
    return null;
  }

  App.tickets = { rail: rail, airline: airline, airlines: airlines, coach: coach, ferry: ferry, forLeg: forLeg };
})(window.App);
