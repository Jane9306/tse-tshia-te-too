// 地圖（MapLibre GL）：底圖、鐵路捷運路線、車站、行程路線、即時車輛、附近站點。
// 點地圖可以設定出發地或目的地，點車站可以看即時看板，點公車會畫出這台車接下來要走的路線。
import { useEffect, useRef, useState } from 'react';
import maplibregl from 'maplibre-gl';
import type { GeoJSONSource, LayerSpecification, Map as MLMap, SourceSpecification, StyleSpecification } from 'maplibre-gl';
import { api } from '../api';
import { HUB_COLOR, legColor, modeInfo, PLACE_KIND_LABEL } from '../lib/modes';
import { fmtTime } from '../lib/format';
import { dotId, drawDot, drawSpeed, drawVehicleIcon, facing, ICON_RATIO, iconId, octant, parseDotId, parseIconId, parseSpeedId, speedId, vehicleColor, vehicleKind, vehicleLabel } from '../lib/vehicles';
import type { BoardRef, BusRoute, FeatureCollection, Journey, LiveId, LiveState, Place, RouteRef, TrainRun } from '../types';

export type Basemap = 'gray' | 'color' | 'photo' | 'osm' | 'ofm' | 'ofm-light' | 'esri' | 'gmap' | 'gsat' | 'google' | 'google-sat';

interface BasemapInfo {
  label: string;
  tiles: string | string[];
  maxzoom: number;
  attribution: string;
  google?: 'roadmap' | 'satellite'; // Google 地圖的圖磚網址要先向後端拿（需要金鑰）
  vector?: { light: string; dark: string }; // OpenFreeMap 向量底圖：淺色、深色模式各用哪個樣式
}

export const BASEMAPS: Record<Basemap, BasemapInfo> = {
  gray: {
    label: '灰階地圖',
    tiles: 'https://wmts.nlsc.gov.tw/wmts/EMAP01/default/GoogleMapsCompatible/{z}/{y}/{x}',
    maxzoom: 18, attribution: '© 內政部國土測繪中心',
  },
  color: {
    label: '彩色地圖',
    tiles: 'https://wmts.nlsc.gov.tw/wmts/EMAP/default/GoogleMapsCompatible/{z}/{y}/{x}',
    maxzoom: 18, attribution: '© 內政部國土測繪中心',
  },
  photo: {
    label: '衛星影像',
    tiles: 'https://wmts.nlsc.gov.tw/wmts/PHOTO2/default/GoogleMapsCompatible/{z}/{y}/{x}',
    maxzoom: 18, attribution: '© 內政部國土測繪中心',
  },
  osm: {
    label: 'OpenStreetMap',
    tiles: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    maxzoom: 19, attribution: '© OpenStreetMap 貢獻者',
  },
  // OpenFreeMap：免金鑰的向量底圖（OpenStreetMap 資料），字和道路都很清楚，深色模式自動換深色樣式
  ofm: { label: 'OpenFreeMap 街道圖', tiles: '', maxzoom: 20, attribution: '', vector: { light: 'liberty', dark: 'dark' } },
  'ofm-light': { label: 'OpenFreeMap 淺色', tiles: '', maxzoom: 20, attribution: '', vector: { light: 'positron', dark: 'dark' } },
  esri: {
    label: 'Esri 衛星影像',
    tiles: 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
    maxzoom: 19, attribution: 'Esri、Maxar、Earthstar Geographics、GIS User Community',
  },
  // 課堂教的寫法：直接接 Google 的圖磚網址，不用金鑰（不是 Google 公開的 API，條款不允許，隨時可能被擋）
  gmap: {
    label: 'Google 地圖・課堂網址',
    tiles: [0, 1, 2, 3].map((n) => `https://mt${n}.google.com/vt/lyrs=m&hl=zh-TW&x={x}&y={y}&z={z}`),
    maxzoom: 20, attribution: '© Google',
  },
  gsat: {
    label: 'Google 衛星・課堂網址',
    tiles: [0, 1, 2, 3].map((n) => `https://mt${n}.google.com/vt/lyrs=y&hl=zh-TW&x={x}&y={y}&z={z}`),
    maxzoom: 20, attribution: '© Google',
  },
  google: { label: 'Google 地圖・金鑰版', tiles: '', maxzoom: 22, attribution: '', google: 'roadmap' },
  'google-sat': { label: 'Google 衛星・金鑰版', tiles: '', maxzoom: 22, attribution: '', google: 'satellite' },
};

const TDX_CREDIT = '資料介接「交通部 TDX 平臺」';
export const LIVE_IDS: LiveId[] = ['bus', 'metro', 'tra', 'thsr', 'bike'];
type VehicleLayer = Exclude<LiveId, 'bike'>;
const VEHICLE_LAYERS: VehicleLayer[] = ['bus', 'metro', 'tra', 'thsr'];
/** 拉近到這個縮放等級才畫車輛圖示（之前是小圓點）；公車很多，要拉得比較近 */
const ICON_ZOOM: Record<VehicleLayer, number> = { bus: 14.5, metro: 11.5, tra: 9.5, thsr: 8.5 };
/** 再拉近到這裡，圖示旁邊加上路線或車次 */
const LABEL_ZOOM: Record<VehicleLayer, number> = { bus: 16, metro: 13.5, tra: 12, thsr: 11 };
const EMPTY = { type: 'FeatureCollection' as const, features: [] };
type GeoJSONData = Parameters<GeoJSONSource['setData']>[0];

interface Props {
  journey: Journey | null;
  from: Place | null;
  to: Place | null;
  live: Record<LiveId, LiveState>;
  liveOn: Set<LiveId>;
  city: string;
  nearby: Place[];
  basemap: Basemap;
  showStations: boolean;
  focus: Place | null; // 正在看哪一站的看板：地圖移過去並標出來
  onPick: (role: 'from' | 'to', place: Place) => void;
  onBoard: (ref: BoardRef) => void;
  onMoveEnd: (center: { lat: number; lon: number }) => void;
  onBasemapError: (message: string) => void;
  onRoute: (ref: RouteRef) => void; // 打開路線動態／列車時刻表
}

