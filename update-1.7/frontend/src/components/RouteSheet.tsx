// 路線動態（像「台灣等公車」）：公車整條路線每一站還有幾分鐘、車子開到哪；臺鐵、高鐵整班車的時刻表。
// 從行程詳細的「路線動態／列車時刻表」或地圖上點車子打開。
import { useEffect, useRef, useState } from 'react';
import { api } from '../api';
import { modeInfo } from '../lib/modes';
import { VehicleGlyph } from './VehicleGlyph';
import type { BusTimetable, RouteRef, TrainRun } from '../types';

const REFRESH_S = 60;

function useRefreshing<T>(load: (signal: AbortSignal) => Promise<T>, key: string) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState('');
  const [updated, setUpdated] = useState<Date | null>(null);
  useEffect(() => {
    let stop = false;
    let timer = 0;
    let controller = new AbortController();
    setData(null);
    setError('');
    async function tick() {
      controller = new AbortController();
      try {
        const d = await load(controller.signal);
        if (stop) return;
        setData(d);
        setError('');
        setUpdated(new Date());
      } catch (err) {
        if (!stop) setError((err as Error).message);
      }
      if (!stop) timer = window.setTimeout(tick, REFRESH_S * 1000);
    }
    tick();
    return () => {
      stop = true;
      clearTimeout(timer);
      controller.abort();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key]);
  return { data, error, updated };
}

function Head({ kind, title, sub, onBack }: { kind: 'bus' | 'tra' | 'thsr'; title: string; sub?: string; onBack: () => void }) {
  const info = modeInfo(kind);
  return (
    <>
      <button type="button" className="back-btn" onClick={onBack}>
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M10 3 5 8l5 5" /></svg>
        返回
      </button>
      <header className="sheet-head">
        <span className="line-chip sheet-chip" style={{ background: info.color, color: info.ink }}>
          <VehicleGlyph kind={kind} ink={info.ink} bg={info.color} height={12} />{title}
        </span>
        {sub && <p className="sheet-sub">{sub}</p>}
      </header>
    </>
  );
}

function Updated({ updated, note }: { updated: Date | null; note?: string }) {
  if (!updated) return null;
  return (
    <p className="board-updated">
      <span className="live-dot" aria-hidden="true" />
      {updated.toLocaleTimeString('zh-TW', { hour: '2-digit', minute: '2-digit', hour12: false })} 更新・每 {REFRESH_S} 秒自動更新{note ? `・${note}` : ''}
    </p>
  );
}

function BusSheet({ target, onBack }: { target: Extract<RouteRef, { kind: 'bus' }>; onBack: () => void }) {
  const key = `${target.route}|${target.routeId ?? ''}|${target.city ?? ''}`;
  const { data, error, updated } = useRefreshing<BusTimetable>(
    (signal) => api.busTimetable(target, signal), key);
  const [dir, setDir] = useState<number | null>(null);
  const listRef = useRef<HTMLOListElement>(null);

  // 自動選方向：上車站在下車站前面的那個方向
  useEffect(() => {
    if (!data || dir != null) return;
    const pick = data.directions.find((d) => {
      const a = d.stops.findIndex((s) => s.name === target.board);
      const b = d.stops.findIndex((s) => s.name === target.alight);
      return a >= 0 && (b < 0 || a < b);
    }) ?? data.directions.find((d) => d.direction === (target.direction ?? 0)) ?? data.directions[0];
    if (pick) setDir(pick.direction);
  }, [data, dir, target]);

  const current = data?.directions.find((d) => d.direction === dir) ?? data?.directions[0];

  // 捲到上車站
  useEffect(() => {
    const el = listRef.current?.querySelector<HTMLElement>('.is-board');
    if (el && listRef.current) listRef.current.scrollTop = Math.max(0, el.offsetTop - 80);
  }, [current?.direction, data?.route_id]);

  return (
    <section className="sheet" aria-label={`${target.route} 路線動態`}>
      <Head kind="bus" title={target.route} onBack={onBack}
        sub={current ? `${current.from} ⇄ ${current.headsign}${current.first ? `・首班 ${current.first}、末班 ${current.last}` : ''}` : undefined} />
      {error && !data && <p className="error">{error}</p>}
      {!data && !error && <p className="muted">正在讀取路線動態…</p>}
      {data && (
        <>
          <div className="seg sheet-tabs" role="tablist">
            {data.directions.map((d) => (
              <button key={d.direction} type="button" role="tab" aria-selected={d.direction === current?.direction}
                className={d.direction === current?.direction ? 'is-on' : ''} onClick={() => setDir(d.direction)}>
                往 {d.headsign}
              </button>
            ))}
          </div>
          {current && (
            <>
              <p className="sheet-meta">{current.bus_count ? `路上有 ${current.bus_count} 台車` : '目前沒有車在路上'}</p>
              <ol className="stop-list" ref={listRef}>
                {current.stops.map((s) => {
                  const mark = s.name === target.board ? 'is-board' : s.name === target.alight ? 'is-alight' : '';
                  return (
                    <li key={`${s.id}-${s.sequence}`} className={`stop-row ${mark}`}>
                      <span className={`eta-pill is-${s.state}`}>{s.text}</span>
                      <span className="stop-node" aria-hidden="true" />
                      <span className="stop-name">
                        {s.name}
                        {mark === 'is-board' && <span className="tag">上車</span>}
                        {mark === 'is-alight' && <span className="tag">下車</span>}
                      </span>
                      {s.buses.length > 0 && (
                        <span className="stop-buses">
                          {s.buses.map((p) => (
                            <span key={p} className="bus-at" title="這台車的下一站">
                              <VehicleGlyph kind="bus" ink="#FFFFFF" bg={modeInfo('bus').color} height={9} />{p}
                            </span>
                          ))}
                        </span>
                      )}
                    </li>
                  );
                })}
              </ol>
              <Updated updated={updated} note={data.note} />
            </>
          )}
        </>
      )}
    </section>
  );
}

