// 站點即時看板：像車站的電子看板，一列一班車，右邊是還有幾分鐘
import { useEffect, useState } from 'react';
import { api, StillLoading } from '../api';
import { HUB_COLOR, modeInfo, PLACE_KIND_LABEL, textOn } from '../lib/modes';
import { fmtDuration } from '../lib/format';
import { placeDetail, placeGlyph } from './PlaceInput';
import { AlertList } from './AlertList';
import type { BikeStats, Board, BoardGroup, BoardRef, BoardRow, MetroExit, Place } from '../types';

interface Props {
  target: BoardRef;
  canBack: boolean;
  onBack: () => void;
  onOpen: (ref: BoardRef) => void;
  onPick: (role: 'from' | 'to', place: Place) => void;
  onLoaded: (place: Place | null) => void;
}

// 公車每 30 秒更新，其他 60 秒（免費方案的 TDX 次數有限）
const refreshSeconds = (id: string) => (id.startsWith('bus:') ? 30 : 60);
const KIND_OF_GROUP: Record<string, string> = { 'bus-list': 'bus' };

function walkText(seconds: number | null | undefined) {
  return seconds ? `步行 ${fmtDuration(seconds)}` : '';
}

function Minutes({ row }: { row: BoardRow }) {
  if (row.minutes == null) return <span className="dep-when is-text">{row.status || '—'}</span>;
  if (row.minutes === 0) return <span className="dep-when is-now">進站</span>;
  return (
    <span className="dep-when">
      <b>{row.minutes}</b><small>分</small>
    </span>
  );
}

function Row({ row, kind, onOpen }: { row: BoardRow; kind: string; onOpen: (ref: BoardRef) => void }) {
  const info = modeInfo(KIND_OF_GROUP[kind] ?? kind);
  const color = row.color || info.color;
  const sub: { text: string; cls?: string }[] = [];
  if (row.time) sub.push({ text: `預定 ${row.time}` });
  if (row.minutes != null && row.status && kind !== 'bus') {
    sub.push({ text: row.status, cls: row.state === 'late' ? 'rt is-late' : row.status === '準點' ? 'rt is-ok' : undefined });
  }
  if (row.more?.length) sub.push({ text: `之後 ${row.more.join('、')} 分` });
  if (row.first && row.minutes == null) sub.push({ text: `首班 ${row.first}` });
  if (row.last) sub.push({ text: `末班 ${row.last}` });
  if (row.note) sub.push({ text: row.note });
  const isList = kind === 'bike' || kind === 'bus-list';
  const fromInfo = modeInfo(row.from_kind ?? 'transit');
  const body = kind === 'transfer' ? (
    // 轉乘路徑：從哪一站走到哪一站要幾分鐘
    <>
      <span className="kind-chip" style={{ background: fromInfo.color, color: fromInfo.ink }} aria-hidden="true">{fromInfo.glyph}</span>
      <span className="dep-text">
        <span className="dep-head">{row.line}</span>
        <span className="dep-sub"><span className="dep-routes">{row.headsign}</span>{row.note && <span>{row.note}</span>}</span>
      </span>
      <Minutes row={row} />
    </>
  ) : isList ? (
    // 站區裡的 YouBike 站、公車站牌：名稱是重點，點進去看那一站的看板
    <>
      <span className="kind-chip" style={{ background: info.color, color: info.ink }} aria-hidden="true">{info.glyph}</span>
      <span className="dep-text">
        <span className="dep-head">{row.line}</span>
        <span className="dep-sub">
          {kind === 'bike'
            ? <span className={row.state === 'late' ? 'rt is-late' : undefined}>{row.status}</span>
            : <span className="dep-routes">{row.headsign}</span>}
          {row.walk ? <span>{walkText(row.walk)}</span> : null}
        </span>
      </span>
      <svg className="dep-chevron" viewBox="0 0 16 16" aria-hidden="true"><path d="M6 3l5 5-5 5" /></svg>
    </>
  ) : (
    <>
      <span className="line-chip dep-line" style={{ background: color, color: textOn(color) }}>
        <span className="line-glyph" aria-hidden="true">{info.glyph}</span>{row.line}
      </span>
      <span className="dep-text">
        {row.headsign && <span className="dep-head">{row.headsign}</span>}
        {sub.length > 0 && (
          <span className="dep-sub">
            {sub.map((s, i) => <span key={i} className={s.cls}>{s.text}</span>)}
          </span>
        )}
      </span>
      <Minutes row={row} />
    </>
  );
  if (row.place_id) {
    return (
      <li className={`dep is-${row.state ?? 'none'}${isList ? ' is-list' : ''}`}>
        <button type="button" className="dep-open" onClick={() => onOpen({ id: row.place_id!, name: row.line, kind: KIND_OF_GROUP[kind] ?? kind })}>
          {body}
        </button>
      </li>
    );
  }
  return <li className={`dep is-${row.state ?? 'none'}${isList || kind === 'transfer' ? ' is-list' : ''}`}>{body}</li>;
}

