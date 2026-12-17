// 行程詳細：像路線圖一樣的時間軸，左邊時間、中間路線、右邊站名
import { isQuiet, legColor, legTitle, modeInfo, textOn } from '../lib/modes';
import { fmtDay, fmtDistance, fmtDuration, fmtFare, fmtTime } from '../lib/format';
import { useLegLive } from '../lib/useLegLive';
import { AlertList } from './AlertList';
import { isVehicleMode, VehicleGlyph } from './VehicleGlyph';
import type { BoardRef, Journey, Leg, LegLive, Place, RouteRef, SearchQuery } from '../types';

interface Props {
  journey: Journey;
  query: SearchQuery;
  saved: boolean;
  onToggleSave: () => void;
  onBack: () => void;
  onShowMap?: () => void;
  onOpenBoard?: (ref: BoardRef) => void;
  onReplan?: (from: Place, atIso?: string) => void; // 從某一站重新規劃
  onRoute?: (ref: RouteRef) => void; // 打開路線動態／列車時刻表
}

/** 這一段可以看路線動態（公車）或整班車時刻表（臺鐵、高鐵）嗎 */
function routeRefOf(leg: Leg): RouteRef | null {
  if (leg.mode === 'bus' && leg.line) {
    return { kind: 'bus', route: leg.line, lat: leg.from.lat ?? undefined, lon: leg.from.lon ?? undefined, board: leg.from.name, alight: leg.to.name };
  }
  if (leg.mode === 'tra' || leg.mode === 'thsr') {
    const no = leg.train_no || (/(\d{1,4})\s*$/.exec(leg.line)?.[1] ?? '');
    if (no) return { kind: 'train', system: leg.mode, no, board: leg.from.name, alight: leg.to.name };
  }
  return null;
}

/** 行程裡的一站變成可以當出發地的地點 */
function stopPlace(end: Leg['to']): Place | null {
  if (end.lat == null || end.lon == null) return null;
  return { id: `pin:${end.lat.toFixed(5)},${end.lon.toFixed(5)}`, name: end.name || '轉乘站', kind: 'pin', lat: end.lat, lon: end.lon };
}

function Realtime({ leg }: { leg: Leg }) {
  if (!leg.realtime) return null;
  const d = leg.realtime.delay;
  return d > 0
    ? <span className="rt is-late">誤點 {d} 分</span>
    : <span className="rt is-ok">準點</span>;
}

function LiveLine({ live, pending, onOpenBoard, leg }: { live?: LegLive | null; pending: boolean; leg: Leg; onOpenBoard?: (ref: BoardRef) => void }) {
  if (pending) return <p className="tl-live is-pending"><span className="live-dot" aria-hidden="true" />正在取得即時資訊…</p>;
  if (!live) return null;
  return (
    <>
      {live.text && (
        <p className={`tl-live is-${live.state}`}>
          <span className="live-dot" aria-hidden="true" />
          <span className="tl-live-text">{live.text}{live.detail && <span className="tl-live-detail">{live.detail}</span>}</span>
          {live.board_id && onOpenBoard && (
            <button type="button" className="link-btn" onClick={() => onOpenBoard({ id: live.board_id!, name: leg.from.name || undefined, kind: live.board_id!.split(':')[0] })}>
              看板
            </button>
          )}
        </p>
      )}
      {live.fares && live.fares.length > 1 && (
        <details className="tl-fares">
          <summary>其他票種（{live.fares.length} 種）</summary>
          <ul>
            {live.fares.map((f) => (
              <li key={f.label}><span>{f.label}</span><span>NT${f.price}</span></li>
            ))}
          </ul>
        </details>
      )}
    </>
  );
}

