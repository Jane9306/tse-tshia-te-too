// 測試用的迷你 OpenLayers：這台電腦連不到 CDN，所以自己實作程式用到的部分，
// 真的把向量圖層（點、線、圖示、圓圈、文字）依樣式函式畫在 canvas 上，可以截圖檢查。底圖畫成格線。
(function () {
  var R = 6378137;
  var MAX_RES = 156543.03392804097;
  function fromLonLat(c) {
    var x = c[0] * Math.PI / 180 * R;
    var y = R * Math.log(Math.tan(Math.PI / 4 + c[1] * Math.PI / 360));
    return [x, y];
  }
  function toLonLat(c) {
    return [c[0] / R * 180 / Math.PI, (2 * Math.atan(Math.exp(c[1] / R)) - Math.PI / 2) * 180 / Math.PI];
  }

  function Base(o) { this.props = {}; this.listeners = {}; if (o) this.setProperties(o); }
  Base.prototype.get = function (k) { return this.props[k]; };
  Base.prototype.set = function (k, v) { this.props[k] = v; };
  Base.prototype.unset = function (k) { delete this.props[k]; };  // 真的 OpenLayers 也有 unset(key, silent)
  Base.prototype.setProperties = function (o) { for (var k in o) this.props[k] = o[k]; };
  Base.prototype.getProperties = function () { return Object.assign({}, this.props); };
  Base.prototype.on = function (t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); };
  Base.prototype.un = function () {};
  Base.prototype.fire = function (t, e) { (this.listeners[t] || []).forEach(function (f) { f(e || { type: t }); }); };

  function Feature(o) {
    Base.call(this);
    o = o || {};
    this.geometry = o.geometry || null;
    for (var k in o) if (k !== 'geometry') this.props[k] = o[k];
  }
  Feature.prototype = Object.create(Base.prototype);
  Feature.prototype.getGeometry = function () { return this.geometry; };
  Feature.prototype.setGeometry = function (g) { this.geometry = g; };
  Feature.prototype.getProperties = function () { var p = Object.assign({}, this.props); p.geometry = this.geometry; return p; };
  Feature.prototype.setStyle = function (s) { this.style = s; };

  function Geom(type, c) { this.type = type; this.c = c; }
  Geom.prototype.getCoordinates = function () { return this.c; };
  Geom.prototype.getType = function () { return this.type; };

  function View(o) {
    Base.call(this);
    this.center = o.center; this.zoom = o.zoom; this.maxZoom = o.maxZoom || 20; this.minZoom = o.minZoom || 0;
  }
  View.prototype = Object.create(Base.prototype);
  View.prototype.getCenter = function () { return this.center; };
  View.prototype.getZoom = function () { return this.zoom; };
  View.prototype.setZoom = function (z) { this.zoom = z; this.changed(); };
  View.prototype.setCenter = function (c) { this.center = c; this.changed(); };
  View.prototype.getResolution = function () { return MAX_RES / Math.pow(2, this.zoom); };
  View.prototype.getZoomForResolution = function (r) { return Math.log2(MAX_RES / r); };
  View.prototype.calculateExtent = function (size) {
    var r = this.getResolution();
    return [this.center[0] - size[0] / 2 * r, this.center[1] - size[1] / 2 * r, this.center[0] + size[0] / 2 * r, this.center[1] + size[1] / 2 * r];
  };
  View.prototype.animate = function (o) {
    if (o.center) this.center = o.center;
    if (o.zoom) this.zoom = o.zoom;
    this.changed();
  };
  View.prototype.fit = function (ext, o) {
    var size = this.map ? this.map.getSize() : [800, 600];
    var pad = (o && o.padding) || [0, 0, 0, 0];
    var w = Math.max(ext[2] - ext[0], 1), h = Math.max(ext[3] - ext[1], 1);
    var res = Math.max(w / (size[0] - pad[1] - pad[3]), h / (size[1] - pad[0] - pad[2]));
    this.center = [(ext[0] + ext[2]) / 2, (ext[1] + ext[3]) / 2];
    this.zoom = Math.min(this.getZoomForResolution(res), (o && o.maxZoom) || this.maxZoom);
    this.changed();
  };
  View.prototype.changed = function () { if (this.map) this.map.moved(); };

  function Source(o) {
    Base.call(this); this.features = []; this.o = o || {};
    var self = this;  // 有網址的圖磚來源：模擬第一張圖磚載完（真的 OpenLayers 會發 tileloadend）
    if (this.o.url) setTimeout(function () { self.fire('tileloadend'); }, 60);
  }
  Source.prototype = Object.create(Base.prototype);
  Source.prototype.clear = function () { this.features = []; this.changed(); };
  Source.prototype.addFeatures = function (f) { this.features = this.features.concat(f); this.changed(); };
  Source.prototype.addFeature = function (f) { this.features.push(f); this.changed(); };
  Source.prototype.getFeatures = function () { return this.features.slice(); };
  Source.prototype.removeFeature = function (f) { this.features = this.features.filter(function (x) { return x !== f; }); this.changed(); };
  Source.prototype.getFeatureById = function () { return null; };
  Source.prototype.changed = function () { if (window.__map) window.__map.render(); };

  function Layer(o) {
    Base.call(this);
    o = o || {};
    this.source = o.source; this.style = o.style; this.zIndex = o.zIndex || 0;
    this.visible = o.visible !== false; this.tile = false;
  }
  Layer.prototype = Object.create(Base.prototype);
  Layer.prototype.getSource = function () { return this.source; };
  Layer.prototype.setSource = function (s) { this.source = s; this.changed(); };
  Layer.prototype.setVisible = function (v) { this.visible = v; this.changed(); };
  Layer.prototype.getVisible = function () { return this.visible; };
  Layer.prototype.setStyle = function (s) { this.style = s; this.changed(); };
  Layer.prototype.changed = function () { if (window.__map) window.__map.render(); };
  function TileLayer(o) { Layer.call(this, o); this.tile = true; }
  TileLayer.prototype = Object.create(Layer.prototype);

  function Style(o) { this.o = o || {}; }
  Style.prototype.getImage = function () { return this.o.image; };
  Style.prototype.getStroke = function () { return this.o.stroke; };
  Style.prototype.getFill = function () { return this.o.fill; };
  Style.prototype.getText = function () { return this.o.text; };
  Style.prototype.getZIndex = function () { return this.o.zIndex || 0; };
  function Opt(o) { this.o = o || {}; }
  function Icon(o) {
    Opt.call(this, o);
    var img = new Image();
    var self = this;
    img.onload = function () { self.loaded = true; if (window.__map) window.__map.render(); };
    img.src = o.src;
    this.img = img;
  }
  function Circle(o) { Opt.call(this, o); }

  var images = {};
  function iconImage(icon) { return icon.loaded ? icon.img : null; }

  function Overlay(o) {
    this.element = o.element; this.offset = o.offset || [0, 0]; this.position = undefined;
    this.element.style.position = 'absolute';
    this.element.style.display = 'none';
  }
  Overlay.prototype.setPosition = function (p) {
    this.position = p;
    this.place();
  };
  Overlay.prototype.getPosition = function () { return this.position; };
  Overlay.prototype.panIntoView = function () {};
  Overlay.prototype.place = function () {
    if (!this.position || !this.map) { this.element.style.display = 'none'; return; }
    var px = this.map.getPixelFromCoordinate(this.position);
    this.element.style.display = 'block';
    this.element.style.left = (px[0] + this.offset[0]) + 'px';
    this.element.style.top = (px[1] + this.offset[1]) + 'px';
    this.element.style.transform = 'translate(-50%, -100%)';
  };

  function Map(o) {
    Base.call(this);
    this.view = o.view;
    this.view.map = this;
    this.layers = o.layers || [];
    this.target = typeof o.target === 'string' ? document.getElementById(o.target) : o.target;
    var vp = document.createElement('div');
    vp.className = 'ol-viewport';
    vp.style.cssText = 'position:absolute;inset:0;overflow:hidden';
    this.canvas = document.createElement('canvas');
    this.canvas.style.cssText = 'position:absolute;inset:0;width:100%;height:100%';
    vp.appendChild(this.canvas);
    this.target.appendChild(vp);
    this.viewport = vp;
    this.overlays = [];
    var self = this;
    (o.overlays || []).forEach(function (ov) { self.addOverlay(ov); });
    (o.controls || []).forEach(function (c) { self.addControl(c); });
    window.__map = this;
    vp.addEventListener('click', function (e) {
      var r = vp.getBoundingClientRect();
      var pixel = [e.clientX - r.left, e.clientY - r.top];
      if (e.target !== self.canvas) return;
      self.fire('singleclick', { pixel: pixel, coordinate: self.getCoordinateFromPixel(pixel), originalEvent: e });
    });
    setTimeout(function () { self.moved(); }, 0);
  }
  Map.prototype = Object.create(Base.prototype);
  Map.prototype.moved = function () {
    var self = this;
    clearTimeout(this.moveTimer);
    this.moveTimer = setTimeout(function () { self.fire('moveend'); }, 10);
    this.render();
  };
  Map.prototype.addControl = function (c) { this.viewport.appendChild(c.element); };
  Map.prototype.addInteraction = function () {};
  Map.prototype.getView = function () { return this.view; };
  Map.prototype.addLayer = function (l) { this.layers.push(l); this.render(); };
  Map.prototype.removeLayer = function (l) { this.layers = this.layers.filter(function (x) { return x !== l; }); this.render(); };
  Map.prototype.getTargetElement = function () { return this.target; };
  Map.prototype.getViewport = function () { return this.viewport; };
  Map.prototype.getSize = function () { return [this.target.clientWidth || 800, this.target.clientHeight || 600]; };
  Map.prototype.updateSize = function () { this.render(); };
  Map.prototype.addOverlay = function (ov) { this.viewport.appendChild(ov.element); ov.map = this; this.overlays.push(ov); };
  Map.prototype.getPixelFromCoordinate = function (c) {
    var v = this.view, size = this.getSize(), r = v.getResolution();
    return [(c[0] - v.center[0]) / r + size[0] / 2, (v.center[1] - c[1]) / r + size[1] / 2];
  };
  Map.prototype.getCoordinateFromPixel = function (p) {
    var v = this.view, size = this.getSize(), r = v.getResolution();
    return [v.center[0] + (p[0] - size[0] / 2) * r, v.center[1] - (p[1] - size[1] / 2) * r];
  };
  Map.prototype.getEventCoordinate = function () { return this.view.center; };
  Map.prototype.render = function () {
    var self = this;
    if (this.pending) return;
    this.pending = requestAnimationFrame(function () { self.pending = 0; self.draw(); });
  };
  Map.prototype.renderSync = function () { this.draw(); };

  /** 每個圖層算出要畫的東西（樣式函式回傳的 Style），依 zIndex 排序 */
  Map.prototype.ops = function () {
    var res = this.view.getResolution();
    var layers = this.layers.filter(function (l) { return l.visible && !l.tile && l.source; })
      .map(function (l, i) { return { l: l, i: i }; })
      .sort(function (a, b) { return (a.l.zIndex - b.l.zIndex) || (a.i - b.i); });
    var out = [];
    layers.forEach(function (x) {
      var l = x.l;
      var list = [];
      l.source.features.forEach(function (f) {
        var st = f.style || l.style;
        if (typeof st === 'function') st = st(f, res);
        if (!st) return;
        [].concat(st).forEach(function (s) { if (s) list.push({ f: f, s: s, layer: l }); });
      });
      list.sort(function (a, b) { return a.s.getZIndex() - b.s.getZIndex(); });
      out.push.apply(out, list);
    });
    return out;
  };

  Map.prototype.draw = function () {
    var size = this.getSize();
    var dpr = window.devicePixelRatio || 1;
    var cv = this.canvas;
    cv.width = size[0] * dpr; cv.height = size[1] * dpr;
    var ctx = cv.getContext('2d');
    ctx.scale(dpr, dpr);
    // 底圖：淺色格線
    ctx.fillStyle = '#EEF1F2';
    ctx.fillRect(0, 0, size[0], size[1]);
    ctx.strokeStyle = '#DDE3E6';
    ctx.lineWidth = 1;
    for (var gx = 0; gx < size[0]; gx += 64) { ctx.beginPath(); ctx.moveTo(gx + 0.5, 0); ctx.lineTo(gx + 0.5, size[1]); ctx.stroke(); }
    for (var gy = 0; gy < size[1]; gy += 64) { ctx.beginPath(); ctx.moveTo(0, gy + 0.5); ctx.lineTo(size[0], gy + 0.5); ctx.stroke(); }
    var self = this;
    this.hits = [];
    this.ops().forEach(function (op) { self.drawOp(ctx, op); });
    this.overlays.forEach(function (ov) { ov.place(); });
  };

  function strokeOf(ctx, stroke) {
    var o = stroke.o;
    ctx.strokeStyle = o.color || '#000';
    ctx.lineWidth = o.width || 1;
    ctx.lineCap = o.lineCap || 'round';
    ctx.lineJoin = o.lineJoin || 'round';
    ctx.setLineDash(o.lineDash || []);
  }

  Map.prototype.drawOp = function (ctx, op) {
    var g = op.f.getGeometry();
    if (!g) return;
    var s = op.s;
    var self = this;
    if (g.getType() === 'LineString') {
      var pts = g.getCoordinates().map(function (c) { return self.getPixelFromCoordinate(c); });
      if (s.getStroke() && pts.length > 1) {
        ctx.save();
        strokeOf(ctx, s.getStroke());
        ctx.beginPath();
        pts.forEach(function (p, i) { if (i) ctx.lineTo(p[0], p[1]); else ctx.moveTo(p[0], p[1]); });
        ctx.stroke();
        ctx.restore();
        this.hits.push({ f: op.f, layer: op.layer, line: pts });
      }
      return;
    }
    var px = this.getPixelFromCoordinate(g.getCoordinates());
    var im = s.getImage();
    if (im instanceof Icon) {
      var img = iconImage(im);
      if (img) {
        var o = im.o, sc = o.scale || 1, w = img.width * sc, h = img.height * sc;
        var anchor = o.anchor || [0.5, 0.5];
        var disp = o.displacement || [0, 0];
        ctx.save();
        ctx.globalAlpha = o.opacity == null ? 1 : o.opacity;
        ctx.translate(px[0] + disp[0], px[1] - disp[1]);
        ctx.rotate(o.rotation || 0);
        ctx.drawImage(img, -anchor[0] * w, -anchor[1] * h, w, h);
        ctx.restore();
        this.hits.push({ f: op.f, layer: op.layer, pt: px, r: Math.max(w, h) / 2 });
      }
    } else if (im instanceof Circle) {
      var c = im.o;
      ctx.save();
      ctx.beginPath();
      ctx.arc(px[0], px[1], c.radius, 0, Math.PI * 2);
      if (c.fill) { ctx.fillStyle = c.fill.o.color; ctx.fill(); }
      if (c.stroke) { strokeOf(ctx, c.stroke); ctx.stroke(); }
      ctx.restore();
      this.hits.push({ f: op.f, layer: op.layer, pt: px, r: c.radius + 2 });
    }
    var t = s.getText();
    if (t) {
      var to = t.o;
      ctx.save();
      ctx.font = to.font || '12px sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      if (to.stroke) { ctx.strokeStyle = to.stroke.o.color; ctx.lineWidth = to.stroke.o.width; ctx.strokeText(to.text, px[0] + (to.offsetX || 0), px[1] + (to.offsetY || 0)); }
      ctx.fillStyle = to.fill ? to.fill.o.color : '#000';
      ctx.fillText(to.text, px[0] + (to.offsetX || 0), px[1] + (to.offsetY || 0));
      ctx.restore();
    }
  };

  function distToSeg(p, a, b) {
    var dx = b[0] - a[0], dy = b[1] - a[1];
    var t = dx || dy ? Math.max(0, Math.min(1, ((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / (dx * dx + dy * dy))) : 0;
    return Math.hypot(p[0] - a[0] - t * dx, p[1] - a[1] - t * dy);
  }

  /** 由上往下找點到的東西（上面的圖層先） */
  Map.prototype.forEachFeatureAtPixel = function (pixel, cb, opt) {
    var tol = (opt && opt.hitTolerance) || 0;
    var hits = (this.hits || []).slice().reverse();
    for (var i = 0; i < hits.length; i++) {
      var h = hits[i];
      var ok = h.pt ? Math.hypot(pixel[0] - h.pt[0], pixel[1] - h.pt[1]) <= h.r + tol
        : h.line.some(function (p, k) { return k > 0 && distToSeg(pixel, h.line[k - 1], p) <= 3 + tol; });
      if (ok) {
        var r = cb(h.f, h.layer);
        if (r) return r;
      }
    }
    return undefined;
  };
  Map.prototype.hasFeatureAtPixel = function (pixel, opt) {
    return !!this.forEachFeatureAtPixel(pixel, function () { return true; }, opt);
  };
  /** 測試用：某個圖層的某個 feature 在畫面上的像素位置 */
  Map.prototype.pixelOf = function (f) {
    return this.getPixelFromCoordinate(f.getGeometry().getCoordinates());
  };

  function GeoJSON() {}
  GeoJSON.prototype.readFeatures = function (obj, opt) {
    var tf = opt && opt.featureProjection === 'EPSG:3857' ? fromLonLat : function (c) { return c; };
    var list = obj.type === 'FeatureCollection' ? obj.features : [obj];
    return list.map(function (f) {
      var g = f.geometry;
      var geom = g.type === 'Point' ? new Geom('Point', tf(g.coordinates))
        : g.type === 'LineString' ? new Geom('LineString', g.coordinates.map(tf))
          : new Geom(g.type, g.coordinates);
      var feat = new Feature(Object.assign({}, f.properties || {}));
      feat.setGeometry(geom);
      return feat;
    });
  };

  function ScaleLine() {  // 測試用：固定顯示 500 m
    this.element = document.createElement('div');
    this.element.className = 'ol-scale-line ol-unselectable';
    this.element.style.position = 'absolute';
    this.element.innerHTML = '<div class="ol-scale-line-inner" style="width: 96px;">500 m</div>';
  }
  // 控制項：做出和真的 OpenLayers 一樣的按鈕結構（截圖用）
  function ctrl(cls, buttons) {
    return function (o) {
      o = o || {};
      if (o.element) { this.element = o.element; return; }
      var el = document.createElement('div');
      el.className = cls + ' ol-unselectable ol-control';
      buttons.forEach(function (b) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.title = o[b[1]] || '';
        btn.textContent = b[0];
        el.appendChild(btn);
      });
      this.element = el;
    };
  }
  var Zoom = ctrl('ol-zoom', [['+', 'zoomInTipLabel'], ['–', 'zoomOutTipLabel']]);
  var Rotate = ctrl('ol-rotate ol-hidden', [['⇧', 'tipLabel']]);
  var FullScreen = ctrl('ol-full-screen', [['⤢', 'tipLabel']]);
  var Attribution = ctrl('ol-attribution ol-collapsed', [['i', 'tipLabel']]);
  var Control = ctrl('', []);
  function Translate() { Base.call(this); }
  Translate.prototype = Object.create(Base.prototype);
  window.ol = {
    Map: Map, View: View, Overlay: Overlay, Feature: Feature,
    layer: { Tile: TileLayer, Vector: Layer },
    source: { XYZ: Source, Vector: Source },
    geom: { Point: function (c) { return new Geom('Point', c); }, LineString: function (c) { return new Geom('LineString', c); } },
    control: { ScaleLine: ScaleLine, Zoom: Zoom, Rotate: Rotate, FullScreen: FullScreen, Attribution: Attribution, Control: Control },
    interaction: { Translate: Translate },
    style: { Style: Style, Icon: Icon, Circle: Circle, Fill: Opt, Stroke: Opt, Text: Opt },
    proj: {
      fromLonLat: fromLonLat, toLonLat: toLonLat,
      transformExtent: function (e) { var a = toLonLat([e[0], e[1]]), b = toLonLat([e[2], e[3]]); return [a[0], a[1], b[0], b[1]]; }
    },
    extent: {
      boundingExtent: function (pts) {
        var xs = pts.map(function (p) { return p[0]; }), ys = pts.map(function (p) { return p[1]; });
        return [Math.min.apply(null, xs), Math.min.apply(null, ys), Math.max.apply(null, xs), Math.max.apply(null, ys)];
      }
    },
    format: { GeoJSON: GeoJSON }
  };
})();