function TrainSheet({ target, onBack }: { target: Extract<RouteRef, { kind: 'train' }>; onBack: () => void }) {
  const { data, error, updated } = useRefreshing<TrainRun>(() => api.trainRun(target.system, target.no), `${target.system}:${target.no}`);
  const listRef = useRef<HTMLOListElement>(null);
  useEffect(() => {
    const el = listRef.current?.querySelector<HTMLElement>('.is-here, .is-next, .is-board');
    if (el && listRef.current) listRef.current.scrollTop = Math.max(0, el.offsetTop - 80);
  }, [data?.no]);
  const firstAhead = data?.stops.findIndex((s) => !s.passed) ?? -1;
  const delay = data?.delay;
  return (
    <section className="sheet" aria-label={`${target.no} 次時刻表`}>
      <Head kind={target.system} title={data ? `${data.type.replace(/[（(].*$/, '')} ${data.no}` : `${target.no} 次`} onBack={onBack}
        sub={data ? `${data.from} → ${data.to}・${delay == null ? '沒有即時資料（依時刻表）' : delay > 0 ? `目前誤點 ${delay} 分` : '目前準點'}` : undefined} />
      {error && !data && <p className="error">{error}</p>}
      {!data && !error && <p className="muted">正在讀取時刻表…</p>}
      {data && (
        <>
          <ol className="stop-list is-train" ref={listRef}>
            {data.stops.map((s, i) => {
              const mark = s.name === target.board ? 'is-board' : s.name === target.alight ? 'is-alight' : '';
              const cls = [s.passed ? 'is-passed' : '', s.here ? 'is-here' : '', i === firstAhead && !s.here ? 'is-next' : '', mark].join(' ');
              const planned = s.arr ?? s.dep;
              return (
                <li key={s.id} className={`stop-row ${cls}`}>
                  <span className="train-times">
                    <time>{planned}</time>
                    {s.est && s.est !== planned && <time className="is-late">{s.est}</time>}
                  </span>
                  <span className="stop-node" aria-hidden="true" />
                  <span className="stop-name">
                    {s.name}
                    {s.here && <span className="tag is-here">停靠中</span>}
                    {i === firstAhead && !s.here && <span className="tag is-here">下一站</span>}
                    {mark === 'is-board' && <span className="tag">上車</span>}
                    {mark === 'is-alight' && <span className="tag">下車</span>}
                    {s.dep && s.arr && s.dep !== s.arr && <span className="stop-dep">{s.dep} 開</span>}
                  </span>
                </li>
              );
            })}
          </ol>
          <Updated updated={updated} note="時刻表加上臺鐵即時誤點推算" />
        </>
      )}
    </section>
  );
}

export function RouteSheet({ target, onBack }: { target: RouteRef; onBack: () => void }) {
  return target.kind === 'bus' ? <BusSheet target={target} onBack={onBack} /> : <TrainSheet target={target} onBack={onBack} />;
}

