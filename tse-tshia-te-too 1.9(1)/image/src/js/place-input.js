// 地點輸入框：邊打字邊找車站；按 Enter 或選「查地址或地標」才去查地址、地標。
// 用法：var input = App.placeInput({ label: '出發地', marker: 'origin', onChange: fn }); $(容器).append(input.el);
(function (App) {
  'use strict';
  var seq = 0;

  App.placeInput = function (opts) {
    var id = 'pi' + (++seq);
    var value = opts.value || null;
    var items = [];
    var active = -1;
    var open = false;
    var timer = null;
    var pending = null;

    var input = App.h('input', {
      id: id + '-input', type: 'text', role: 'combobox', 'aria-expanded': 'false', 'aria-controls': id + '-list',
      'aria-autocomplete': 'list', autocomplete: 'off', enterkeyhint: 'search', placeholder: opts.placeholder || opts.label
    });
    var clearBtn = App.h('button', {
      type: 'button', class: 'place-clear', 'aria-label': '清除' + opts.label, hidden: true,
      html: '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>'
    });
    var msg = App.h('p', { class: 'suggest-msg', role: 'status' });
    var list = App.h('ul', { id: id + '-list', role: 'listbox', 'aria-label': opts.label + '建議' });
    var box = App.h('div', { class: 'suggest', hidden: true }, [msg, list]);
    var el = App.h('div', { class: 'place-input is-' + opts.marker }, [
      App.h('label', { for: id + '-input', class: 'visually-hidden' }, opts.label),
      App.h('span', { class: 'place-dot', 'aria-hidden': 'true' }),
      input, clearBtn, box
    ]);

    function setMessage(text) {
      msg.textContent = text || '';
      msg.hidden = !text;
      render();
    }

    function render() {
      $(list).empty();
      items.forEach(function (item, i) {
        var li;
        if (item.type === 'here') {
          li = App.h('li', null, [
            App.h('span', { class: 'kind-chip', style: { background: '#1C2A32', color: '#fff' }, 'aria-hidden': 'true' }, '我'),
            App.h('span', { class: 'suggest-text' }, App.h('span', { class: 'suggest-name' }, '目前位置'))
          ]);
        } else if (item.type === 'geocode') {
          li = App.h('li', null, [
            App.h('span', { class: 'kind-chip is-search', 'aria-hidden': 'true',
              html: '<svg viewBox="0 0 16 16"><circle cx="7" cy="7" r="4.5"/><path d="M10.5 10.5 14 14"/></svg>' }),
            App.h('span', { class: 'suggest-text' }, App.h('span', { class: 'suggest-name' }, '查地址或地標「' + item.text + '」'))
          ]);
        } else {
          li = App.h('li', null, [
            App.chip(item.place.kind),
            App.h('span', { class: 'suggest-text' }, [
              App.h('span', { class: 'suggest-name' }, item.note ? item.note + '：' + item.place.name : item.place.name),
              App.h('span', { class: 'suggest-sub' }, App.modes.placeDetail(item.place))
            ])
          ]);
        }
        li.id = id + '-opt-' + i;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', i === active ? 'true' : 'false');
        li.className = 'suggest-item' + (i === active ? ' is-active' : '');
        li.addEventListener('mouseenter', function () { active = i; highlight(); });
        li.addEventListener('pointerdown', function (e) { e.preventDefault(); });
        li.addEventListener('click', function () { pick(item); });
        list.appendChild(li);
      });
      var show = open && (items.length > 0 || !!msg.textContent);
      box.hidden = !show;
      input.setAttribute('aria-expanded', show ? 'true' : 'false');
    }

    function highlight() {
      $(list).children().each(function (i, li) {
        li.className = 'suggest-item' + (i === active ? ' is-active' : '');
        li.setAttribute('aria-selected', i === active ? 'true' : 'false');
      });
      if (active >= 0) input.setAttribute('aria-activedescendant', id + '-opt-' + active);
      else input.removeAttribute('aria-activedescendant');
    }

    function favoriteItems(t) {
      return (opts.favorites ? opts.favorites() : []).filter(function (f) {
        return f.place && (!t || f.label.indexOf(t) >= 0 || f.place.name.indexOf(t) >= 0);
      }).map(function (f) { return { type: 'place', place: f.place, note: f.label }; });
    }

    // 邊打字邊找車站（停下來 0.25 秒才查）
    function lookup() {
      var t = input.value.trim();
      clearTimeout(timer);
      if (pending) pending.abort();
      if (!t) {
        items = [{ type: 'here' }].concat(favoriteItems(''));
        active = -1;
        setMessage('');
        return;
      }
      timer = setTimeout(function () {
        pending = { onabort: null, abort: function () { if (this.onabort) this.onabort(); } };
        var mine = pending;
        App.api('search.php', { q: t }, { signal: mine }).then(function (res) {
          if (mine !== pending) return;
          var found = res.places.map(function (p) { return { type: 'place', place: p }; });
          items = favoriteItems(t).concat(found, t.length >= 2 ? [{ type: 'geocode', text: t }] : []);
          active = -1;
          setMessage(found.length ? '' : (res.source ? '車站裡找不到，可以按 Enter 查地址或地標' : '車站資料庫還在建立，可以先查地址或地標'));
        }).catch(function (err) {
          if (err.aborted || mine !== pending) return;
          items = t.length >= 2 ? [{ type: 'geocode', text: t }] : [];
          setMessage(err.message);
        });
      }, 250);
    }

    function geocode(t) {
      if (pending) pending.abort();
      items = [];
      setMessage('正在查「' + t + '」…');
      App.api('search.php', { q: t, geocode: 1 }).then(function (res) {
        items = res.places.map(function (p) { return { type: 'place', place: p }; });
        active = -1;
        setMessage(items.length ? '' : '找不到「' + t + '」。換個說法，或在地圖上長按選點');
      }).catch(function (err) { setMessage(err.message); });
    }

    function locate() {
      if (!('geolocation' in navigator)) return setMessage('這個瀏覽器不能定位');
      setMessage('正在取得目前位置…');
      navigator.geolocation.getCurrentPosition(function (pos) {
        choose({ id: 'here', name: '目前位置', kind: 'here', lat: pos.coords.latitude, lon: pos.coords.longitude });
      }, function (err) {
        setMessage(err.code === err.PERMISSION_DENIED
          ? '沒有定位權限。請在瀏覽器設定允許定位，或直接輸入地點'
          : '定位失敗，請直接輸入地點（定位需要 https 或 localhost 網址）');
      }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
    }

    function choose(place) {
      value = place;
      input.value = place.name;
      clearBtn.hidden = false;
      open = false;
      setMessage('');
      opts.onChange(place);
    }

    function pick(item) {
      if (item.type === 'here') locate();
      else if (item.type === 'geocode') geocode(item.text);
      else choose(item.place);
    }

    input.addEventListener('input', function () {
      open = true;
      clearBtn.hidden = !input.value;
      if (value) {
        value = null;
        opts.onChange(null);
      }
      lookup();
    });
    input.addEventListener('focus', function () {
      open = true;
      input.select();
      if (!value) lookup();
      else render();
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        open = true;
        active = Math.min(items.length - 1, active + 1);
        render();
        highlight();
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        active = Math.max(-1, active - 1);
        highlight();
      } else if (e.key === 'Enter') {
        e.preventDefault();
        if (active >= 0 && items[active]) pick(items[active]);
        else if (input.value.trim().length >= 2) geocode(input.value.trim());
      } else if (e.key === 'Escape') {
        open = false;
        render();
      }
    });
    clearBtn.addEventListener('click', function () {
      input.value = '';
      clearBtn.hidden = true;
      value = null;
      opts.onChange(null);
      open = true;
      input.focus();
      lookup();
    });
    document.addEventListener('pointerdown', function (e) {
      if (!el.contains(e.target) && open) {
        open = false;
        render();
      }
    });
    msg.hidden = true;

    return {
      el: el,
      /** 外面換了地點（例如交換起訖點、從地圖選點），輸入框跟著改 */
      set: function (place) {
        value = place;
        input.value = place ? place.name : '';
        clearBtn.hidden = !place;
      },
      get: function () { return value; }
    };
  };
})(window.App);