function RideLeg({ leg, first, last, live, pending, onOpenBoard, onReplan, onRoute }: {
  leg: Leg; first: boolean; last: boolean; live?: LegLive | null; pending: boolean; onOpenBoard?: (ref: BoardRef) => void;
  onReplan?: (from: Place, atIso?: string) => void; onRoute?: (ref: RouteRef) => void;
}) {
  const routeRef = onRoute ? routeRefOf(leg) : null;
  const here = stopPlace(leg.to);
  const color = legColor(leg);
  const ink = textOn(color);
  const info = modeInfo(leg.mode);
  return (
    <li className="tl-ride" style={{ ['--leg' as string]: color }}>
      {!first && <div className="tl-stop is-board">
        <time className="tl-time">{fmtTime(leg.from.time)}</time>
        <span className="tl-node" aria-hidden="true" />
        <span className="tl-place">{leg.from.name || '上車'}</span>
      </div>}
      <div className="tl-body">
        <span className="tl-time" />
        <span className="tl-track" aria-hidden="true" />
        <div className="tl-info">
          <p className="tl-line">
            <span className="line-chip" style={{ background: color, color: ink }}>
              {isVehicleMode(leg.mode)
                ? <VehicleGlyph kind={leg.mode} ink={ink} bg={color} height={11} />
                : <span className="line-glyph" aria-hidden="true">{info.glyph}</span>}
              {legTitle(leg)}
            </span>
            {leg.headsign && <span className="tl-headsign">往 {leg.headsign}</span>}
          </p>
          {routeRef && (
            <button type="button" className="route-btn" onClick={() => onRoute!(routeRef)}>
              {routeRef.kind === 'bus' ? '路線動態：每一站還有幾分鐘' : '列車時刻表：每一站的時間'}
              <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M6 3l5 5-5 5" /></svg>
            </button>
          )}
          <p className="tl-sub">
            <span>{info.label}{leg.operator && leg.operator !== info.label ? `（${leg.operator}）` : ''}</span>
            {leg.stops != null && <span>{leg.stops} 站</span>}
            {leg.duration != null && <span>{fmtDuration(leg.duration)}</span>}
            {leg.fare != null && <span title={leg.fare_source === 'db' ? '路線規劃沒給票價，這是資料庫票價表的價格' : undefined}>NT${leg.fare}{leg.fare_source === 'db' ? '（票價表）' : ''}</span>}
            {!live && <Realtime leg={leg} />}
          </p>
          {leg.via && leg.via.length > 0 && (
            <details className="tl-via">
              <summary>沿途經過 {leg.via.length} 站</summary>
              <ol>
                {leg.via.map((v, k) => (
                  <li key={k}><time>{fmtTime(v.time)}</time><span>{v.name}</span></li>
                ))}
              </ol>
            </details>
          )}
          <LiveLine live={live} pending={pending} leg={leg} onOpenBoard={onOpenBoard} />
        </div>
      </div>
      {!last && <div className="tl-stop is-alight">
        <time className="tl-time">{fmtTime(leg.to.time)}</time>
        <span className="tl-node" aria-hidden="true" />
        <span className="tl-place">
          {leg.to.name || '下車'}
          {onReplan && here && (
            <button type="button" className="link-btn tl-replan" onClick={() => onReplan(here)}
              title="錯過轉乘時，從這一站用現在的時間重新查">從這站重新查</button>
          )}
        </span>
      </div>}
    </li>
  );
}

/** 轉乘：兩班車之間有幾分鐘（像 DB Navigator 的 Umstiegszeit）；扣掉走路只剩 2 分鐘以內就提醒比較趕 */
export interface Transfer {
  minutes: number;
  tight: boolean;
  delay?: number; // 前一班車現在誤點幾分（臺鐵即時動態）
  risk?: boolean; // 誤點之後可能趕不上下一班
  from?: Leg; // 前一班車（找替代方案時從它的下車站出發）
}

