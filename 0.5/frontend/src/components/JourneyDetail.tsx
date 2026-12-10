// 行程詳細：像路線圖一樣的時間軸，左邊時間、中間路線、右邊站名
import { legColor, legTitle, modeInfo, textOn } from '../lib/modes';
import { fmtDay, fmtDistance, fmtDuration, fmtFare, fmtTime } from '../lib/format';
import { useLegLive } from '../lib/useLegLive';
import { AlertList } from './AlertList';
import type { BoardRef, Journey, Leg, LegLive, SearchQuery } from '../types';

interface Props {
  journey: Journey;
  query: SearchQuery;
  saved: boolean;
  onToggleSave: () => void;
  onBack: () => void;
  onShowMap?: () => void;
  onOpenBoard?: (ref: BoardRef) => void;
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

function RideLeg({ leg, first, last, live, pending, onOpenBoard }: {
  leg: Leg; first: boolean; last: boolean; live?: LegLive | null; pending: boolean; onOpenBoard?: (ref: BoardRef) => void;
}) {
  const color = legColor(leg);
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
            <span className="line-chip" style={{ background: color, color: textOn(color) }}>
              <span className="line-glyph" aria-hidden="true">{info.glyph}</span>{legTitle(leg)}
            </span>
            {leg.headsign && <span className="tl-headsign">往 {leg.headsign}</span>}
          </p>
          <p className="tl-sub">
            <span>{info.label}{leg.operator && leg.operator !== info.label ? `（${leg.operator}）` : ''}</span>
            {leg.stops != null && <span>{leg.stops} 站</span>}
            {leg.duration != null && <span>{fmtDuration(leg.duration)}</span>}
            {leg.fare != null && <span title={leg.fare_source === 'db' ? '路線規劃沒給票價，這是資料庫票價表的價格' : undefined}>NT${leg.fare}{leg.fare_source === 'db' ? '（票價表）' : ''}</span>}
            {!live && <Realtime leg={leg} />}
          </p>
          <LiveLine live={live} pending={pending} leg={leg} onOpenBoard={onOpenBoard} />
        </div>
      </div>
      {!last && <div className="tl-stop is-alight">
        <time className="tl-time">{fmtTime(leg.to.time)}</time>
        <span className="tl-node" aria-hidden="true" />
        <span className="tl-place">{leg.to.name || '下車'}</span>
      </div>}
    </li>
  );
}

function QuietLeg({ leg }: { leg: Leg }) {
  const text = leg.mode === 'wait'
    ? `等車 ${fmtDuration(leg.duration)}`
    : `步行 ${fmtDuration(leg.duration)}${leg.distance ? `（${fmtDistance(leg.distance)}）` : ''}`;
  return (
    <li className={`tl-quiet is-${leg.mode}`}>
      <span className="tl-time" />
      <span className="tl-track" aria-hidden="true" />
      <span className="tl-note">{text}</span>
    </li>
  );
}

export function JourneyDetail({ journey, query, saved, onToggleSave, onBack, onShowMap, onOpenBoard }: Props) {
  const legs = journey.legs;
  const { live, alerts, state } = useLegLive(journey);
  const LIVE_MODES = ['bus', 'metro', 'lightrail', 'tra', 'bike'];
  const last = legs[legs.length - 1];
  const first = legs[0];
  const isRide = (l?: Leg) => !!l && l.mode !== 'walk' && l.mode !== 'wait';
  // 第一段就是搭車（或最後一段是搭車）時，起點和上車站是同一個地方，合成一行
  const startRide = isRide(first);
  const endRide = isRide(last);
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
        {legs.map((leg, i) =>
          isRide(leg)
            ? <RideLeg key={i} leg={leg} first={i === 0} last={i === legs.length - 1} live={live?.[i]}
                pending={state === 'loading' && LIVE_MODES.includes(leg.mode)} onOpenBoard={onOpenBoard} />
            : <QuietLeg key={i} leg={leg} />,
        )}
        <li className={`tl-end is-finish${endRide ? ' is-ride' : ''}`} style={endRide ? { ['--leg' as string]: legColor(last) } : undefined}>
          <time className="tl-time">{fmtTime(last?.to.time ?? journey.arrive)}</time>
          <span className="tl-node" aria-hidden="true" />
          <span className="tl-place">{query.to.name}</span>
        </li>
      </ol>
      <p className="fineprint">
        {state === 'off'
          ? '出發前 2 小時內打開這個行程，會顯示公車到站、捷運下一班、臺鐵誤點、YouBike 車數等即時資訊。'
          : '即時資訊每 60 秒更新：公車是 TDX 預估到站，臺鐵是即時動態，捷運是依班距推估，YouBike 是站點即時車數。'}
      </p>
    </section>
  );
}