/** 地圖縮放到哪裡要畫哪些車站：拉遠只畫鐵路和轉乘站區，拉近才畫公車站牌、YouBike */
export function stationKinds(zoom: number): string[] {
  if (zoom < 10.5) return [];
  if (zoom < 13) return ['tra', 'thsr', 'hub'];
  if (zoom < 15) return ['tra', 'thsr', 'hub', 'metro', 'lightrail'];
  return ['tra', 'thsr', 'hub', 'metro', 'lightrail', 'bus', 'bike'];
}

const BOARD_KINDS = new Set(['tra', 'thsr', 'metro', 'lightrail', 'bus', 'bike', 'hub']);

const darkQuery = typeof matchMedia === 'function' ? matchMedia('(prefers-color-scheme: dark)') : null;

function basePaint(basemap: Basemap, dark: boolean) {
  if (!dark) return { 'raster-brightness-min': 0, 'raster-brightness-max': 1, 'raster-saturation': 0, 'raster-contrast': 0 };
  if (basemap === 'photo' || basemap === 'google-sat' || basemap === 'gsat' || basemap === 'esri') {
    return { 'raster-brightness-min': 0, 'raster-brightness-max': 0.75, 'raster-saturation': -0.2, 'raster-contrast': 0 };
  }
  // 深色模式：把淺色底圖的亮度反過來（最亮變最暗）
  return { 'raster-brightness-min': 0.92, 'raster-brightness-max': 0.1, 'raster-saturation': -0.75, 'raster-contrast': 0.05 };
}

async function baseSource(basemap: Basemap) {
  const b = BASEMAPS[basemap];
  if (b.google) {
    const g = await api.googleBasemap(b.google);
    return { type: 'raster' as const, tiles: [g.tiles], tileSize: g.tile_size, maxzoom: b.maxzoom, attribution: `${g.attribution}｜${TDX_CREDIT}` };
  }
  const tiles = Array.isArray(b.tiles) ? b.tiles : [b.tiles];
  return { type: 'raster' as const, tiles, tileSize: 256, maxzoom: b.maxzoom, attribution: `${b.attribution}｜${TDX_CREDIT}` };
}

const OFM_STYLES = 'https://tiles.openfreemap.org/styles/';
const VEC = 'vb-'; // 向量底圖的圖層、來源都加這個前綴：換底圖時才分得出哪些是底圖
const vectorStyles: Record<string, StyleSpecification> = {};

async function vectorStyle(name: string): Promise<StyleSpecification> {
  if (vectorStyles[name]) return vectorStyles[name];
  const res = await fetch(OFM_STYLES + name);
  if (!res.ok) throw new Error(`OpenFreeMap 回應 ${res.status}`);
  vectorStyles[name] = (await res.json()) as StyleSpecification;
  return vectorStyles[name];
}

/** 地名、路名改成優先顯示中文（OpenFreeMap 預設會顯示拉丁字母） */
function chineseLabels(layer: LayerSpecification): LayerSpecification {
  const layout = (layer as { layout?: Record<string, unknown> }).layout;
  const text = layout?.['text-field'];
  if (!text || !JSON.stringify(text).includes('name')) return layer;
  return { ...layer, layout: { ...layout, 'text-field': ['coalesce', ['get', 'name:zh-Hant'], ['get', 'name:zh'], ['get', 'name'], ['get', 'name_en']] } } as LayerSpecification;
}

/** 拿掉目前的底圖（點陣的 base，或向量底圖的 vb-*） */
function clearBase(map: MLMap) {
  const style = map.getStyle();
  for (const l of style.layers ?? []) if (l.id === 'base' || l.id.startsWith(VEC)) map.removeLayer(l.id);
  for (const id of Object.keys(style.sources ?? {})) if (id === 'base' || id.startsWith(VEC)) map.removeSource(id);
}

/** 把 OpenFreeMap 的樣式放到最下面（來源、圖層都加上前綴，不會跟我們自己的圖層撞名） */
function addVectorBase(map: MLMap, style: StyleSpecification, below: string | undefined) {
  if (style.glyphs) map.setGlyphs(style.glyphs);
  const sprite = typeof style.sprite === 'string' ? style.sprite : Array.isArray(style.sprite) ? style.sprite[0]?.url : undefined;
  if (sprite) map.setSprite(sprite);
  Object.entries(style.sources as Record<string, SourceSpecification>).forEach(([id, src], k) => {
    const credit = [(src as { attribution?: string }).attribution, k === 0 ? TDX_CREDIT : ''].filter(Boolean).join('｜');
    map.addSource(VEC + id, { ...src, attribution: credit } as SourceSpecification);
  });
  for (const layer of style.layers) {
    const source = (layer as { source?: string }).source;
    map.addLayer(chineseLabels({ ...layer, id: VEC + layer.id, ...(source ? { source: VEC + source } : {}) } as LayerSpecification), below);
  }
}

/** 安全地建立 DOM（不用 innerHTML，避免資料裡的文字被當成程式碼） */
function el(tag: string, props: Record<string, string> = {}, ...children: (Node | string | null | undefined)[]) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (k === 'class') node.className = v;
    else node.setAttribute(k, v);
  }
  for (const c of children) if (c != null) node.append(c);
  return node;
}

function pickButtons(place: Place, onPick: Props['onPick'], close: () => void) {
  const make = (role: 'from' | 'to', text: string) => {
    const b = el('button', { type: 'button', class: role === 'from' ? 'pop-btn' : 'pop-btn is-primary' }, text);
    b.addEventListener('click', () => {
      onPick(role, place);
      close();
    });
    return b;
  };
  return el('div', { class: 'pop-actions' }, make('from', '從這裡出發'), make('to', '到這裡'));
}

function stationPopup(place: Place, detail: string, onBoard: Props['onBoard'], onPick: Props['onPick'], close: () => void) {
  const nodes: HTMLElement[] = [el('p', { class: 'pop-kind' }, detail), el('h3', {}, place.name)];
  if (BOARD_KINDS.has(place.kind)) {
    const b = el('button', { type: 'button', class: 'pop-btn is-primary pop-wide' }, place.kind === 'hub' ? '看站區裡的車站' : '即時看板');
    b.addEventListener('click', () => {
      onBoard({ id: place.id, name: place.name, kind: place.kind });
      close();
    });
    nodes.push(el('div', { class: 'pop-actions' }, b));
  }
  const actions = pickButtons(place, onPick, close);
  actions.querySelectorAll('.is-primary').forEach((n) => n.classList.remove('is-primary'));
  nodes.push(actions);
  return el('div', { class: 'pop' }, ...nodes);
}

