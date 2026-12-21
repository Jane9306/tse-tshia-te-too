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
    },
    // 公共自行車：兩個輪子＋車架
    bike: {
      w: 20,
      solid: circle(4.2, 8, 3.4) + circle(15.8, 8, 3.4) + 'M7.4,2.2H10.2V3H7.4Z' + 'M13.6,1.8H15.8V2.6H13.6Z',
      holes: circle(4.2, 8, 2.3) + circle(15.8, 8, 2.3),
      lines: 'M4.2,8L7.6,3.4H14.2L15.8,8M7.6,3.4L10.4,8L14.2,3.4M4.2,8H10.4M14.6,2.2L14.2,3.4M8.8,2.6L7.6,3.4'
    },
    // 飛機（側面）：機身、垂直尾翼、機翼
    flight: {
      w: 28,
      solid: 'M1.4,6.4Q1.4,5 3,5H21Q25.8,5 27,6.6Q25.8,8 21,8H3Q1.4,8 1.4,6.4Z' + 'M1.8,5.2L1,1H3.6L7,5.2Z' + 'M10,7.4L16,11.4H18.6L15.6,7.4Z'
        + 'M1.4,6.8H5.6L2.2,8.6H1.4Z',
      holes: windows([8, 10, 12, 14, 16, 18], 5.8, 1.1, 1.1) + 'M22.4,5.6H24.4Q25.4,5.9 25.9,6.5H22.4Z'
    },
    // 渡輪（側面）：船身、客艙、駕駛台、煙囪
    ship: {
      w: 26,
      solid: 'M0.6,7H25.4L22.4,11H3.4Z' + 'M5,7V4.4Q5,3.8 5.6,3.8H18.4L20,7Z' + 'M8,3.8V2Q8,1.6 8.4,1.6H13.4L14.4,3.8Z' + 'M15.4,3.8V0.8H17.2V3.8Z',
      holes: windows([6.4, 9, 11.6, 14.2], 4.8, 1.6, 1.3) + rect(9, 2.3, 3.4, 0.9) + rect(1.4, 8.2, 23.2, 0.6)
    }
  };

  // 正面剪影：地圖和列表上的小圖示用（縮小時比側面好認）。高 12、寬 12。
  // 公車底下是兩個輪子；軌道車輛底下是兩條往外斜的軌道。站房、俯視飛機給車站圖示用。
  var LEGS = 'M3.7,10.6L2.4,11.8M8.3,10.6L9.6,11.8';
  var FRONT = {
    bus: {
      w: 12,
      solid: 'M3,0.6H9Q10.6,0.6 10.6,2.2V9.4Q10.6,10.2 9.8,10.2H2.2Q1.4,10.2 1.4,9.4V2.2Q1.4,0.6 3,0.6Z' + rect(2.3, 9.8, 2, 1.8) + rect(7.7, 9.8, 2, 1.8),
      holes: 'M2.6,2.9H9.4V6.7H2.6Z' + rect(3.4, 1.4, 5.2, 0.9) + circle(3.6, 8.4, 0.8) + circle(8.4, 8.4, 0.8),
      lines: 'M1.4,3H0.6V4.8M10.6,3H11.4V4.8'
    },
    metro: {
      w: 12,
      solid: 'M3.4,0.6H8.6Q11,0.6 11,3V9.4Q11,10.2 10.2,10.2H1.8Q1,10.2 1,9.4V3Q1,0.6 3.4,0.6Z',
      holes: 'M2.4,3.2Q2.4,2 3.6,2H8.4Q9.6,2 9.6,3.2V6.3H2.4Z' + circle(3.3, 8.3, 0.85) + circle(8.7, 8.3, 0.85),
      lines: LEGS
    },
    tra: {
      w: 12,
      solid: 'M2.6,0.6H9.4L11,2.2V9.4Q11,10.2 10.2,10.2H1.8Q1,10.2 1,9.4V2.2Z',
      holes: rect(4, 1.3, 4, 1) + 'M2.2,3.1H5.7V6.3H2.2Z' + 'M6.3,3.1H9.8V6.3H6.3Z' + rect(1, 7.1, 10, 0.7) + circle(2.9, 8.9, 0.65) + circle(9.1, 8.9, 0.65),
      lines: LEGS
    },
    thsr: {
      w: 12,
      solid: 'M6,0.6C9.4,0.6 11.2,3 11.2,6.4V9.4Q11.2,10.2 10.4,10.2H1.6Q0.8,10.2 0.8,9.4V6.4C0.8,3 2.6,0.6 6,0.6Z',
      holes: 'M2.5,4.8C3.1,3 4.4,2 6,2C7.6,2 8.9,3 9.5,4.8L9.1,5.6H2.9Z' + 'M1.9,7.6H4.4L4,8.5H1.9Z' + 'M10.1,7.6H7.6L8,8.5H10.1Z',
      lines: LEGS
    },
    lightrail: {
      w: 12,
      solid: 'M3.4,2.6H8.6Q10.8,2.6 10.8,4.8V9.4Q10.8,10.2 10,10.2H2Q1.2,10.2 1.2,9.4V4.8Q1.2,2.6 3.4,2.6Z',
      holes: 'M2.4,4.9Q2.4,3.8 3.5,3.8H8.5Q9.6,3.8 9.6,4.9V7.1H2.4Z' + circle(3.3, 8.7, 0.7) + circle(8.7, 8.7, 0.7),
      lines: 'M4.2,2.6L6,0.8L7.8,2.6M4.8,0.8H7.2' + LEGS
    },
    station: {
      w: 12,
      solid: 'M6,0.5L11.6,4H0.4Z' + rect(1.4, 4.6, 9.2, 6.8),
      holes: circle(6, 2.6, 0.75) + rect(4.8, 7.4, 2.4, 4) + rect(2.4, 5.8, 1.6, 1.6) + rect(8, 5.8, 1.6, 1.6)
    },
    plane: {
      w: 12,
      solid: 'M5.3,1.4Q6,-0.2 6.7,1.4V9.6L8.4,10.8V11.6H3.6V10.8L5.3,9.6Z' + 'M5.3,4.4L0.4,7.4V8.6L5.3,7.2Z' + 'M6.7,4.4L11.6,7.4V8.6L6.7,7.2Z',
      holes: ''
    }
  };
  function shapeOf(kind, front) {
    return front ? FRONT[kind] || SHAPES[kind] : SHAPES[kind] || FRONT[kind];
  }

  // 車站種類 → 圖示裡畫哪一種剪影、外框形狀（軌道方形、公車和機場圓形、港口菱形）
  var PLACE_SHAPE = {
    tra: ['tra', 'square'], thsr: ['thsr', 'square'], metro: ['metro', 'square'], lightrail: ['lightrail', 'square'], hub: ['station', 'square'],
    bus: ['bus', 'sign'], busgroup: ['bus', 'sign'], bike: ['bike', 'square'], air: ['plane', 'circle'], ferry: ['ship', 'diamond'], port: ['ship', 'diamond']
  };

  var LIGHT_RAIL_OPS = { NTDLRT: 1, NTALRT: 1, KLRT: 1, TLRT: 1 };
  var RATIO = Math.min(3, Math.max(2, Math.ceil(window.devicePixelRatio || 1)));  // 依螢幕密度畫（Galaxy、iPhone 是 3），圖示才清楚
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

  function drawGlyph(ctx, kind, dir, height, ink, bg, front) {
    var shape = shapeOf(kind, front);
    var k = height / 12;
    ctx.save();
    if (dir === 'l') {
      ctx.translate(shape.w * k, 0);
      ctx.scale(-1, 1);
    }
    ctx.scale(k, k);
    ctx.fillStyle = ink;
    ctx.fill(new Path2D(shape.solid));
    if (shape.holes) {
      ctx.fillStyle = bg;
      ctx.fill(new Path2D(shape.holes));
    }
    if (shape.lines) {
      ctx.strokeStyle = ink;
      ctx.lineWidth = front ? 1.05 : 0.8;
      ctx.lineCap = 'round';
      ctx.lineJoin = 'round';
      ctx.stroke(new Path2D(shape.lines));
    }
    ctx.restore();
  }

  var SPEED_FONT = '600 11px "Noto Sans TC","PingFang TC","Microsoft JhengHei",system-ui,sans-serif';
  /** 圓角膠囊（運具或路線顏色、白邊）：左邊白色圓形裡放正面剪影，右邊路線或車次、時速；oct 是外面的小三角形指的方向 */
  function drawVehicleIcon(spec) {
    var label = (spec.label || '').trim();
    var speed = (spec.speed || '').trim();
    var D = H - BORDER * 2 - 4;  // 白色圓形的直徑
    var textX = BORDER + 2 + D + 5;
    var labelW = label ? Math.ceil(textWidth(label)) : 0;
    var speedW = speed ? Math.ceil(textWidth(speed, SPEED_FONT)) : 0;
    var w = label || speed ? textX + labelW + (label && speed ? 6 : 0) + speedW + 8 + BORDER : H;
    w = Math.ceil(Math.max(w, H));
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
    var discX = label || speed ? BORDER + 2 + D / 2 : w / 2;
    ctx.beginPath();
    ctx.arc(discX, h / 2, D / 2, 0, Math.PI * 2);
    ctx.fillStyle = '#FFFFFF';
    ctx.fill();
    ctx.save();
    ctx.translate(discX - 5.5, h / 2 - 5.5);
    drawGlyph(ctx, spec.kind, 'r', 11, spec.color, '#FFFFFF', true);
    ctx.restore();
    ctx.textBaseline = 'middle';
    ctx.fillStyle = ink;
    if (label) {
      ctx.font = FONT;
      ctx.fillText(label, textX, h / 2 + 0.5);
    }
    if (speed) {
      ctx.globalAlpha = 0.85;
      ctx.font = SPEED_FONT;
      ctx.fillText(speed, textX + labelW + (label ? 6 : 0), h / 2 + 0.5);
      ctx.globalAlpha = 1;
    }
    return canvas;
  }

  /** 拉遠時的小點：公車圓形、軌道圓角方形、船菱形（不轉，色盲也分得出來） */
  function drawDot(color, shape) {
    var size = 24, c = size / 2, r = 5.5;
    var canvas = document.createElement('canvas');
    canvas.width = canvas.height = size * RATIO;
    var ctx = canvas.getContext('2d');
    ctx.scale(RATIO, RATIO);
    var path = new Path2D();
    if (shape === 'square') {
      roundRect(path, c - r, c - r, r * 2, r * 2, 2.5);
    } else if (shape === 'diamond') {
      path.moveTo(c, c - r - 1.5);
      path.lineTo(c + r + 1.5, c);
      path.lineTo(c, c + r + 1.5);
      path.lineTo(c - r - 1.5, c);
      path.closePath();
    } else {
      path.arc(c, c, r, 0, Math.PI * 2);
    }
    ctx.lineJoin = 'round';
    ctx.lineWidth = 3;
    ctx.strokeStyle = '#FFFFFF';
    ctx.stroke(path);
    ctx.fillStyle = color;
    ctx.fill(path);
    return canvas;
  }

  /** 小點外面的方向箭頭：朝上（北）畫，OpenLayers 再依方位角轉過去 */
  function drawArrow(color) {
    var size = 24, c = size / 2;
    var canvas = document.createElement('canvas');
    canvas.width = canvas.height = size * RATIO;
    var ctx = canvas.getContext('2d');
    ctx.scale(RATIO, RATIO);
    var tri = new Path2D();
    tri.moveTo(c, 0.8);
    tri.lineTo(c + 3.6, 5.6);
    tri.lineTo(c - 3.6, 5.6);
    tri.closePath();
    ctx.lineJoin = 'round';
    ctx.lineWidth = 2.5;
    ctx.strokeStyle = '#FFFFFF';
    ctx.stroke(tri);
    ctx.fillStyle = color;
    ctx.fill(tri);
    return canvas;
  }

  /** 地圖上的車站：方形（軌道）、圓形（公車、機場）、菱形（港口），裡面一個白色正面剪影 */
  function drawPlace(kind, color, ink) {
    var spec = PLACE_SHAPE[kind] || ['station', 'square'];
    var box = 22, pad = 3, c = box / 2;
    var canvas = document.createElement('canvas');
    canvas.width = canvas.height = (box + pad * 2) * RATIO;
    var ctx = canvas.getContext('2d');
    ctx.scale(RATIO, RATIO);
    ctx.translate(pad, pad);
    var path = new Path2D();
    if (spec[1] === 'circle') {
      path.arc(c, c, c - 0.5, 0, Math.PI * 2);
    } else if (spec[1] === 'sign') {  // 站牌：圓角比較小的方牌
      roundRect(path, 1.5, 1.5, box - 3, box - 3, 4);
    } else if (spec[1] === 'diamond') {
      path.moveTo(c, 0);
      path.lineTo(box, c);
      path.lineTo(c, box);
      path.lineTo(0, c);
      path.closePath();
    } else {
      roundRect(path, 0.5, 0.5, box - 1, box - 1, 6);
    }
    // 公車站牌：白底、路線色框和剪影（像路邊的站牌）；公車本身是實心色塊＋白色剪影。兩個顏色反過來，一眼分得出站和車
    var sign = kind === 'bus' || kind === 'busgroup';
    ctx.save();
    ctx.shadowColor = 'rgba(0,0,0,.3)';
    ctx.shadowBlur = 2.5;
    ctx.shadowOffsetY = 1;
    ctx.fillStyle = sign ? '#FFFFFF' : color;
    ctx.fill(path);
    ctx.restore();
    ctx.lineWidth = sign ? 2.6 : 1.8;
    ctx.strokeStyle = sign ? color : '#FFFFFF';
    ctx.stroke(path);
    if (sign) { ink = color; color = '#FFFFFF'; }
    var shape = shapeOf(spec[0], true);
    var gh = spec[1] === 'diamond' ? 9 : 13;
    var gw = shape.w / 12 * gh;
    if (gw > box - 7) {
      gh = gh * (box - 7) / gw;
      gw = box - 7;
    }
    ctx.save();
    ctx.translate(c - gw / 2, c - gh / 2);
    drawGlyph(ctx, spec[0], 'r', gh, ink, color, true);
    ctx.restore();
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
  /** 站點圖示：圓角方塊裡一個運具剪影（公共自行車站用），可以在右邊加數字 */
  function drawStation(kind, color, ink, label) {
    var box = 22, pad = 3, font = '700 11px -apple-system,"PingFang TC","Noto Sans TC",sans-serif';
    var tw = label ? Math.ceil(textWidth(label, font)) + 10 : 0;
    var w = box + (label ? tw + 2 : 0), h = box;
    var canvas = document.createElement('canvas');
    canvas.width = (w + pad * 2) * RATIO;
    canvas.height = (h + pad * 2) * RATIO;
    var ctx = canvas.getContext('2d');
    ctx.scale(RATIO, RATIO);
    ctx.translate(pad, pad);
    ctx.shadowColor = 'rgba(0,0,0,.28)';
    ctx.shadowBlur = 3;
    ctx.shadowOffsetY = 1;
    var path = new Path2D();
    roundRect(path, 0, 0, w, h, 7);
    ctx.fillStyle = color;
    ctx.fill(path);
    ctx.shadowColor = 'transparent';
    ctx.lineWidth = 1.6;
    ctx.strokeStyle = '#FFFFFF';
    ctx.stroke(path);
    var shape = SHAPES[kind];
    var gh = 12 * (box - 8) / shape.w;
    ctx.save();
    ctx.translate((box - (box - 8)) / 2, (h - gh) / 2);
    drawGlyph(ctx, kind, 'r', gh, ink, color);
    ctx.restore();
    if (label) {
      ctx.fillStyle = 'rgba(255,255,255,.92)';
      var pill = new Path2D();
      roundRect(pill, box - 1, 4, tw, h - 8, 7);
      ctx.fill(pill);
      ctx.fillStyle = '#13202B';
      ctx.font = font;
      ctx.textBaseline = 'middle';
      ctx.fillText(label, box + 4, h / 2 + 0.5);
    }
    return canvas;
  }

  function cached(key, draw) {
    if (!images[key]) images[key] = draw().toDataURL();
    return images[key];
  }

  App.vehicles = {
    SHAPES: SHAPES,
    FRONT: FRONT,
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
      return cached(['veh', spec.kind, spec.color, spec.oct, spec.label, spec.speed || ''].join('|'), function () { return drawVehicleIcon(spec); });
    },
    placeUrl: function (kind, color, ink) {
      return cached(['pl', kind, color, ink].join('|'), function () { return drawPlace(kind, color, ink); });
    },
    /** 車站種類 → 圖示裡的剪影（沒有的回傳 null，就用文字） */
    placeKind: function (kind) { return PLACE_SHAPE[kind] ? PLACE_SHAPE[kind][0] : null; },
    arrowUrl: function (color) {
      return cached('arrow|' + color, function () { return drawArrow(color); });
    },
    stationUrl: function (kind, color, ink, label) {
      return cached(['st', kind, color, ink, label || ''].join('|'), function () { return drawStation(kind, color, ink, label); });
    },
    dotUrl: function (color, shape) {
      return cached('dot|' + color + '|' + shape, function () { return drawDot(color, shape); });
    },
    speedUrl: function (kmh) {
      return cached('spd|' + kmh, function () { return drawSpeed(kmh); });
    },
    /** 行程標籤裡的小車子（SVG） */
    glyph: function (kind, ink, bg, height, front) {
      var s = shapeOf(kind, front);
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
      if (s.holes) add(s.holes, { fill: bg });
      if (s.lines) {
        var l = add(s.lines, { fill: 'none', stroke: ink });
        l.setAttribute('stroke-width', kind === 'bike' ? '1.2' : front ? '1.05' : '0.8');
        l.setAttribute('stroke-linejoin', 'round');
        l.setAttribute('stroke-linecap', 'round');
      }
      return svg;
    },
    isVehicle: function (mode) { return !!SHAPES[mode]; }
  };
})(window.App);
