// 地圖分頁：即時車輛圖層、縣市、附近站點、底圖
import { BASEMAPS, LIVE_IDS } from './MapView';
import type { Basemap } from './MapView';
import { placeDetail, placeGlyph } from './PlaceInput';
import { HUB_COLOR, modeInfo } from '../lib/modes';
import { isVehicleMode, VehicleGlyph } from './VehicleGlyph';
import type { BoardRef, LiveId, LiveState, Place } from '../types';

export const CITIES: [string, string, number, number][] = [
  ['Taipei', '臺北市', 25.0418, 121.5435], ['NewTaipei', '新北市', 25.012, 121.465],
  ['Keelung', '基隆市', 25.1283, 121.7419], ['Taoyuan', '桃園市', 24.9937, 121.301],
  ['Hsinchu', '新竹市', 24.8039, 120.9647], ['HsinchuCounty', '新竹縣', 24.8387, 121.0177],
  ['MiaoliCounty', '苗栗縣', 24.5602, 120.8214], ['Taichung', '臺中市', 24.1477, 120.6736],
  ['ChanghuaCounty', '彰化縣', 24.0518, 120.5161], ['NantouCounty', '南投縣', 23.9609, 120.9719],
  ['YunlinCounty', '雲林縣', 23.7092, 120.4313], ['Chiayi', '嘉義市', 23.4801, 120.4491],
  ['ChiayiCounty', '嘉義縣', 23.4518, 120.2555], ['Tainan', '臺南市', 22.9997, 120.227],
  ['Kaohsiung', '高雄市', 22.6273, 120.3014], ['PingtungCounty', '屏東縣', 22.5519, 120.5487],
  ['YilanCounty', '宜蘭縣', 24.7021, 121.7378], ['HualienCounty', '花蓮縣', 23.9872, 121.6015],
  ['TaitungCounty', '臺東縣', 22.7583, 121.1444], ['PenghuCounty', '澎湖縣', 23.5711, 119.5793],
  ['KinmenCounty', '金門縣', 24.4493, 118.3767], ['LienchiangCounty', '連江縣', 26.1602, 119.9517],
];

/** 離座標最近的縣市（用縣市中心點粗估） */
export function nearestCity(lat: number, lon: number): string {
  let best = CITIES[0][0];
  let bestD = Infinity;
  for (const [code, , clat, clon] of CITIES) {
    const d = (clat - lat) ** 2 + ((clon - lon) * Math.cos((lat * Math.PI) / 180)) ** 2;
    if (d < bestD) [best, bestD] = [code, d];
  }
  return best;
}

const UNIT: Record<LiveId, string> = { bus: '輛', metro: '列', tra: '列', thsr: '列', bike: '站' };

interface Props {
  liveOn: Set<LiveId>;
  toggle: (id: LiveId) => void;
  live: Record<LiveId, LiveState>;
  city: string;
  setCity: (c: string) => void;
  basemap: Basemap;
  setBasemap: (b: Basemap) => void;
  googleOk: boolean; // .env 有沒有填 Google 地圖金鑰
  nearby: Place[];
  nearbyStatus: string;
  onFindNearby: () => void;
  onPick: (role: 'from' | 'to', place: Place) => void;
  onBoard: (ref: BoardRef) => void;
  usage: string;
  showStations: boolean;
  toggleStations: () => void;
  dbNote: string;
}

const BOARD_KINDS = new Set(['tra', 'thsr', 'metro', 'lightrail', 'bus', 'bike', 'hub']);

function statusText(id: LiveId, s: LiveState): { text: string; cls: string } {
  const label = modeInfo(id).label;
  if (s.error && s.updated) return { text: `${label}：更新失敗（${s.error}）`, cls: 'is-error' };
  if (s.error) return { text: `${label}：${s.error}`, cls: 'is-error' };
  if (!s.updated) return { text: `${label}：${s.loading ?? '載入中'}`, cls: 'is-loading' };
  const n = s.data?.features.length ?? 0;
  const time = s.updated.toLocaleTimeString('zh-TW', { hour: '2-digit', minute: '2-digit', hour12: false });
  if (id === 'metro' && n === 0 && !Object.keys(s.data?.systems ?? {}).length) {
    return { text: `${label}：這個縣市沒有捷運、輕軌`, cls: '' };
  }
  return { text: `${label}：${n} ${UNIT[id]}，${time} 更新${s.loading ? `（${s.loading}）` : ''}`, cls: '' };
}

