// 前後端共用的資料格式（對應後端 backend/app/maas.py、places.py 的輸出）

export type Mode =
  | 'walk' | 'wait' | 'station' | 'bike' | 'bus' | 'metro' | 'lightrail'
  | 'tra' | 'thsr' | 'ferry' | 'cable' | 'transit';

/** 地點：車站、站點、地址、地標，或地圖上點的位置 */
export interface Place {
  id: string;
  name: string;
  kind: string; // tra / thsr / metro / lightrail / bike / bus / hub / place / here / pin
  operator?: string;
  lines?: string[];
  city?: string;
  lat: number;
  lon: number;
  distance?: number;
  hub_id?: string; // 屬於哪個轉乘站區
}

export interface LegEnd {
  name: string;
  lat: number | null;
  lon: number | null;
  time: string | null;
}

/** 行程中的一段：走路、等車，或搭一班車 */
export interface Leg {
  mode: Mode;
  line: string;
  name: string;
  headsign: string;
  operator: string;
  color: string | null;
  from: LegEnd;
  to: LegEnd;
  duration: number | null; // 秒
  distance: number | null; // 公尺
  stops: number | null;
  fare: number | null;
  geometry: [number, number][]; // [經度, 緯度]
  train_no?: string | null;
  realtime?: { delay: number; station_id: string; status: number };
  via?: { name: string; time: string | null }[]; // 沿途停靠站（不含上下車站）
  fare_source?: 'db'; // 票價是用資料庫的票價表補上的
}

/** 行程某一段的即時資訊（POST /api/journeys/live） */
export interface LegLive {
  text: string;
  state: LiveTone;
  detail?: string;
  board_id?: string;
  fares?: { label: string; price: number }[]; // 這一段的各種票價（資料庫票價表）
}

/** 營運通阻：臺鐵、高鐵、捷運的異常通知 */
export interface Alert {
  id: string;
  operator: string;
  title: string;
  description: string | null;
  level: 'stop' | 'warn';
  start: string | null;
  end: string | null;
  url: string | null;
}

export interface JourneyLive {
  legs: (LegLive | null)[];
  alerts: Alert[];
  generated: string;
}

export type LiveTone = 'ok' | 'late' | 'soon' | 'none' | 'info';

export interface Journey {
  id: string;
  rank: number;
  depart: string | null;
  arrive: string | null;
  duration: number | null;
  transfers: number;
  walk_m: number;
  fare: number | null;
  fare_partial: boolean;
  modes: Mode[];
  legs: Leg[];
  labels?: string[]; // 我們自己組的多運具方案，例如「騎 YouBike到公館」；Google 的方案是「Google」
  source?: 'tdx' | 'google';
}

export interface JourneyResponse {
  journeys: Journey[];
  query: Record<string, string>;
  warnings: string[];
  generated: string;
}

export type TimeMode = 'now' | 'depart' | 'arrive';

/** 查詢選項（像 DB Navigator 的「選項」）：搭哪些運具、頭尾段騎 YouBike、轉乘至少留幾分鐘 */
export interface SearchOptions {
  modes: number[];
  bike: boolean;
  minTransfer: number;
}

export interface SearchQuery {
  from: Place;
  to: Place;
  timeMode: TimeMode;
  when: string; // datetime-local 的格式，例如 2026-12-05T08:30
  options?: SearchOptions;
}

export interface SavedTrip {
  id: string;
  savedAt: string;
  from: Place;
  to: Place;
  journey: Journey;
}

export interface Favorite {
  key: string; // home、school 或自訂
  label: string;
  place: Place | null;
}

export interface GeoFeature {
  type: 'Feature';
  geometry: { type: 'Point' | 'LineString'; coordinates: number[] | number[][] };
  properties: Record<string, unknown>;
}

export interface FeatureCollection {
  type: 'FeatureCollection';
  features: GeoFeature[];
  systems?: Record<string, unknown>;
  loading?: string[];
  warnings?: string[];
  generated?: string;
}

export type LiveId = 'bus' | 'metro' | 'tra' | 'thsr' | 'bike';

export interface LiveState {
  data: FeatureCollection | null;
  updated: Date | null;
  error: string | null;
  loading: string | null;
}

// ---------- 站點即時看板（GET /api/board） ----------

export interface BoardRow {
  line: string;
  color?: string | null;
  headsign?: string;
  time?: string; // 預定時間 HH:MM
  minutes?: number | null; // 還有幾分鐘
  more?: number[]; // 之後幾班的分鐘數
  status?: string;
  state?: LiveTone;
  note?: string;
  walk?: number | null; // 從站區中心走過去的秒數
  place_id?: string; // 點這一列可以打開的看板
  first?: string; // 今天的首班車 HH:MM（捷運）
  last?: string; // 今天的末班車 HH:MM（捷運）
  from_kind?: string | null; // 轉乘路徑：從哪種車站
  to_kind?: string | null; // 轉乘路徑：到哪種車站
}

export interface MetroExit {
  id: string;
  name: string;
  description: string | null;
  elevator: boolean;
  escalator: boolean;
  lat?: number;
  lon?: number;
}

export interface BikeStats {
  rent: number | null;
  return: number | null;
  ebikes: number | null;
  capacity: number | null;
  status: string | null;
  updated: string | null;
}

export interface BoardGroup {
  kind: string; // tra / thsr / metro / bus / bike / bus-list
  title?: string | null;
  place_id?: string;
  walk?: number | null;
  lines?: string[];
  rows?: BoardRow[];
  stats?: BikeStats;
  history?: [string, number][];
  exits?: MetroExit[];
  note?: string;
  empty?: string | null;
}

export interface Board {
  place: Place;
  hub: { id: string; name: string } | null;
  groups: BoardGroup[];
  alerts: Alert[];
  generated: string;
}

/** 要打開的看板：至少要有代碼，名稱、種類可以先顯示 */
export interface BoardRef {
  id: string;
  name?: string;
  kind?: string;
}

/** 點公車時畫的路線（GET /api/bus/route） */
export interface BusRoute {
  route_id: string;
  route: string;
  direction: number;
  stops: { id?: string | null; name: string; lon: number; lat: number; sequence: number; eta?: number | null }[];
  shape: [number, number][] | null;
  source: string;
}

/** 點臺鐵、高鐵列車時的停靠站與路線（GET /api/rail/train） */
export interface TrainRun {
  system: 'tra' | 'thsr';
  no: string;
  type: string;
  from: string;
  to: string;
  delay: number | null;
  state: string;
  stops: { id: string; name: string; lon: number; lat: number; arr: string | null; dep: string | null; est: string | null; passed: boolean; here: boolean }[];
  passed: [number, number][];
  ahead: [number, number][];
}

/** 打開「路線動態」：公車整條路線，或臺鐵、高鐵一班車的時刻表 */
export type RouteRef =
  | { kind: 'bus'; route: string; routeId?: string; city?: string; direction?: number; lat?: number; lon?: number; board?: string; alight?: string }
  | { kind: 'train'; system: 'tra' | 'thsr'; no: string; board?: string; alight?: string };

/** GET /api/bus/timetable */
export interface BusTimetable {
  route: string;
  route_id: string;
  city: string;
  directions: {
    direction: number;
    headsign: string;
    from: string;
    first?: string;
    last?: string;
    bus_count: number;
    stops: { id: string; name: string; sequence: number | null; text: string; state: LiveTone; minutes: number | null; buses: string[] }[];
  }[];
  generated: string;
  note?: string;
}