function TransferNote({ t, onReplan }: { t: Transfer; onReplan?: (from: Place, atIso?: string) => void }) {
  if (t.risk && t.from) {
    const place = stopPlace(t.from.to);
    const eta = t.from.to.time ? new Date(new Date(t.from.to.time).getTime() + (t.delay ?? 0) * 60000).toISOString() : undefined;
    return (
      <span className="tl-risk" role="alert">
        <span>前一班誤點 {t.delay} 分，可能趕不上這次轉乘（原本只有 {t.minutes} 分）</span>
        {onReplan && place && <button type="button" className="link-btn" onClick={() => onReplan(place, eta)}>找替代方案</button>}
      </span>
    );
  }
  return (
    <span className={`tl-transfer${t.tight ? ' is-tight' : ''}`}>
      轉乘時間 {t.minutes} 分{t.tight ? '，比較趕' : ''}{t.delay ? `（前一班誤點 ${t.delay} 分）` : ''}
    </span>
  );
}

function QuietLeg({ leg, transfer, onReplan }: { leg: Leg; transfer?: Transfer; onReplan?: (from: Place, atIso?: string) => void }) {
  const text = leg.mode === 'wait'
    ? `等車 ${fmtDuration(leg.duration)}`
    : leg.mode === 'station'
    ? `${leg.name || '進站'} ${fmtDuration(leg.duration)}${leg.from.name ? `（${leg.from.name}）` : ''}`
    : `步行 ${fmtDuration(leg.duration)}${leg.distance ? `（${fmtDistance(leg.distance)}）` : ''}`;
  return (
    <li className={`tl-quiet is-${leg.mode}`}>
      <span className="tl-time" />
      <span className="tl-track" aria-hidden="true" />
      <span className="tl-note">{text}{transfer && <TransferNote t={transfer} onReplan={onReplan} />}</span>
    </li>
  );
}

/** 每一段前面要不要顯示轉乘時間：顯示在兩班車之間最後一段走路／等車，或兩班車直接相連時另外一列 */
export function transfers(legs: Leg[]): (Transfer | null)[] {
  const ride = (l: Leg) => !isQuiet(l.mode);
  const out: (Transfer | null)[] = legs.map(() => null);
  let prev = -1;
  legs.forEach((leg, i) => {
    if (!ride(leg)) return;
    if (prev >= 0 && legs[prev].to.time && leg.from.time) {
      const minutes = Math.round((new Date(leg.from.time).getTime() - new Date(legs[prev].to.time!).getTime()) / 60000);
      const walk = legs.slice(prev + 1, i).filter((l) => l.mode === 'walk' || l.mode === 'station').reduce((a, l) => a + (l.duration ?? 0) / 60, 0);
      const delay = Math.max(0, legs[prev].realtime?.delay ?? 0);
      // 誤點之後，扣掉走路剩不到 1 分鐘：很可能趕不上（DB Navigator 的「轉乘可能來不及」）
      out[i] = { minutes: Math.max(0, minutes), tight: minutes - walk <= 2, delay: delay || undefined,
        risk: delay > 0 && minutes - walk - delay < 1, from: legs[prev] };
    }
    prev = i;
  });
  return out;
}

