// 地圖（MapLibre GL）：底圖、車站、行程路線、即時車輛、附近站點。點地圖可以設定出發地或目的地，點車站可以看即時看板。
import { useEffect, useRef, useState } from 'react';
import maplibregl from 'maplibre-gl';
import type { GeoJSONSource, Map as MLMap, StyleSpecification } from 'maplibre-gl';
import { api } from '../api';
import { HUB_COLOR, legColor, modeInfo, PLACE_KIND_LABEL } from '../lib/modes';
import { fmtTime } from '../lib/format';
import type { BoardRef, Journey, LiveId, LiveState, Place } from '../types';

export type Basemap = 'gray' | 'color' | 'photo' | 'osm';

export const BASEMAPS: Record<Basemap, { label: string; tiles: string; maxzoom: number; attribution: string }> = {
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
};

const TDX_CREDIT = '資料介接「交通部 TDX 平臺」';
export const LIVE_IDS: LiveId[] = ['bus', 'metro', 'tra', 'thsr', 'bike'];
const EMPTY = { type: 'FeatureCollection' as const, features: [] };
type GeoJSONData = Parameters<GeoJSONSource['setData']>[0];

interface Props {
  journey: Journey | null;
  from: Place | null;
  to: Place | null;
  live: Record<LiveId, LiveState>;
  liveOn: Set<LiveId>;
  nearby: Place[];
  basemap: Basemap;
  showStations: boolean;
  focus: Place | null; // 正在看哪一站的看板：地圖移過去並標出來
  onPick: (role: 'from' | 'to', place: Place) => void;
  onBoard: (ref: BoardRef) => void;
  onMoveEnd: (center: { lat: number; lon: number }) => void;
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
  if (basemap === 'photo') return { 'raster-brightness-min': 0, 'raster-brightness-max': 0.75, 'raster-saturation': -0.2, 'raster-contrast': 0 };
  // 深色模式：把淺色底圖的亮度反過來（最亮變最暗）
  return { 'raster-brightness-min': 0.92, 'raster-brightness-max': 0.1, 'raster-saturation': -0.75, 'raster-contrast': 0.05 };
}