function placeDetailText(p: Place): string {
  return [p.operator || PLACE_KIND_LABEL[p.kind], p.lines?.slice(0, 6).join('、')].filter(Boolean).join('　');
}

/** 列車的時速沒有 GPS，是用時刻表和加減速曲線推估的 */
function estSpeed(v: unknown): string {
  if (v == null || v === '') return '';
  return Number(v) === 0 ? '停車中' : `約 ${v} 公里（推估）`;
}

function vehiclePopup(id: LiveId, p: Record<string, unknown>, extra?: HTMLElement): HTMLElement {
  const s = (k: string) => (p[k] == null || p[k] === '' ? '' : String(p[k]));
  const rows: [string, string][] = [];
  let title = '';
  let kind = modeInfo(id).label;
  if (id === 'bus') {
    title = `${s('route')} 路`;
    rows.push(['車牌', s('plate')], ['時速', p.speed == null || p.speed === '' ? '' : `${s('speed')} 公里（GPS）`], ['GPS 時間', fmtTime(s('time'))],
      ['資料', s('source') === 'open' ? '雙北公車開放資料' : 'TDX']);
  } else if (id === 'bike') {
    title = s('name');
    kind = 'YouBike 站';
    rows.push(['可借', s('rent')], ['可還', s('return')], ['電輔車', s('ebikes')]);
  } else if (id === 'metro') {
    title = `${s('line_name')} 往 ${s('headsign')}`;
    kind = s('operator_name');
    rows.push(['位置', s('at') ? `停靠 ${s('at')}` : `${s('prev')} → ${s('next')}`],
      ['時速', estSpeed(p.speed)],
      ['資料', s('source') === 'live' ? '到站看板校正' : s('source') === 'timetable' ? '依逐班時刻表' : '依班距推估']);
  } else {
    title = `${s('type')} ${s('no')} 次`;
    rows.push(['行駛', `${s('from')} → ${s('to')}`],
      ['位置', s('at') ? `停靠 ${s('at')}` : `${s('prev')} → ${s('next')}`],
      ['時速', estSpeed(p.speed)],
      ['誤點', p.delay == null ? '沒有即時資料（依時刻表推估）' : Number(p.delay) > 0 ? `${s('delay')} 分` : '準點']);
  }
  const dl = el('dl');
  for (const [k, v] of rows) if (v) dl.append(el('dt', {}, k), el('dd', {}, v));
  return el('div', { class: 'pop' }, el('p', { class: 'pop-kind' }, kind), el('h3', {}, title), extra ?? null, dl);
}

/** 即時車輛加上地圖圖示的名稱：icon 是只有車子的，icon_full 是車子 + 路線或車次 */
function withIcons(id: LiveId, data: FeatureCollection): FeatureCollection {
  if (id === 'bike') return data;
  return {
    ...data,
    features: data.features.map((f) => {
      const p = f.properties;
      const kind = vehicleKind(id, p);
      const heading = id === 'bus' ? p.azimuth : p.bearing;
      const oct = octant(heading);
      const color = vehicleColor(id, p);
      const base = { kind, color, dir: facing(heading), oct };
      return {
        ...f,
        properties: {
          ...p,
          icon: iconId({ ...base, label: '' }),
          icon_full: iconId({ ...base, label: vehicleLabel(id, p) }),
          dot: dotId(color, oct >= 0), // 小圓點：有方向就是箭頭
          heading: oct >= 0 ? Number(heading) : 0,
          spd: speedId(p.speed), // 時速標籤：公車是 GPS 回報的，列車是推估的
        },
      };
    }),
  };
}

const sq = (a: number[], b: number[]) => (a[0] - b[0]) ** 2 + ((a[1] - b[1]) * 1.1) ** 2;
function nearestIndex(points: number[][], p: number[]): number {
  let best = 0;
  points.forEach((q, i) => {
    if (sq(q, p) < sq(points[best], p)) best = i;
  });
  return best;
}

const clockFmt = new Intl.DateTimeFormat('zh-TW', { timeZone: 'Asia/Taipei', hour: '2-digit', minute: '2-digit', hour12: false });
const BUS_MPS = 5; // 市區公車平均約時速 18 公里
const DWELL_S = 20; // 每站停靠

/** 公車到後面每一站的時間：TDX 有這台車的預估就用，沒有就從前一站（或車子現在的位置）依距離推估 */
export function busStopTimes(route: BusRoute, bus: [number, number], next: number, now = Date.now()) {
  const meters = (a: number[], b: number[]) => {
    const kx = 111320 * Math.cos((((a[1] + b[1]) / 2) * Math.PI) / 180);
    return Math.hypot((a[0] - b[0]) * kx, (a[1] - b[1]) * 110574) * 1.25; // 路不是直的
  };
  const out: ({ text: string; guess: boolean } | null)[] = route.stops.map(() => null);
  let t = now;
  let prev: number[] = bus;
  for (let i = next; i < route.stops.length; i += 1) {
    const s = route.stops[i];
    const here = [s.lon, s.lat];
    const known = s.eta != null && s.eta >= 0;
    t = known ? now + s.eta! * 1000 : t + (meters(prev, here) / BUS_MPS + (i > next ? DWELL_S : 0)) * 1000;
    out[i] = { text: clockFmt.format(new Date(t)), guess: !known };
    prev = here;
  }
  return out;
}

/** 公車路線切成「已經開過」和「接下來要走」兩段，站牌也分開 */
export function splitRoute(route: BusRoute, bus: [number, number]) {
  const line = route.shape && route.shape.length >= 2 ? route.shape : route.stops.map((s) => [s.lon, s.lat] as [number, number]);
  const k = line.length ? nearestIndex(line, bus) : 0;
  const stopPts = route.stops.map((s) => [s.lon, s.lat]);
  // 公車在哪兩站之間：離它最近的站，如果那站已經在車子後面，下一站才是「下一站」
  let next = stopPts.length ? nearestIndex(stopPts, bus) : 0;
  if (next < stopPts.length - 1 && line.length) {
    const stopOnLine = nearestIndex(line, stopPts[next]);
    if (stopOnLine < k) next += 1;
  }
  return { passed: line.slice(0, k + 1), ahead: [bus, ...line.slice(k + 1)], next };
}