export function JourneyDetail({ journey, query, saved, onToggleSave, onBack, onShowMap, onOpenBoard, onReplan, onRoute }: Props) {
  const legs = journey.legs;
  const { live, alerts, state } = useLegLive(journey);
  const LIVE_MODES = ['bus', 'metro', 'lightrail', 'tra', 'bike'];
  const last = legs[legs.length - 1];
  const first = legs[0];
  const isRide = (l?: Leg) => !!l && !isQuiet(l.mode);
  // 第一段就是搭車（或最後一段是搭車）時，起點和上車站是同一個地方，合成一行
  const startRide = isRide(first);
  const endRide = isRide(last);
  const gaps = transfers(legs);
  return (
    <section className="detail" aria-labelledby="detail-title">
      <button type="button" className="back-btn" onClick={onBack}>
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M10 3 5 8l5 5" /></svg>
        所有方案
      </button>

      <header className="detail-head">
        <h2 id="detail-title" className="detail-times">
          {fmtTime(journey.depart)}<span className="jc-dash">–</span>{fmtTime(journey.arrive)}
        </h2>
        <p className="detail-meta">
          <span>{fmtDay(journey.depart)}</span>
          <span>{fmtDuration(journey.duration)}</span>
          <span>{journey.transfers ? `轉乘 ${journey.transfers} 次` : '不用轉乘'}</span>
          {journey.fare != null && <span>{fmtFare(journey.fare, journey.fare_partial)}</span>}
        </p>
        {journey.source === 'google' ? (
          <p className="detail-multi">路線資料：Google 地圖（地圖會換成 Google 底圖）</p>
        ) : journey.labels?.length ? (
          <p className="detail-multi">多運具組合：{journey.labels.join('、')}（YouBike 租金另計）</p>
        ) : null}
        <div className="detail-actions">
          <button type="button" className={saved ? 'btn-secondary is-on' : 'btn-secondary'} onClick={onToggleSave} aria-pressed={saved}>
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 2h8v12l-4-3-4 3z" /></svg>
            {saved ? '已儲存' : '儲存行程'}
          </button>
          {onShowMap && (
            <button type="button" className="btn-secondary only-mobile" onClick={onShowMap}>
              <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M1 3l4-1 6 2 4-1v11l-4 1-6-2-4 1z M5 2v12 M11 4v12" /></svg>
              看地圖
            </button>
          )}
        </div>
      </header>

      <AlertList alerts={alerts} />

      <ol className="timeline">
        <li className={`tl-end is-start${startRide ? ' is-ride' : ''}`} style={startRide ? { ['--leg' as string]: legColor(first) } : undefined}>
          <time className="tl-time">{fmtTime(first?.from.time ?? journey.depart)}</time>
          <span className="tl-node" aria-hidden="true" />
          <span className="tl-place">{query.from.name}</span>
        </li>
        {legs.map((leg, i) => {
          if (!isRide(leg)) {
            // 轉乘時間寫在「下一段就是搭車」的那段走路或等車
            const t = isRide(legs[i + 1]) ? gaps[i + 1] ?? undefined : undefined;
            return <QuietLeg key={i} leg={leg} transfer={t} onReplan={onReplan} />;
          }
          const direct = gaps[i] && isRide(legs[i - 1]); // 兩班車直接相連：中間補一列轉乘時間
          return [
            direct ? (
              <li key={`t${i}`} className="tl-quiet is-wait">
                <span className="tl-time" />
                <span className="tl-track" aria-hidden="true" />
                <span className="tl-note"><TransferNote t={gaps[i]!} onReplan={onReplan} /></span>
              </li>
            ) : null,
            <RideLeg key={i} leg={leg} first={i === 0} last={i === legs.length - 1} live={live?.[i]}
              pending={state === 'loading' && LIVE_MODES.includes(leg.mode)} onOpenBoard={onOpenBoard} onReplan={onReplan} onRoute={onRoute} />,
          ];
        })}
        <li className={`tl-end is-finish${endRide ? ' is-ride' : ''}`} style={endRide ? { ['--leg' as string]: legColor(last) } : undefined}>
          <time className="tl-time">{fmtTime(last?.to.time ?? journey.arrive)}</time>
          <span className="tl-node" aria-hidden="true" />
          <span className="tl-place">{query.to.name}</span>
        </li>
      </ol>
      <p className="fineprint">
        {state === 'off'
          ? '出發前 2 小時內打開這個行程，會顯示公車到站、捷運下一班、臺鐵誤點、YouBike 車數等即時資訊。'
          : '即時資訊每 60 秒更新：公車是 TDX 預估到站，臺鐵是即時動態，捷運是依逐班時刻表推估，YouBike 是站點即時車數。'}
      </p>
    </section>
  );
}