/** 最近幾小時的可借車數（資料庫 BIKE_STATUS 的紀錄） */
function Sparkline({ points, capacity }: { points: [string, number][]; capacity: number | null }) {
  if (points.length < 2) return <p className="fineprint">車數紀錄累積中，開著 YouBike 圖層一陣子後就會出現曲線。</p>;
  const times = points.map(([t]) => new Date(t).getTime());
  const t0 = Math.min(...times);
  const t1 = Math.max(...times, t0 + 1);
  const top = Math.max(capacity ?? 0, ...points.map(([, v]) => v), 1);
  const xy = points.map(([, v], i) => `${((times[i] - t0) / (t1 - t0)) * 300},${56 - (v / top) * 52}`);
  return (
    <figure className="spark">
      <svg viewBox="0 0 300 60" preserveAspectRatio="none" role="img" aria-label="最近幾小時的可借車數變化">
        <polyline points={`0,60 ${xy.join(' ')} 300,60`} className="spark-area" />
        <polyline points={xy.join(' ')} className="spark-line" />
      </svg>
      <figcaption>
        <span>{new Date(t0).toLocaleTimeString('zh-TW', { hour: '2-digit', minute: '2-digit', hour12: false })}</span>
        <span>最近可借車數</span>
        <span>現在</span>
      </figcaption>
    </figure>
  );
}

/** 捷運出口：有電梯的出口標出來（無障礙） */
function Exits({ exits }: { exits: MetroExit[] }) {
  const lifts = exits.filter((e) => e.elevator).length;
  return (
    <div className="exits">
      <h4>出口<span>{exits.length} 個{lifts ? `，${lifts} 個有電梯` : ''}</span></h4>
      <ul>
        {exits.map((e) => (
          <li key={e.id} className={e.elevator ? 'has-lift' : undefined} title={e.description ?? undefined}>
            {e.id}
            {e.elevator && <span className="exit-lift">電梯</span>}
          </li>
        ))}
      </ul>
      {exits.some((e) => e.description) && (
        <p className="fineprint">{exits.filter((e) => e.elevator && e.description).slice(0, 3).map((e) => `${e.id}：${e.description}`).join('；')}</p>
      )}
    </div>
  );
}

function BikeStatsView({ stats, history }: { stats: BikeStats; history: [string, number][] }) {
  const cells: [string, number | null][] = [['可借', stats.rent], ['可還', stats.return], ['電輔車', stats.ebikes]];
  return (
    <>
      <dl className="bike-stats">
        {cells.map(([label, value]) => (
          <div key={label} className={label === '可借' && value === 0 ? 'is-empty' : undefined}>
            <dt>{label}</dt>
            <dd>{value ?? '—'}</dd>
          </div>
        ))}
      </dl>
      <p className="board-note">
        {stats.capacity != null && <span>共 {stats.capacity} 個車位</span>}
        {stats.status && stats.status !== '正常營運' && <span className="rt is-late">{stats.status}</span>}
      </p>
      <Sparkline points={history} capacity={stats.capacity} />
    </>
  );
}

function Group({ group, inHub, onOpen }: { group: BoardGroup; inHub: boolean; onOpen: (ref: BoardRef) => void }) {
  const kind = group.kind;
  const showHead = inHub && group.title;
  const head = kind === 'transfer'
    ? { color: HUB_COLOR, ink: '#FFFFFF', glyph: '轉' }
    : modeInfo(KIND_OF_GROUP[kind] ?? kind);
  return (
    <section className="board-group">
      {showHead && (
        <header className="board-group-head">
          <h3>
            <span className="kind-chip" style={{ background: head.color, color: head.ink }} aria-hidden="true">{head.glyph}</span>
            {group.title}
          </h3>
          <span className="board-group-meta">
            {group.lines && group.lines.length > 0 && <span>{group.lines.join('、')}</span>}
            {group.walk != null && <span>{walkText(group.walk)}</span>}
            {group.place_id && (
              <button type="button" className="link-btn" onClick={() => onOpen({ id: group.place_id!, name: group.title ?? undefined, kind })}>
                完整看板
              </button>
            )}
          </span>
        </header>
      )}
      {group.stats && <BikeStatsView stats={group.stats} history={group.history ?? []} />}
      {group.rows && group.rows.length > 0 && (
        <ol className="dep-list">
          {group.rows.map((row, i) => <Row key={`${row.line}-${row.headsign}-${i}`} row={row} kind={kind} onOpen={onOpen} />)}
        </ol>
      )}
      {group.empty && <p className="muted board-empty">{group.empty}</p>}
      {!inHub && group.exits && group.exits.length > 0 && <Exits exits={group.exits} />}
      {group.note && <p className="fineprint">{group.note}</p>}
    </section>
  );
}