function baseSource(basemap: Basemap) {
  const b = BASEMAPS[basemap];
  return { type: 'raster' as const, tiles: [b.tiles], tileSize: 256, maxzoom: b.maxzoom, attribution: `${b.attribution}｜${TDX_CREDIT}` };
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

function vehiclePopup(id: LiveId, p: Record<string, unknown>, onTrail?: (plate: string, note: HTMLElement) => void): HTMLElement {
  const s = (k: string) => (p[k] == null || p[k] === '' ? '' : String(p[k]));
  const rows: [string, string][] = [];
  let title = '';
  let kind = modeInfo(id).label;
  if (id === 'bus') {
    title = `${s('route')} 路`;
    rows.push(['車牌', s('plate')], ['時速', s('speed') ? `${s('speed')} 公里` : ''], ['GPS 時間', fmtTime(s('time'))]);
  } else if (id === 'bike') {
    title = s('name');
    kind = 'YouBike 站';
    rows.push(['可借', s('rent')], ['可還', s('return')], ['電輔車', s('ebikes')]);
  } else if (id === 'metro') {
    title = `${s('line_name')} 往 ${s('headsign')}`;
    kind = s('operator_name');
    rows.push(['位置', s('at') ? `停靠 ${s('at')}` : `${s('prev')} → ${s('next')}`],
      ['資料', s('source') === 'live' ? '到站看板校正' : '依班距推估']);
  } else {
    title = `${s('type')} ${s('no')} 次`;
    rows.push(['行駛', `${s('from')} → ${s('to')}`],
      ['位置', s('at') ? `停靠 ${s('at')}` : `${s('prev')} → ${s('next')}`],
      ['誤點', p.delay == null ? '沒有即時資料' : Number(p.delay) > 0 ? `${s('delay')} 分` : '準點']);
  }
  const dl = el('dl');
  for (const [k, v] of rows) if (v) dl.append(el('dt', {}, k), el('dd', {}, v));
  const box = el('div', { class: 'pop' }, el('p', { class: 'pop-kind' }, kind), el('h3', {}, title), dl);
  if (id === 'bus' && onTrail && s('plate')) {
    const note = el('p', { class: 'pop-note' });
    const b = el('button', { type: 'button', class: 'pop-btn pop-wide' }, '畫出最近 30 分鐘的軌跡');
    b.addEventListener('click', () => onTrail(s('plate'), note));
    box.append(el('div', { class: 'pop-actions' }, b), note);
  }
  return box;
}

export function MapView({ journey, from, to, live, liveOn, nearby, basemap, showStations, focus, onPick, onBoard, onMoveEnd }: Props) {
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
  const stationsOn = useRef(showStations);
  stationsOn.current = showStations;
  const stationsAbort = useRef<AbortController | null>(null);
  const stationsTimer = useRef(0);
  const focusId = useRef<string | null>(null);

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

  // ---------- 建立地圖（只做一次） ----------
  useEffect(() => {
    if (!container.current) return;
    const style: StyleSpecification = {
      version: 8,
      sources: { base: baseSource(basemap) },
      layers: [{ id: 'base', type: 'raster', source: 'base', paint: basePaint(basemap, dark) }],
    };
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

    map.on('load', () => {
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
      map.addSource('trail', { type: 'geojson', data: EMPTY });
      map.addLayer({
        id: 'trail', type: 'line', source: 'trail',
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': modeInfo('bus').color, 'line-width': 4, 'line-opacity': 0.75, 'line-dasharray': [1, 1.5] },
      });
      // 即時車輛：每種一個圖層
      for (const id of LIVE_IDS) {
        map.addSource(`live-${id}`, { type: 'geojson', data: EMPTY });
        const color = modeInfo(id).color;
        map.addLayer({
          id: `live-${id}`,
          type: 'circle',
          source: `live-${id}`,
          layout: { visibility: 'none' },
          paint: {
            'circle-color': id === 'bike'
              ? ['case', ['==', ['get', 'rent'], 0], '#9AA7AD', color]
              : ['coalesce', ['get', 'color'], color],
            'circle-radius': ['interpolate', ['linear'], ['zoom'], 8, id === 'bike' ? 1.5 : 2.5, 13, id === 'bike' ? 4 : 5.5, 16, 8],
            'circle-stroke-color': '#FFFFFF',
            'circle-stroke-width': ['interpolate', ['linear'], ['zoom'], 9, 0.5, 14, 1.5],
            'circle-opacity': ['case', ['==', ['get', 'source'], 'schedule'], 0.7, 1],
          },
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

    const clickable = [...LIVE_IDS.map((id) => `live-${id}`), 'nearby', 'stations'];
    for (const layer of clickable) {
      map.on('mouseenter', layer, () => { map.getCanvas().style.cursor = 'pointer'; });
      map.on('mouseleave', layer, () => { map.getCanvas().style.cursor = ''; });
    }

    map.on('click', (e) => {
      const hits = map.queryRenderedFeatures(e.point, { layers: clickable.filter((l) => map.getLayer(l)) });
      const popup = new maplibregl.Popup({ maxWidth: '280px', offset: 10 });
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
        popup.setDOMContent(vehiclePopup(f.layer.id.replace('live-', '') as LiveId, f.properties as Record<string, unknown>, showTrail));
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
    const before = map.getStyle().layers?.find((l) => l.id !== 'base')?.id;
    if (map.getLayer('base')) map.removeLayer('base');
    if (map.getSource('base')) map.removeSource('base');
    map.addSource('base', baseSource(basemap));
    map.addLayer({ id: 'base', type: 'raster', source: 'base', paint: basePaint(basemap, dark) }, before);
    map.setPaintProperty('route-casing', 'line-color', dark ? '#0E1A20' : '#FFFFFF');
  }, [basemap, dark, ready]);

  // ---------- 即時車輛 ----------
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !ready) return;
    for (const id of LIVE_IDS) {
      const on = liveOn.has(id);
      map.setLayoutProperty(`live-${id}`, 'visibility', on ? 'visible' : 'none');
      const data = on && live[id].data ? live[id].data : EMPTY;
      (map.getSource(`live-${id}`) as GeoJSONSource | undefined)?.setData(data as unknown as GeoJSONData);
    }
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
      properties: { mode: l.mode === 'walk' ? 'walk' : 'ride', color: legColor(l) },
    }));
    const points: { lon: number; lat: number; role: string; color: string }[] = [];
    if (journey) {
      journey.legs.forEach((l, i) => {
        if (l.mode === 'walk' || l.mode === 'wait' || i === 0) return;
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
