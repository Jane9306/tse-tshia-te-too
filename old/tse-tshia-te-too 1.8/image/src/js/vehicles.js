// 車輛的側面剪影：高鐵是長長的尖鼻子、臺鐵是電聯車、捷運是方頭列車、輕軌有集電弓、公車有車窗和輪子。
// 同一組路徑同時用在地圖圖示（canvas 畫好交給 OpenLayers）和行程標籤（SVG）。
// 座標：高 12、車頭朝右；寬度看車種。solid 是車身，holes 是車窗（填回底色），lines 是集電弓。
(function (App) {
  'use strict';

  function circle(cx, cy, r) {
    return 'M' + (cx + r) + ',' + cy + 'A' + r + ',' + r + ' 0 1 0 ' + (cx - r) + ',' + cy + 'A' + r + ',' + r + ' 0 1 0 ' + (cx + r) + ',' + cy + 'Z';
  }
  function rect(x, y, w, h) { return 'M' + x + ',' + y + 'h' + w + 'v' + h + 'h' + (-w) + 'Z'; }
  function windows(xs, y, w, h) { return xs.map(function (x) { return rect(x, y, w, h); }).join(''); }
  function bogie(x, y) { y = y == null ? 9.4 : y; return rect(x, y, 5.4, 1.2) + circle(x + 1.3, y + 1.4, 0.95) + circle(x + 4.1, y + 1.4, 0.95); }

  var SHAPES = {
    bus: {
      w: 22,
      solid: 'M2.2,1.2H19Q21.4,1.2 21.4,3.6V8.6Q21.4,9.6 20.4,9.6H1.6Q0.6,9.6 0.6,8.6V2.8Q0.6,1.2 2.2,1.2Z' + circle(5.2, 10.1, 1.75) + circle(16.6, 10.1, 1.75),
      holes: windows([2, 6.2, 10.4, 14.6], 2.6, 3.4, 3.1) + 'M18.4,2.6H20Q20.5,2.6 20.5,3.2V7H18.4Z' + circle(5.2, 10.1, 0.7) + circle(16.6, 10.1, 0.7)
    },
    tra: {
      w: 30,
      solid: 'M0.6,3.4Q0.6,2.6 1.4,2.6H26L29.4,6.4V9Q29.4,9.6 28.8,9.6H1.2Q0.6,9.6 0.6,9Z' + bogie(3) + bogie(21),
      holes: windows([2.2, 6.2, 10.2, 14.2, 18.2], 4, 3, 2.4) + rect(22.2, 4, 2.6, 2.4) + 'M26.1,4H27.8L28.9,5.3V6.4H26.1Z' + rect(1.2, 7.5, 27.6, 0.7),
      lines: 'M10,2.6L12,0.9L14,2.6M10.9,0.9H13.1'
    },
    thsr: {
      w: 38,
      solid: 'M0.6,3.8Q0.6,2.8 1.6,2.8H20C27,2.8 33,5 37.4,9Q37.7,9.6 36.8,9.6H1.2Q0.6,9.6 0.6,9Z' + bogie(3) + bogie(24),
      holes: windows([2, 4.4, 6.8, 9.2, 11.6, 14, 16.4], 4.3, 1.6, 1.6) + 'M22.6,3.6C25.8,3.7 28.3,4.3 30.6,5.5L29.6,6.1H22.6Z' + 'M1.2,7.3H34.3L35,7.9H1.2Z'
    },
    metro: {
      w: 28,
      solid: 'M0.6,3.2Q0.6,2 1.8,2H25.6Q27.4,2 27.4,3.8V9Q27.4,9.6 26.8,9.6H1.2Q0.6,9.6 0.6,9Z' + bogie(2.4) + bogie(20.2),
      holes: rect(4.4, 3.4, 1.7, 5.4) + rect(11.6, 3.4, 1.7, 5.4) + rect(18.8, 3.4, 1.7, 5.4) + windows([1.8], 3.4, 2, 2.6)
        + windows([6.9, 14.1], 3.4, 4.1, 2.6) + rect(21.3, 3.4, 2.2, 2.6) + 'M24.4,3.3H25.9Q26.4,3.3 26.4,3.9V6.6H24.4Z'
    },
    lightrail: {
      w: 26,
      solid: 'M2.4,3H23Q25.4,3 25.4,5.8V9Q25.4,9.6 24.8,9.6H1.2Q0.6,9.6 0.6,9V5Q0.6,3 2.4,3Z' + circle(5, 10.1, 1.25) + circle(21, 10.1, 1.25),
      holes: windows([2.2, 7.4, 12.6], 4.2, 4.2, 2.8) + rect(17.8, 4.2, 4, 2.8) + 'M22.8,4.2H23.8Q24.6,4.4 24.6,5.6V7H22.8Z' + rect(1.2, 8, 23.6, 0.6),
      lines: 'M11,3L13,1.2L15,3M11.9,1.2H14.1'
    }
  };

  var LIGHT_RAIL_OPS = { NTDLRT: 1, NTALRT: 1, KLRT: 1, TLRT: 1 };
  var RATIO = 2;  // 畫兩倍大，高解析度螢幕才清楚
  var H = 22, GLYPH_H = 12.5, PAD = 6, BORDER = 2;
  var FONT = '700 12px "Noto Sans TC","PingFang TC","Microsoft JhengHei",system-ui,sans-serif';
  var measurer = null;

  function textWidth(text, font) {
    measurer = measurer || document.createElement('canvas').getContext('2d');
    measurer.font = font || FONT;
    return measurer.measureText(text).width;
  }

  /** canvas 沒有 roundRect 的舊瀏覽器也能畫圓角 */
  function roundRect(path, x, y, w, h, r) {
    if (path.roundRect) return path.roundRect(x, y, w, h, r);
    path.moveTo(x + r, y);
    path.arcTo(x + w, y, x + w, y + h, r);
    path.arcTo(x + w, y + h, x, y + h, r);
    path.arcTo(x, y + h, x, y, r);
    path.arcTo(x, y, x + w, y, r);
    path.closePath();
  }

  function drawGlyph(ctx, kind, dir, height, ink, bg) {
    var shape = SHAPES[kind];
    var k = height / 12;
    ctx.save();
    if (dir === 'l') {
      ctx.translate(shape.w * k, 0);
      ctx.scale(-1, 1);
    }
    ctx.scale(k, k);
    ctx.fillStyle = ink;
    ctx.fill(new Path2D(shape.solid));
    ctx.fillStyle = bg;
    ctx.fill(new Path2D(shape.holes));
    if (shape.lines) {
      ctx.strokeStyle = ink;
      ctx.lineWidth = 0.8;
      ctx.lineCap = 'round';
      ctx.lineJoin = 'round';
      ctx.stroke(new Path2D(shape.lines));
    }
    ctx.restore();
  }

  /** 圓角膠囊（運具或路線顏色、白邊）裡放剪影，右邊寫路線或車次；oct 是外面的小三角形指的方向 */
  function drawVehicleIcon(spec) {
    var shape = SHAPES[spec.kind];
    var glyphW = shape.w / 12 * GLYPH_H;
    var label = (spec.label || '').trim();
    var labelW = label ? Math.ceil(textWidth(label)) + 5 : 0;
    var w = Math.ceil(PAD + glyphW + labelW + PAD + BORDER * 2);
    var h = H;
    var oct = spec.oct == null ? -1 : spec.oct;
    var margin = oct >= 0 ? 8 : 2;
    var canvas = document.createElement('canvas');
    canvas.width = (w + margin * 2) * RATIO;
    canvas.height = (h + margin * 2) * RATIO;
    var ctx = canvas.getContext('2d');
    ctx.scale(RATIO, RATIO);
    ctx.translate(margin, margin);
    var ink = App.modes.textOn(spec.color);

    if (oct >= 0) {  // 方向三角形：從膠囊邊緣往外指
      var ang = oct * Math.PI / 4, dx = Math.sin(ang), dy = -Math.cos(ang), cx = w / 2, cy = h / 2;
      var inside = function (x, y) {
        var ex = Math.max(Math.abs(x - cx) - (w / 2 - h / 2), 0);
        return ex * ex + (y - cy) * (y - cy) <= (h / 2) * (h / 2);
      };
      var t = 0;
      while (t < w && inside(cx + dx * t, cy + dy * t)) t += 0.5;
      var bx = cx + dx * (t - 2), by = cy + dy * (t - 2);
      var tri = new Path2D();
      tri.moveTo(bx + dx * 8, by + dy * 8);
      tri.lineTo(bx - dy * 5.5, by + dx * 5.5);
      tri.lineTo(bx + dy * 5.5, by - dx * 5.5);
      tri.closePath();
      ctx.lineJoin = 'round';
      ctx.lineWidth = 3;
      ctx.strokeStyle = '#FFFFFF';
      ctx.stroke(tri);
      ctx.fillStyle = spec.color;
      ctx.fill(tri);
    }
    var pill = new Path2D();
    roundRect(pill, 0, 0, w, h, h / 2);
    ctx.save();
    ctx.shadowColor = 'rgba(10, 25, 35, 0.35)';
    ctx.shadowBlur = 3;
    ctx.shadowOffsetY = 1;
    ctx.fillStyle = '#FFFFFF';
    ctx.fill(pill);
    ctx.restore();
    var inner = new Path2D();
    roundRect(inner, BORDER, BORDER, w - BORDER * 2, h - BORDER * 2, h / 2 - BORDER);
    ctx.fillStyle = spec.color;
    ctx.fill(inner);
    ctx.save();
    ctx.translate(BORDER + PAD - 1, (h - GLYPH_H) / 2);
    drawGlyph(ctx, spec.kind, spec.dir, GLYPH_H, ink, spec.color);
    ctx.restore();
    if (label) {
      ctx.fillStyle = ink;
      ctx.font = FONT;
      ctx.textBaseline = 'middle';
      ctx.fillText(label, BORDER + PAD - 1 + glyphW + 5, h / 2 + 0.5);
    }
    return canvas;
  }

  /** 拉遠時的小圓點：有方向的話是一顆往上（北）的水滴形箭頭，OpenLayers 再依方位角轉過去 */
  function drawDot(color, arrow) {
    var size = 24, c = size / 2, r = 5.5;
    var canvas = document.createElement('canvas');
    canvas.width = canvas.height = size * RATIO;
    var ctx = canvas.getContext('2d');
    ctx.scale(RATIO, RATIO);
    var shape = new Path2D();
    if (arrow) {
      var tip = c - 10, half = Math.asin(r / 10);
      shape.moveTo(c, tip);
      shape.lineTo(c + r * Math.cos(half), c - r * Math.sin(half));
      shape.arc(c, c, r, -half, Math.PI + half);
      shape.closePath();
    } else {
      shape.arc(c, c, r, 0, Math.PI * 2);
    }
    ctx.lineJoin = 'round';
    ctx.lineWidth = 3;
    ctx.strokeStyle = '#FFFFFF';
    ctx.stroke(shape);
    ctx.fillStyle = color;
    ctx.fill(shape);
    return canvas;
  }

  /** 車輛圖示底下的時速小標籤 */
  function drawSpeed(kmh) {
    var text = kmh === 0 ? '停車' : kmh + ' km/h';
    var font = '700 11px "Noto Sans TC","PingFang TC","Microsoft JhengHei",system-ui,sans-serif';
    var w = Math.ceil(textWidth(text, font)) + 12, h = 17;
    var canvas = document.createElement('canvas');
    canvas.width = (w + 2) * RATIO;
    canvas.height = (h + 2) * RATIO;
    var ctx = canvas.getContext('2d');
    ctx.scale(RATIO, RATIO);
    ctx.translate(1, 1);
    var box = new Path2D();
    roundRect(box, 0, 0, w, h, 5);
    ctx.fillStyle = 'rgba(255,255,255,0.94)';
    ctx.fill(box);
    ctx.strokeStyle = 'rgba(28,42,50,0.25)';
    ctx.lineWidth = 1;
    ctx.stroke(box);
    ctx.fillStyle = '#1C2A32';
    ctx.font = font;
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'center';
    ctx.fillText(text, w / 2, h / 2 + 0.5);
    return canvas;
  }

  // 畫好的圖片存起來（同一種圖示只畫一次）
  var images = {};
  function cached(key, draw) {
    if (!images[key]) images[key] = draw().toDataURL();
    return images[key];
  }

  App.vehicles = {
    SHAPES: SHAPES,
    RATIO: RATIO,
    /** 即時圖層的一台車是哪一種車（捷運圖層裡的輕軌要分出來） */
    kind: function (layer, p) {
      if (layer === 'metro') {
        return LIGHT_RAIL_OPS[p.operator] || String(p.operator_name || '').indexOf('輕軌') >= 0 ? 'lightrail' : 'metro';
      }
      return SHAPES[layer] ? layer : 'metro';
    },
    /** 方位角（0 北、90 東）→ 車頭朝右或朝左 */
    facing: function (bearing) {
      var b = Number(bearing);
      return isFinite(b) && b > 180 && b < 360 ? 'l' : 'r';
    },
    /** 方位角 → 8 個方向（0 北、2 東……）；沒有方向回傳 -1 */
    octant: function (bearing) {
      var b = Number(bearing);
      if (bearing == null || bearing === '' || !isFinite(b)) return -1;
      return Math.round((((b % 360) + 360) % 360) / 45) % 8;
    },
    color: function (layer, p) {
      var c = String(p.color || '');
      if (layer === 'metro' && /^#[0-9a-f]{6}$/i.test(c)) return c.toUpperCase();
      return App.modes.info(layer).color;
    },
    /** 圖示旁的文字：公車路線、臺鐵「自強 172」、高鐵車次、捷運路線名 */
    label: function (layer, p) {
      var s = function (k) { return String(p[k] == null ? '' : p[k]).trim(); };
      if (layer === 'bus') return s('route');
      if (layer === 'tra') return [s('type').replace(/[（(].*$/, ''), s('no')].filter(Boolean).join(' ');
      if (layer === 'thsr') return s('no');
      if (layer === 'metro') return s('line_name');
      return '';
    },
    iconUrl: function (spec) {
      return cached(['veh', spec.kind, spec.color, spec.dir, spec.oct, spec.label].join('|'), function () { return drawVehicleIcon(spec); });
    },
    dotUrl: function (color, arrow) {
      return cached('dot|' + color + '|' + (arrow ? 'a' : 'o'), function () { return drawDot(color, arrow); });
    },
    speedUrl: function (kmh) {
      return cached('spd|' + kmh, function () { return drawSpeed(kmh); });
    },
    /** 行程標籤裡的小車子（SVG） */
    glyph: function (kind, ink, bg, height) {
      var s = SHAPES[kind];
      if (!s) return null;
      height = height || 12;
      var ns = 'http://www.w3.org/2000/svg';
      var svg = document.createElementNS(ns, 'svg');
      svg.setAttribute('class', 'vglyph');
      svg.setAttribute('viewBox', '0 0 ' + s.w + ' 12');
      svg.setAttribute('width', s.w / 12 * height);
      svg.setAttribute('height', height);
      svg.setAttribute('aria-hidden', 'true');
      svg.style.stroke = 'none';
      var add = function (d, style) {
        var p = document.createElementNS(ns, 'path');
        p.setAttribute('d', d);
        Object.assign(p.style, style);
        svg.appendChild(p);
        return p;
      };
      add(s.solid, { fill: ink });
      add(s.holes, { fill: bg });
      if (s.lines) {
        var l = add(s.lines, { fill: 'none', stroke: ink });
        l.setAttribute('stroke-width', '0.8');
        l.setAttribute('stroke-linecap', 'round');
      }
      return svg;
    },
    isVehicle: function (mode) { return !!SHAPES[mode]; }
  };
})(window.App);