export function StationBoard({ target, canBack, onBack, onOpen, onPick, onLoaded }: Props) {
  const [board, setBoard] = useState<Board | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState('');
  const [updated, setUpdated] = useState<Date | null>(null);

  useEffect(() => {
    let stop = false;
    let timer = 0;
    const controller = new AbortController();
    setBoard(null);
    setError('');
    setLoading('');
    onLoaded(null);

    async function tick() {
      let wait = refreshSeconds(target.id);
      if (!document.hidden) {
        try {
          const b = await api.board(target.id, controller.signal);
          if (stop) return;
          setBoard(b);
          setUpdated(new Date());
          setError('');
          setLoading('');
          onLoaded(b.place);
        } catch (err) {
          if (stop) return;
          if (err instanceof StillLoading) {
            setLoading(err.message);
            wait = 15;
          } else {
            setError((err as Error).message);
          }
        }
      }
      if (!stop) timer = window.setTimeout(tick, wait * 1000);
    }

    tick();
    return () => {
      stop = true;
      controller.abort();
      clearTimeout(timer);
    };
    // onLoaded 每次 render 都是新的函式，不放進依賴
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [target.id]);

  const place: Place | null = board?.place ?? null;
  const kind = place?.kind ?? target.kind ?? '';
  const name = place?.name ?? target.name ?? '';
  const glyph = placeGlyph(kind);
  const isHub = kind === 'hub';
  const counts = isHub && board ? board.groups.reduce<string[]>((out, g) => {
    if (g.kind === 'bike' && g.rows) out.push(`YouBike ${g.rows.length} 站`);
    else if (g.kind === 'bus-list' && g.title) out.push(g.title.replace(/[（）]/g, ' ').trim());
    return out;
  }, []) : [];

  return (
    <section className="board" aria-labelledby="board-title">
      <button type="button" className="back-btn" onClick={onBack}>
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M10 3 5 8l5 5" /></svg>
        {canBack ? '上一個看板' : '返回'}
      </button>

      <header className="board-head" style={{ ['--k' as string]: isHub ? HUB_COLOR : glyph.color }}>
        <span className="kind-chip board-glyph" style={{ background: glyph.color, color: glyph.ink }} aria-hidden="true">{glyph.glyph}</span>
        <div className="board-title">
          <p className="board-kind">{PLACE_KIND_LABEL[kind] ?? '站點'}</p>
          <h2 id="board-title">{name || '站點'}</h2>
          {place && !isHub && placeDetail(place) && <p className="board-sub">{placeDetail(place)}</p>}
          {isHub && counts.length > 0 && <p className="board-sub">{counts.join('　')}</p>}
        </div>
      </header>

      {board && <AlertList alerts={board.alerts ?? []} />}

      {board?.hub && (
        <button type="button" className="hub-link" onClick={() => onOpen({ id: board.hub!.id, name: board.hub!.name, kind: 'hub' })}>
          <span className="kind-chip" style={{ background: HUB_COLOR, color: '#FFFFFF' }} aria-hidden="true">轉</span>
          <span>
            <span className="hub-link-name">{board.hub.name}</span>
            <span className="hub-link-sub">這一站可以步行轉乘的車站、公車、YouBike</span>
          </span>
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M6 3l5 5-5 5" /></svg>
        </button>
      )}

      {place && (
        <div className="detail-actions">
          <button type="button" className="btn-secondary" onClick={() => onPick('from', place)}>從這裡出發</button>
          <button type="button" className="btn-secondary" onClick={() => onPick('to', place)}>到這裡</button>
        </div>
      )}

      {updated && (
        <p className="board-updated" aria-live="polite">
          <span className="live-dot" aria-hidden="true" />
          {updated.toLocaleTimeString('zh-TW', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false })} 更新，每 {refreshSeconds(target.id)} 秒自動更新
        </p>
      )}
      {!board && !error && <p className="muted searching" role="status">{loading || '正在讀取即時資料…'}</p>}
      {error && <p className="error" role="alert">{error}</p>}

      {board?.groups.map((g, i) => <Group key={`${g.kind}-${g.place_id ?? i}`} group={g} inHub={isHub} onOpen={onOpen} />)}
      {board && board.groups.length === 0 && (
        <p className="muted board-empty">這個站區還沒有資料（車站資料庫可能還在建置，稍後再看）。</p>
      )}
    </section>
  );
}
