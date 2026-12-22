// 向自己的後端（/api/...）要資料。金鑰只在後端，不會出現在這裡。
import type { Board, BusRoute, BusTimetable, RouteRef, TrainRun, SearchOptions, FeatureCollection, JourneyLive, JourneyResponse, Leg, LiveId, Place, SearchQuery } from './types';

/** 後端還在向 TDX 下載資料（第一次啟動、免費方案排隊），等一下再來 */
export class StillLoading extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'StillLoading';
  }
}

async function getJSON<T>(url: string, timeoutMs = 45000, outer?: AbortSignal, init?: RequestInit): Promise<T> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(new DOMException('timeout', 'TimeoutError')), timeoutMs);
  const onAbort = () => controller.abort(outer?.reason);
  outer?.addEventListener('abort', onAbort);
  try {
    let res: Response;
    try {
      res = await fetch(url, { ...init, signal: controller.signal });
    } catch (err) {
      if (outer?.aborted) throw err;
      if ((err as Error).name === 'AbortError' || (err as Error).name === 'TimeoutError') {
        throw new Error('等太久沒有回應，請再試一次');
      }
      throw new Error(navigator.onLine ? '連不上伺服器，請確認後端有在執行' : '目前沒有網路');
    }
    const body = await res.json().catch(() => ({}));
    if (res.status === 503 && body?.detail?.loading) throw new StillLoading(body.detail.message);
    if (!res.ok) {
      const detail = typeof body?.detail === 'string' ? body.detail : '';
      throw new Error(detail || `伺服器回應錯誤（${res.status}）`);
    }
    return body as T;
  } finally {
    clearTimeout(timer);
    outer?.removeEventListener('abort', onAbort);
  }
}

const q = (params: Record<string, string | number | boolean | undefined>) =>
  new URLSearchParams(
    Object.entries(params)
      .filter(([, v]) => v !== undefined && v !== '')
      .map(([k, v]) => [k, String(v)]),
  ).toString();

/** TDX 旅運規劃的運具代碼：3 高鐵、4 臺鐵、5 公車、6 捷運、7 輕軌、8 渡輪、9 纜車 */
export const ALL_MODES = [3, 4, 6, 7, 5, 8, 9];
export const DEFAULT_OPTIONS: SearchOptions = { modes: ALL_MODES, bike: false, minTransfer: 0 };

export const api = {
  searchPlaces(text: string, geocode: boolean, signal?: AbortSignal) {
    return getJSON<{ places: Place[]; source: string | null }>(
      `/api/places/search?${q({ q: text, geocode, limit: 8 })}`, geocode ? 30000 : 25000, signal,
    );
  },

  nearby(lat: number, lon: number, radius = 600) {
    return getJSON<{ places: Place[]; source: string }>(`/api/places/nearby?${q({ lat, lon, radius, limit: 40 })}`);
  },

  /** page：「更早」「更晚」按鈕用，指定時間和是出發還是抵達 */
  journeys(query: SearchQuery, page?: { when: string; arriveBy: boolean }) {
    const when = page?.when ?? (query.timeMode === 'now' ? undefined : query.when);
    const arriveBy = page ? page.arriveBy : query.timeMode === 'arrive';
    const o = query.options;
    return getJSON<JourneyResponse>(
      `/api/journeys?${q({
        from_lat: query.from.lat, from_lon: query.from.lon,
        to_lat: query.to.lat, to_lon: query.to.lon,
        when, arrive_by: arriveBy || undefined, count: page ? 6 : 10,
        modes: o && o.modes.length < ALL_MODES.length ? o.modes.join(',') : undefined,
        bike: o?.bike || undefined, min_transfer: o?.minTransfer || undefined,
      })}`,
      90000,
    );
  },

  /** 行程每一段的詳細路線（公車路線線型、沿著鐵路），打開行程時才查；補不到的段落是 null */
  legShapes(legs: Leg[], signal?: AbortSignal) {
    const body = JSON.stringify({ legs: legs.map((l) => ({ mode: l.mode, line: l.line, geometry: l.geometry })) });
    return getJSON<{ geometry: ([number, number][] | null)[] }>('/api/journeys/shape', 90000, signal, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body,
    });
  },

  /** 鐵路、捷運、輕軌的路線（地圖上畫在車輛下面） */
  lines(city: string) {
    return getJSON<FeatureCollection>(`/api/lines?${q({ city })}`, 90000);
  },

  /** 點公車：這條路線的線型和沿途站牌 */
  busRoute(city: string, routeId: string, route: string, direction: number, plate?: string) {
    return getJSON<BusRoute>(`/api/bus/route?${q({ city, route_id: routeId, route, direction, plate })}`, 30000);
  },

  /** 公車路線動態：兩個方向每一站還有幾分鐘、車子在哪 */
  busTimetable(t: Extract<RouteRef, { kind: 'bus' }>, signal?: AbortSignal) {
    return getJSON<BusTimetable>(`/api/bus/timetable?${q({ route: t.route, route_id: t.routeId, city: t.city, lat: t.lat, lon: t.lon })}`, 30000, signal);
  },

  /** 點臺鐵、高鐵列車：停靠站和路線 */
  trainRun(system: 'tra' | 'thsr', no: string) {
    return getJSON<TrainRun>(`/api/rail/train?${q({ system, no })}`, 30000);
  },

  googleBasemap(type: 'roadmap' | 'satellite') {
    return getJSON<{ tiles: string; tile_size: number; attribution: string }>(`/api/basemap/google?${q({ type })}`, 20000);
  },

  live(id: LiveId, city: string) {
    const url = {
      bus: `/api/bus?city=${city}`,
      bike: `/api/bike?city=${city}`,
      metro: `/api/metro/positions?city=${city}`,
      tra: '/api/rail/positions?system=tra',
      thsr: '/api/rail/positions?system=thsr',
    }[id];
    return getJSON<FeatureCollection>(url);
  },

  status() {
    return getJSON<Record<string, unknown>>('/api/status', 10000);
  },

  /** 地圖畫面範圍內的車站（PostGIS） */
  inView(bounds: [number, number, number, number], kinds: string[], signal?: AbortSignal) {
    const [west, south, east, north] = bounds.map((v) => v.toFixed(5));
    return getJSON<{ places: Place[]; source: string; truncated: boolean }>(
      `/api/places/in-view?${q({ west, south, east, north, kinds: kinds.join(',') })}`, 20000, signal,
    );
  },

  board(id: string, signal?: AbortSignal) {
    return getJSON<Board>(`/api/board?${q({ id })}`, 40000, signal);
  },

  /** 行程每一段的即時資訊；路線形狀用不到，不送 */
  legsLive(legs: Leg[], signal?: AbortSignal) {
    const body = JSON.stringify({ legs: legs.map(({ geometry: _g, ...rest }) => rest) });
    return getJSON<JourneyLive>('/api/journeys/live', 40000, signal, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body,
    });
  },

  busTrail(plate: string, minutes = 30) {
    return getJSON<{ plate: string; points: { lon: number; lat: number; time: string }[] }>(
      `/api/bus/trail?${q({ plate, minutes })}`, 15000,
    );
  },
};