export function MapView({ journey, from, to, live, liveOn, city, nearby, basemap, showStations, focus, onPick, onBoard, onMoveEnd, onBasemapError, onRoute }: Props) {
  const routeRef = useRef(onRoute);
  routeRef.current = onRoute;
  const container = useRef<HTMLDivElement>(null);
  const mapRef = useRef<MLMap | null>(null);
  const [ready, setReady] = useState(false);
  const [dark, setDark] = useState(!!darkQuery?.matches);
  const pickRef = useRef(onPick);
  pickRef.current = onPick;
  const boardRef = useRef(onBoard);
  boardRef.current = onBoard;
  const moveRef = useRef(onMoveEnd);
  moveRef.current = onMoveEnd;
  const baseErrRef = useRef(onBasemapError);
  baseErrRef.current = onBasemapError;
  const cityRef = useRef(city);
  cityRef.current = city;
  const stationsOn = useRef(showStations);
  stationsOn.current = showStations;
  const stationsAbort = useRef<AbortController | null>(null);
  const stationsTimer = useRef(0);
  const focusId = useRef<string | null>(null);
  const routeOwner = useRef(0); // 目前畫的公車路線屬於哪一個彈出框
  const networkCity = useRef<string | null>(null); // 已經畫好哪個縣市的路線（臺鐵、高鐵全台都有，捷運看縣市）
  const networkLoading = useRef(false);

  // 地圖畫面範圍內的車站（PostGIS 查詢）。移動地圖停下來 0.3 秒才查，避免一直打 API
  function loadStations() {
    const map = mapRef.current;
    clearTimeout(stationsTimer.current);
    if (!map) return;
    stationsTimer.current = window.setTimeout(async () => {
      const source = map.getSource('stations') as GeoJSONSource | undefined;
      const kinds = stationsOn.current ? stationKinds(map.getZoom()) : [];
      stationsAbort.current?.abort();
      if (!source) return;
      if (!kinds.length) {
        source.setData(EMPTY);
        return;
      }
      const controller = new AbortController();
      stationsAbort.current = controller;
      const b = map.getBounds();
      try {
        const res = await api.inView([b.getWest(), b.getSouth(), b.getEast(), b.getNorth()], kinds, controller.signal);
        if (controller.signal.aborted) return;
        source.setData({
          type: 'FeatureCollection',
          features: res.places.map((p) => ({
            type: 'Feature' as const,
            geometry: { type: 'Point' as const, coordinates: [p.lon, p.lat] },
            properties: { kind: p.kind, place: JSON.stringify(p) },
          })),
        });
      } catch {
        // 車站資料庫還沒建好或暫時連不上：地圖照常使用，只是沒有車站圖層
      }
    }, 300);
  }

  function clearRoute() {
    const map = mapRef.current;
    if (!map) return;
    (map.getSource('vroute') as GeoJSONSource | undefined)?.setData(EMPTY);
    (map.getSource('vroute-stops') as GeoJSONSource | undefined)?.setData(EMPTY);
  }

  /** 點公車：畫出這條路線，接下來要走的部分用路線色，已經開過的變淡；彈出框寫下一站和終點 */
  async function showBusRoute(p: Record<string, unknown>, at: [number, number], info: HTMLElement, token: number) {
    const routeId = String(p.route_id ?? '');
    const name = String(p.route ?? '');
    if (!routeId || !name) {
      info.textContent = '';
      return;
    }
    info.textContent = '正在讀取路線…';
    try {
      const route = await api.busRoute(cityRef.current, routeId, name, Number(p.direction) === 1 ? 1 : 0, String(p.plate ?? '') || undefined);
      const map = mapRef.current;
      if (!map || routeOwner.current !== token) return;
      if (!route.stops.length && !route.shape) {
        info.textContent = '找不到這條路線的站牌資料。';
        return;
      }
      const { passed, ahead, next } = splitRoute(route, at);
      (map.getSource('vroute') as GeoJSONSource).setData({
        type: 'FeatureCollection',
        features: [
          { type: 'Feature', geometry: { type: 'LineString', coordinates: passed }, properties: { part: 'passed', color: modeInfo('bus').color } },
          { type: 'Feature', geometry: { type: 'LineString', coordinates: ahead }, properties: { part: 'ahead', color: modeInfo('bus').color } },
        ].filter((f) => f.geometry.coordinates.length >= 2),
      });
      (map.getSource('vroute-stops') as GeoJSONSource).setData({
        type: 'FeatureCollection',
        features: route.stops.map((s, i) => ({
          type: 'Feature' as const,
          geometry: { type: 'Point' as const, coordinates: [s.lon, s.lat] },
          properties: { part: i >= next ? 'ahead' : 'passed', end: i === route.stops.length - 1 ? 1 : 0, name: s.name, color: modeInfo('bus').color },
        })),
      });
      const last = route.stops[route.stops.length - 1];
      const left = route.stops.length - next;
      // 每一站的時間：TDX 有這台車的預估到站就用（粗體）；沒有的話從前一站依距離推估（灰色）
      const times = busStopTimes(route, at, next);
      const list = el('ol', { class: 'pop-stops' });
      route.stops.forEach((s, i) => {
        const t = times[i];
        list.append(el('li', { class: i < next ? 'is-passed' : '' },
          el('time', t ? { class: t.guess ? 'pop-guess' : 'pop-eta', title: t.guess ? '依距離推估' : 'TDX 預估到站' } : {}, t ? t.text : ''),
          el('span', {}, s.name)));
      });
      const parts = [el('span', { class: 'pop-route-to' }, last ? `往 ${last.name}` : ''), list];
      if (left > 0) parts.push(el('span', { class: 'pop-route-left' }, `還有 ${left} 站到終點・粗體是 TDX 預估、灰色依距離推估`));
      info.replaceChildren(...parts);
      const target = list.children[Math.max(0, next - 1)] as HTMLElement | undefined;
      if (target) list.scrollTop = Math.max(0, target.offsetTop - 8);
    } catch (err) {
      if (routeOwner.current === token) info.textContent = `路線讀取失敗：${(err as Error).message}`;
    }
  }

  /** 點臺鐵、高鐵：畫出這班車的整條路線，彈出框列出每一站的時刻（誤點的話加上預估時間） */
  async function showTrainRoute(system: 'tra' | 'thsr', p: Record<string, unknown>, info: HTMLElement, token: number) {
    const no = String(p.no ?? '');
    if (!no) return;
    info.textContent = '正在讀取停靠站…';
    try {
      const run: TrainRun = await api.trainRun(system, no);
      const map = mapRef.current;
      if (!map || routeOwner.current !== token) return;
      const color = modeInfo(system).color;
      (map.getSource('vroute') as GeoJSONSource).setData({
        type: 'FeatureCollection',
        features: [
          { type: 'Feature', geometry: { type: 'LineString', coordinates: run.passed }, properties: { part: 'passed', color } },
          { type: 'Feature', geometry: { type: 'LineString', coordinates: run.ahead }, properties: { part: 'ahead', color } },
        ].filter((f) => f.geometry.coordinates.length >= 2),
      });
      (map.getSource('vroute-stops') as GeoJSONSource).setData({
        type: 'FeatureCollection',
        features: run.stops.map((s, i) => ({
          type: 'Feature' as const,
          geometry: { type: 'Point' as const, coordinates: [s.lon, s.lat] },
          properties: { part: s.passed ? 'passed' : 'ahead', end: i === run.stops.length - 1 ? 1 : 0, color, name: s.name },
        })),
      });
      const list = el('ol', { class: 'pop-stops' });
      let firstAhead: HTMLElement | null = null;
      for (const st of run.stops) {
        const planned = st.arr ?? st.dep ?? '';
        const li = el('li', { class: st.passed ? 'is-passed' : st.here ? 'is-here' : '' },
          el('time', {}, planned),
          st.est && st.est !== planned ? el('time', { class: 'pop-est' }, st.est) : null,
          el('span', {}, st.name));
        if (!st.passed && !firstAhead) firstAhead = li;
        list.append(li);
      }
      info.replaceChildren(el('span', { class: 'pop-route-to', style: `color:${color}` }, `往 ${run.to}`), list);
      const target = firstAhead as HTMLElement | null;
      if (target) list.scrollTop = Math.max(0, target.offsetTop - 36); // 清單捲到列車目前的位置（不用 scrollIntoView，免得把地圖捲走）
    } catch (err) {
      if (routeOwner.current === token) info.textContent = `停靠站讀取失敗：${(err as Error).message}`;
    }
  }

  async function showTrail(plate: string, note: HTMLElement) {
    note.textContent = '讀取中…';
    try {
      const res = await api.busTrail(plate);
      const map = mapRef.current;
      if (!map) return;
      if (res.points.length < 2) {
        note.textContent = '還沒有軌跡紀錄：公車圖層開著時，資料庫才會記錄位置。';
        return;
      }
      (map.getSource('trail') as GeoJSONSource).setData({
        type: 'FeatureCollection',
        features: [{ type: 'Feature', geometry: { type: 'LineString', coordinates: res.points.map((p) => [p.lon, p.lat]) }, properties: {} }],
      });
      note.textContent = `已畫出 ${res.points.length} 個 GPS 點（${fmtTime(res.points[0].time)} 起）。`;
    } catch (err) {
      note.textContent = (err as Error).message;
    }
  }

  /** 鐵路、捷運、輕軌路線：開了臺鐵、高鐵或捷運圖層才抓一次 */
  async function loadNetwork() {
    const map = mapRef.current;
    const want = cityRef.current;
    if (!map || networkLoading.current || networkCity.current === want) return;
    networkLoading.current = true;
    try {
      const fc = await api.lines(want);
      const lines = fc.features.filter((f) => f.geometry.type === 'LineString');
      (map.getSource('network') as GeoJSONSource | undefined)?.setData({ type: 'FeatureCollection', features: lines } as unknown as GeoJSONData);
      networkCity.current = want;
    } catch {
      // 還在下載或暫時失敗：下次即時資料更新時再試
    } finally {
      networkLoading.current = false;
    }
  }

  // ---------- 建立地圖（只做一次） ----------
  useEffect(() => {
    if (!container.current) return;
    // 底圖在地圖載入後才放上去（Google 地圖要先向後端拿網址）
    const style: StyleSpecification = { version: 8, sources: {}, layers: [] };
    const map = new maplibregl.Map({
      container: container.current,
      style,
      center: [121.5435, 25.0418],
      zoom: 12,
      maxBounds: [[115, 20], [125, 27.5]],
      attributionControl: { compact: true },
    });
    mapRef.current = map;
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');
    map.addControl(new maplibregl.GeolocateControl({ positionOptions: { enableHighAccuracy: true } }), 'top-right');

    // 車輛圖示用到哪一張才畫哪一張（顏色、方向、路線名稱都不一樣）
    map.on('styleimagemissing', (e: { id: string }) => {
      if (map.hasImage(e.id)) return;
      const spec = parseIconId(e.id);
      if (spec) {
        map.addImage(e.id, drawVehicleIcon(spec), { pixelRatio: ICON_RATIO });
        return;
      }
      const dot = parseDotId(e.id);
      if (dot) {
        map.addImage(e.id, drawDot(dot.color, dot.arrow), { pixelRatio: ICON_RATIO });
        return;
      }
      const kmh = parseSpeedId(e.id);
      if (kmh != null) map.addImage(e.id, drawSpeed(kmh), { pixelRatio: ICON_RATIO });
    });

    map.on('load', () => {
      // 鐵路、捷運路線（最下面）
      map.addSource('network', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'network', type: 'line', source: 'network', filter: ['in', ['get', 'system'], ['literal', []]],
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: {
          'line-color': ['match', ['get', 'system'], 'tra', modeInfo('tra').color, 'thsr', modeInfo('thsr').color,
            ['coalesce', ['get', 'color'], modeInfo('metro').color]],
          'line-width': ['interpolate', ['linear'], ['zoom'], 7, 1, 12, 2.5, 16, 4],
          'line-opacity': ['match', ['get', 'system'], 'metro', 0.7, 0.55],
        },
      });
      // 點公車、臺鐵、高鐵時的路線：已經開過的淡灰色、接下來要走的用運具顏色
      map.addSource('vroute', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'vroute-casing', type: 'line', source: 'vroute', filter: ['==', ['get', 'part'], 'ahead'],
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': '#FFFFFF', 'line-width': ['interpolate', ['linear'], ['zoom'], 10, 5, 16, 10] },
      });
      map.addLayer({
        id: 'vroute', type: 'line', source: 'vroute',
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: {
          'line-color': ['match', ['get', 'part'], 'ahead', ['coalesce', ['get', 'color'], modeInfo('bus').color], '#8A989E'],
          'line-width': ['interpolate', ['linear'], ['zoom'], 10, ['match', ['get', 'part'], 'ahead', 3, 2], 16, ['match', ['get', 'part'], 'ahead', 6, 3]],
          'line-opacity': ['match', ['get', 'part'], 'ahead', 0.95, 0.6],
        },
      });
      // 車站（在即時車輛下面）：轉乘站區是大的空心圈，其他是白底、外框是運具色的小圓點
      map.addSource('stations', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'stations', type: 'circle', source: 'stations',
        paint: {
          'circle-color': ['match', ['get', 'kind'], 'hub', 'rgba(28,42,50,0.07)', '#FFFFFF'],
          // MapLibre 規定 zoom 只能放在最外層的 interpolate，所以每個縮放等級各寫一次「哪種站多大」
          'circle-radius': ['interpolate', ['linear'], ['zoom'],
            10, ['match', ['get', 'kind'], 'hub', 6, 'bus', 2, 'bike', 2, 3],
            14, ['match', ['get', 'kind'], 'hub', 16, 'bus', 3, 'bike', 3, 5.5],
            17, ['match', ['get', 'kind'], 'hub', 30, 'bus', 6, 'bike', 6, 8]],
          'circle-stroke-color': ['match', ['get', 'kind'],
            'hub', HUB_COLOR, 'tra', modeInfo('tra').color, 'thsr', modeInfo('thsr').color,
            'metro', modeInfo('metro').color, 'lightrail', modeInfo('lightrail').color,
            'bus', modeInfo('bus').color, 'bike', modeInfo('bike').color, '#4C5D66'],
          'circle-stroke-width': ['match', ['get', 'kind'], 'hub', 2, 'bus', 1.5, 'bike', 1.5, 2.5],
        },
      });
      map.addSource('vroute-stops', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'vroute-stops', type: 'circle', source: 'vroute-stops',
        paint: {
          'circle-color': ['case', ['==', ['get', 'end'], 1], ['coalesce', ['get', 'color'], modeInfo('bus').color], '#FFFFFF'],
          'circle-radius': ['interpolate', ['linear'], ['zoom'], 7, 2, 11, 3, 16, 5.5],
          'circle-stroke-color': ['match', ['get', 'part'], 'ahead', ['coalesce', ['get', 'color'], modeInfo('bus').color], '#8A989E'],
          'circle-stroke-width': ['interpolate', ['linear'], ['zoom'], 11, 1.5, 16, 2.5],
        },
      });
      map.addSource('trail', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'trail', type: 'line', source: 'trail',
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': modeInfo('bus').color, 'line-width': 4, 'line-opacity': 0.75, 'line-dasharray': [1, 1.5] },
      });
      // 即時車輛：拉遠是小圓點，拉近換成車子形狀的圖示（高鐵、臺鐵、捷運、輕軌、公車各不同）
      for (const id of LIVE_IDS) {
        map.addSource(`live-${id}`, { type: 'geojson', data: EMPTY });
        const color = modeInfo(id).color;
        if (id === 'bike') {
          map.addLayer({
            id: 'live-bike', type: 'circle', source: 'live-bike', layout: { visibility: 'none' },
            paint: {
              'circle-color': ['case', ['==', ['get', 'rent'], 0], '#9AA7AD', color],
              'circle-radius': ['interpolate', ['linear'], ['zoom'], 8, 1.5, 13, 4, 16, 8],
              'circle-stroke-color': '#FFFFFF',
              'circle-stroke-width': ['interpolate', ['linear'], ['zoom'], 9, 0.5, 14, 1.5],
            },
          });
          continue;
        }
        const z = ICON_ZOOM[id];
        const small = id === 'bus' ? [9, 0.42, z, 0.85] : [7, 0.55, z, 1];
        map.addLayer({ // 拉遠時：小圓點，有方向的話是指向行進方向的水滴形箭頭
          id: `live-${id}-dot`, type: 'symbol', source: `live-${id}`, maxzoom: z,
          layout: {
            visibility: 'none',
            'icon-image': ['get', 'dot'],
            'icon-size': ['interpolate', ['linear'], ['zoom'], ...small],
            'icon-rotate': ['get', 'heading'],
            'icon-rotation-alignment': 'map',
            'icon-allow-overlap': true,
            'icon-ignore-placement': true,
          },
          paint: { 'icon-opacity': ['case', ['in', ['get', 'source'], ['literal', ['schedule', 'timetable']]], 0.6, 1] },
        });
        map.addLayer({
          id: `live-${id}`, type: 'symbol', source: `live-${id}`, minzoom: z,
          layout: {
            visibility: 'none',
            'icon-image': ['step', ['zoom'], ['get', 'icon'], LABEL_ZOOM[id], ['get', 'icon_full']],
            'icon-size': ['interpolate', ['linear'], ['zoom'], z, 0.72, z + 2.5, 1],
            'icon-allow-overlap': true,
            'icon-ignore-placement': true,
            'symbol-sort-key': ['case', ['in', ['get', 'source'], ['literal', ['schedule', 'timetable']]], 0, 1], // 有即時資料的畫在上面
          },
          paint: { 'icon-opacity': ['case', ['in', ['get', 'source'], ['literal', ['schedule', 'timetable']]], 0.62, 1] },
        });
        map.addLayer({ // 拉到看得到路線名稱時，圖示下方再加一個時速小標籤
          id: `live-${id}-speed`, type: 'symbol', source: `live-${id}`, minzoom: LABEL_ZOOM[id],
          filter: ['!=', ['get', 'spd'], ''],
          layout: {
            visibility: 'none',
            'icon-image': ['get', 'spd'],
            'icon-anchor': 'top',
            'icon-offset': [0, 15],
            'icon-allow-overlap': true,
            'icon-ignore-placement': true,
          },
          paint: { 'icon-opacity': ['case', ['in', ['get', 'source'], ['literal', ['schedule', 'timetable']]], 0.75, 1] },
        });
      }
      // 附近站點
      map.addSource('nearby', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'nearby', type: 'circle', source: 'nearby',
        paint: {
          'circle-color': '#FFFFFF', 'circle-radius': 6.5,
          'circle-stroke-color': ['get', 'color'], 'circle-stroke-width': 3,
        },
      });
      // 行程路線
      map.addSource('route', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'route-casing', type: 'line', source: 'route', filter: ['!=', ['get', 'mode'], 'walk'],
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': '#FFFFFF', 'line-width': ['interpolate', ['linear'], ['zoom'], 8, 5, 14, 11] },
      });
      map.addLayer({
        id: 'route-ride', type: 'line', source: 'route', filter: ['!=', ['get', 'mode'], 'walk'],
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': ['get', 'color'], 'line-width': ['interpolate', ['linear'], ['zoom'], 8, 3, 14, 7] },
      });
      map.addLayer({
        id: 'route-walk', type: 'line', source: 'route', filter: ['==', ['get', 'mode'], 'walk'],
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': '#4C5D66', 'line-width': 3.5, 'line-dasharray': [0.1, 2] },
      });
      map.addSource('route-points', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'route-points', type: 'circle', source: 'route-points',
        paint: {
          'circle-color': ['match', ['get', 'role'], 'destination', '#1C2A32', '#FFFFFF'],
          'circle-radius': ['match', ['get', 'role'], 'transfer', 5, 8],
          'circle-stroke-color': ['match', ['get', 'role'], 'transfer', ['get', 'color'], '#1C2A32'],
          'circle-stroke-width': ['match', ['get', 'role'], 'transfer', 3, 3.5],
        },
      });
      // 正在看的看板：外圈
      map.addSource('focus', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'focus', type: 'circle', source: 'focus',
        paint: { 'circle-color': 'rgba(0,0,0,0)', 'circle-radius': 16, 'circle-stroke-color': '#2F6FE0', 'circle-stroke-width': 3 },
      });
      setReady(true);
      loadStations();
    });

    const vehicleLayers = VEHICLE_LAYERS.flatMap((id) => [`live-${id}`, `live-${id}-dot`]);
    const clickable = [...vehicleLayers, 'live-bike', 'nearby', 'stations'];
    for (const layer of clickable) {
      map.on('mouseenter', layer, () => { map.getCanvas().style.cursor = 'pointer'; });
      map.on('mouseleave', layer, () => { map.getCanvas().style.cursor = ''; });
    }

    map.on('click', (e) => {
      const hits = map.queryRenderedFeatures(e.point, { layers: clickable.filter((l) => map.getLayer(l)) });
      const popup = new maplibregl.Popup({ maxWidth: '300px', offset: 12 });
      const close = () => popup.remove();
      // 車輛優先（比較小、會動），再來是站點；轉乘站區的大圈排最後，才點得到圈裡的車站
      const f = hits.find((h) => h.layer.id.startsWith('live-'))
        ?? hits.find((h) => h.layer.id === 'nearby')
        ?? hits.find((h) => h.layer.id === 'stations' && h.properties?.kind !== 'hub')
        ?? hits[0];
      if (f && (f.layer.id === 'nearby' || f.layer.id === 'stations')) {
        const props = f.properties as Record<string, string>;
        const place: Place = JSON.parse(props.place);
        popup.setDOMContent(stationPopup(place, props.detail || placeDetailText(place), boardRef.current, pickRef.current, close));
      } else if (f) {
        const id = f.layer.id.replace(/^live-/, '').replace(/-dot$/, '') as LiveId;
        const props = f.properties as Record<string, unknown>;
        if (id === 'bus') {
          const token = ++routeOwner.current;
          const info = el('p', { class: 'pop-route' });
          const coords = (f.geometry as unknown as { coordinates: [number, number] }).coordinates;
          const box = vehiclePopup(id, props, info);
          const sheetBtn = el('button', { type: 'button', class: 'pop-btn is-primary pop-wide' }, '看整條路線動態');
          sheetBtn.addEventListener('click', () => {
            routeRef.current({ kind: 'bus', route: String(props.route ?? ''), routeId: String(props.route_id ?? '') || undefined,
              city: cityRef.current, direction: Number(props.direction) === 1 ? 1 : 0 });
            close();
          });
          box.append(el('div', { class: 'pop-actions' }, sheetBtn));
          const plate = String(props.plate ?? '');
          if (plate) { // 資料庫記錄的 GPS 點：這台車剛剛實際開過哪裡
            const note = el('p', { class: 'pop-note' });
            const b = el('button', { type: 'button', class: 'pop-btn pop-wide' }, '畫出最近 30 分鐘的軌跡');
            b.addEventListener('click', () => showTrail(plate, note));
            box.append(el('div', { class: 'pop-actions' }, b), note);
          }
          popup.setDOMContent(box);
          popup.on('close', () => {
            if (routeOwner.current === token) clearRoute();
          });
          showBusRoute(props, coords, info, token);
        } else if (id === 'tra' || id === 'thsr') {
          const token = ++routeOwner.current;
          const info = el('div', { class: 'pop-route' });
          const box = vehiclePopup(id, props, info);
          const sheetBtn = el('button', { type: 'button', class: 'pop-btn is-primary pop-wide' }, '看完整時刻表');
          sheetBtn.addEventListener('click', () => {
            routeRef.current({ kind: 'train', system: id, no: String(props.no ?? '') });
            close();
          });
          box.append(el('div', { class: 'pop-actions' }, sheetBtn));
          popup.setDOMContent(box);
          popup.on('close', () => {
            if (routeOwner.current === token) clearRoute();
          });
          showTrainRoute(id, props, info, token);
        } else {
          popup.setDOMContent(vehiclePopup(id, props));
        }
      } else {
        const place: Place = {
          id: `pin:${e.lngLat.lat.toFixed(5)},${e.lngLat.lng.toFixed(5)}`, name: '地圖上的點', kind: 'pin',
          lat: e.lngLat.lat, lon: e.lngLat.lng,
        };
        popup.setDOMContent(el('div', { class: 'pop' }, el('h3', {}, '這個位置'), pickButtons(place, pickRef.current, close)));
      }
      popup.setLngLat(e.lngLat).addTo(map);
    });

    map.on('moveend', () => {
      const c = map.getCenter();
      moveRef.current({ lat: c.lat, lon: c.lng });
      loadStations();
    });

    const ro = new ResizeObserver(() => map.resize());
    ro.observe(container.current);
    const onScheme = (e: MediaQueryListEvent) => setDark(e.matches);
    darkQuery?.addEventListener('change', onScheme);
    return () => {
      ro.disconnect();
      darkQuery?.removeEventListener('change', onScheme);
      clearTimeout(stationsTimer.current);
      stationsAbort.current?.abort();
      map.remove();
      mapRef.current = null;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // ---------- 換底圖、深淺色 ----------
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !ready) return;
    let stale = false;
    (async () => {
      const info = BASEMAPS[basemap];
      try {
        const vector = info.vector ? await vectorStyle(dark ? info.vector.dark : info.vector.light) : null;
        const source = vector ? null : await baseSource(basemap);
        if (stale || !mapRef.current) return;
        const below = map.getStyle().layers?.find((l) => l.id !== 'base' && !l.id.startsWith(VEC))?.id; // 底圖放在最下面
        clearBase(map);
        if (vector) addVectorBase(map, vector, below);
        else if (source) {
          map.addSource('base', source);
          map.addLayer({ id: 'base', type: 'raster', source: 'base', paint: basePaint(basemap, dark) }, below);
        }
      } catch (err) {
        if (!stale) baseErrRef.current(`${info.label}不能用：${(err as Error).message}`);
        return;
      }
      map.setPaintProperty('route-casing', 'line-color', dark ? '#0E1A20' : '#FFFFFF');
    })();
    return () => {
      stale = true;
    };
  }, [basemap, dark, ready]);

  // ---------- 即時車輛 ----------
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !ready) return;
    for (const id of LIVE_IDS) {
      const on = liveOn.has(id);
      const layers = id === 'bike' ? ['live-bike'] : [`live-${id}`, `live-${id}-dot`, `live-${id}-speed`];
      for (const layer of layers) map.setLayoutProperty(layer, 'visibility', on ? 'visible' : 'none');
      const data = on && live[id].data ? withIcons(id, live[id].data!) : EMPTY;
      (map.getSource(`live-${id}`) as GeoJSONSource | undefined)?.setData(data as unknown as GeoJSONData);
    }
    if (![...liveOn].some((x) => x !== 'bike')) clearRoute();
    // 鐵路、捷運路線：跟著臺鐵、高鐵、捷運圖層開關
    const systems = (['tra', 'thsr', 'metro'] as const).filter((s) => liveOn.has(s));
    map.setFilter('network', ['in', ['get', 'system'], ['literal', systems]]);
    if (systems.length) loadNetwork();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [live, liveOn, ready]);

  // ---------- 車站圖層開關 ----------
  useEffect(() => {
    if (ready) loadStations();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [showStations, ready]);

  // ---------- 正在看的看板 ----------
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !ready) return;
    (map.getSource('focus') as GeoJSONSource).setData(focus ? {
      type: 'FeatureCollection',
      features: [{ type: 'Feature', geometry: { type: 'Point', coordinates: [focus.lon, focus.lat] }, properties: {} }],
    } : EMPTY);
    // 看板每分鐘會更新一次：同一站就不要一直把地圖拉回來
    if (focus && focus.id !== focusId.current) {
      map.easeTo({ center: [focus.lon, focus.lat], zoom: Math.max(map.getZoom(), focus.kind === 'hub' ? 15.5 : 15), duration: 600 });
    }
    focusId.current = focus?.id ?? null;
  }, [focus, ready]);

  // ---------- 附近站點 ----------
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !ready) return;
    const features = nearby.map((p) => ({
      type: 'Feature' as const,
      geometry: { type: 'Point' as const, coordinates: [p.lon, p.lat] },
      properties: {
        color: modeInfo(p.kind).color,
        detail: [p.operator || PLACE_KIND_LABEL[p.kind], p.lines?.join('、')].filter(Boolean).join('　'),
        place: JSON.stringify(p),
      },
    }));
    (map.getSource('nearby') as GeoJSONSource).setData({ type: 'FeatureCollection', features });
    if (nearby.length) {
      const lons = nearby.map((p) => p.lon);
      const lats = nearby.map((p) => p.lat);
      map.fitBounds([[Math.min(...lons), Math.min(...lats)], [Math.max(...lons), Math.max(...lats)]],
        { padding: 60, maxZoom: 16.5, duration: 600 });
    }
  }, [nearby, ready]);

  // ---------- 行程路線與起訖點 ----------
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !ready) return;
    const lines = (journey?.legs ?? []).filter((l) => l.geometry.length >= 2 && l.mode !== 'wait').map((l) => ({
      type: 'Feature' as const,
      geometry: { type: 'LineString' as const, coordinates: l.geometry },
      properties: { mode: l.mode === 'walk' || l.mode === 'station' ? 'walk' : 'ride', color: legColor(l) },
    }));
    const points: { lon: number; lat: number; role: string; color: string }[] = [];
    if (journey) {
      journey.legs.forEach((l, i) => {
        if (l.mode === 'walk' || l.mode === 'wait' || l.mode === 'station' || i === 0) return;
        if (l.from.lon != null && l.from.lat != null) points.push({ lon: l.from.lon, lat: l.from.lat, role: 'transfer', color: legColor(l) });
      });
    }
    if (from) points.push({ lon: from.lon, lat: from.lat, role: 'origin', color: '#1C2A32' });
    if (to) points.push({ lon: to.lon, lat: to.lat, role: 'destination', color: '#1C2A32' });
    (map.getSource('route') as GeoJSONSource).setData({ type: 'FeatureCollection', features: lines });
    (map.getSource('route-points') as GeoJSONSource).setData({
      type: 'FeatureCollection',
      features: points.map((p) => ({
        type: 'Feature' as const, geometry: { type: 'Point' as const, coordinates: [p.lon, p.lat] },
        properties: { role: p.role, color: p.color },
      })),
    });
    const coords: number[][] = [...lines.flatMap((f) => f.geometry.coordinates), ...points.map((p) => [p.lon, p.lat])];
    if (coords.length >= 2) {
      const lons = coords.map((c) => c[0]);
      const lats = coords.map((c) => c[1]);
      map.fitBounds([[Math.min(...lons), Math.min(...lats)], [Math.max(...lons), Math.max(...lats)]],
        { padding: { top: 60, bottom: 60, left: 50, right: 50 }, maxZoom: 15.5, duration: 700 });
    } else if (coords.length === 1) {
      map.flyTo({ center: coords[0] as [number, number], zoom: Math.max(map.getZoom(), 14), duration: 700 });
    }
  }, [journey, from, to, ready]);

  return <div ref={container} className="map" role="region" aria-label="地圖" />;
}