export function LivePanel(p: Props) {
  return (
    <section className="live" aria-labelledby="live-title">
      <h2 id="live-title" className="panel-title">即時動態</h2>
      <div className="live-modes" role="group" aria-label="顯示的交通工具">
        {LIVE_IDS.map((id) => {
          const info = modeInfo(id);
          const on = p.liveOn.has(id);
          return (
            <button key={id} type="button" className="live-chip" aria-pressed={on} onClick={() => p.toggle(id)}
              style={{ ['--c' as string]: info.color, ['--ci' as string]: info.ink }}>
              {isVehicleMode(id)
                ? <span className="veh-chip" aria-hidden="true"><VehicleGlyph kind={id} ink={on ? info.ink : info.color} bg={on ? info.color : 'var(--panel)'} height={11} /></span>
                : <span className="kind-chip" aria-hidden="true">{info.glyph}</span>}
              <span>{id === 'bike' ? 'YouBike' : info.label}</span>
            </button>
          );
        })}
        <button type="button" className="live-chip" aria-pressed={p.showStations} onClick={p.toggleStations}
          style={{ ['--c' as string]: HUB_COLOR, ['--ci' as string]: '#FFFFFF' }}>
          <span className="kind-chip" aria-hidden="true">站</span>
          <span>車站</span>
        </button>
      </div>
      {p.showStations && <p className="fineprint live-hint">點地圖上的車站可以看即時看板；拉近地圖會出現公車站牌和 YouBike 站。</p>}

      <div className="live-row">
        <label className="field">
          <span>縣市（公車、YouBike、捷運）</span>
          <select value={p.city} onChange={(e) => p.setCity(e.target.value)}>
            {CITIES.map(([code, name]) => <option key={code} value={code}>{name}</option>)}
          </select>
        </label>
        <label className="field">
          <span>底圖</span>
          <select value={p.basemap} onChange={(e) => p.setBasemap(e.target.value as Basemap)}>
            {(Object.keys(BASEMAPS) as Basemap[]).map((b) => {
              const needsKey = !!BASEMAPS[b].google && !p.googleOk;
              return <option key={b} value={b} disabled={needsKey}>{BASEMAPS[b].label}{needsKey ? '（未設定金鑰）' : ''}</option>;
            })}
          </select>
        </label>
      </div>

      <ul className="status" aria-live="polite">
        {LIVE_IDS.filter((id) => p.liveOn.has(id)).map((id) => {
          const s = statusText(id, p.live[id]);
          return <li key={id} className={s.cls} style={{ ['--c' as string]: modeInfo(id).color }}>{s.text}</li>;
        })}
        {p.dbNote && <li className="is-loading" style={{ ['--c' as string]: HUB_COLOR }}>{p.dbNote}</li>}
        {p.usage && <li className="is-usage">{p.usage}</li>}
      </ul>
      <p className="fineprint">
        {'拉遠時車輛是指向行進方向的小箭頭，拉近會變成車子的樣子，再拉近會標出路線或車次和時速。點一下公車，會畫出它接下來要走的路線和站牌。'
          + '公車是 GPS 即時位置；臺鐵、捷運沒有公開的 GPS，是用即時動態（列車在哪一站、誤點幾分）沿著軌道推算；'
          + '高鐵沒有即時資料，依時刻表推估。列車的時速是用時刻表和加減速曲線算的。顏色比較淡的車代表沒有即時資料校正。'}
      </p>

      <div className="nearby">
        <div className="nearby-head">
          <h3>附近站點</h3>
          <button type="button" className="btn-secondary" onClick={p.onFindNearby}>
            <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="3" /><path d="M8 1v3M8 12v3M1 8h3M12 8h3" /></svg>
            找地圖中心附近
          </button>
        </div>
        {p.nearbyStatus && <p className="muted" role="status">{p.nearbyStatus}</p>}
        {p.nearby.length > 0 && (
          <ul className="nearby-list">
            {p.nearby.slice(0, 12).map((place) => {
              const g = placeGlyph(place.kind);
              return (
                <li key={place.id}>
                  <span className="kind-chip" style={{ background: g.color, color: g.ink }} aria-hidden="true">{g.glyph}</span>
                  <span className="suggest-text">
                    <span className="suggest-name">{place.name}</span>
                    <span className="suggest-sub">{placeDetail(place)}</span>
                  </span>
                  <span className="nearby-actions">
                    {BOARD_KINDS.has(place.kind) && (
                      <button type="button" className="link-btn" onClick={() => p.onBoard({ id: place.id, name: place.name, kind: place.kind })}>看板</button>
                    )}
                    <button type="button" className="link-btn" onClick={() => p.onPick('from', place)}>出發</button>
                    <button type="button" className="link-btn" onClick={() => p.onPick('to', place)}>抵達</button>
                  </span>
                </li>
              );
            })}
          </ul>
        )}
      </div>
    </section>
  );
}
