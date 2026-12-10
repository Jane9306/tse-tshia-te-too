// 行程比較：每個方案一張卡片，顯示出發抵達時間、總時間、轉乘次數、票價和色帶
import { Ribbon } from './Ribbon';
import { fmtDay, fmtDistance, fmtDuration, fmtFare, fmtTime } from '../lib/format';
import type { Journey, JourneyResponse, SearchQuery } from '../types';

interface Props {
  query: SearchQuery;
  response: JourneyResponse;
  selectedId: string | null;
  onSelect: (journey: Journey) => void;
  onLater: () => void;
  loadingMore: boolean;
}

/** 幫幾個特別的方案加標籤：最早抵達、最快、轉乘最少 */
function badges(journeys: Journey[]): Record<string, string[]> {
  const out: Record<string, string[]> = {};
  if (journeys.length < 2) return out;
  const add = (j: Journey | undefined, text: string) => {
    if (j) (out[j.id] ??= []).push(text);
  };
  const by = <T,>(f: (j: Journey) => T) => [...journeys].sort((a, b) => (f(a) < f(b) ? -1 : f(a) > f(b) ? 1 : 0))[0];
  add(by((j) => j.arrive ?? ''), '最早抵達');
  const fastest = by((j) => j.duration ?? Infinity);
  if (!out[fastest.id]) add(fastest, '最快');
  const fewest = by((j) => j.transfers);
  if (fewest.transfers < Math.max(...journeys.map((j) => j.transfers))) add(fewest, '轉乘最少');
  return out;
}

export function JourneyList({ query, response, selectedId, onSelect, onLater, loadingMore }: Props) {
  const { journeys } = response;
  const tags = badges(journeys);
  const first = journeys[0];
  return (
    <section className="results" aria-labelledby="results-title">
      <header className="results-head">
        <h2 id="results-title">
          <span>{query.from.name}</span>
          <svg className="results-arrow" viewBox="0 0 20 10" aria-label="到"><path d="M1 5h17M14 1l4 4-4 4" /></svg>
          <span>{query.to.name}</span>
        </h2>
        {first && <p className="results-when">{fmtDay(first.depart)}出發</p>}
      </header>

      {journeys.length === 0 ? (
        <div className="empty">
          <p>這個時間找不到可以搭的方案。</p>
          <p className="muted">{response.warnings[0] ?? '試試看換個出發時間，或選離車站近一點的起訖點。'}</p>
        </div>
      ) : (
        <ol className="journey-list">
          {journeys.map((j) => (
            <li key={j.id}>
              <button
                type="button"
                className={`journey-card${j.id === selectedId ? ' is-selected' : ''}`}
                onClick={() => onSelect(j)}
                aria-label={`${fmtTime(j.depart)} 出發，${fmtTime(j.arrive)} 抵達，共 ${fmtDuration(j.duration)}，轉乘 ${j.transfers} 次`}
              >
                <span className="jc-top">
                  <span className="jc-times">
                    {fmtTime(j.depart)}<span className="jc-dash">–</span>{fmtTime(j.arrive)}
                  </span>
                  <span className="jc-duration">{fmtDuration(j.duration)}</span>
                </span>
                <Ribbon journey={j} />
                <span className="jc-meta">
                  <span>{j.transfers ? `轉乘 ${j.transfers} 次` : '不用轉乘'}</span>
                  {j.walk_m > 0 && <span>步行 {fmtDistance(j.walk_m)}</span>}
                  {j.fare != null && <span className="jc-fare">{fmtFare(j.fare, j.fare_partial)}</span>}
                  {j.legs.some((l) => l.realtime && l.realtime.delay > 0) && <span className="jc-late">有誤點</span>}
                </span>
                {tags[j.id] && (
                  <span className="jc-tags">
                    {tags[j.id].map((t) => <span key={t} className="tag">{t}</span>)}
                  </span>
                )}
              </button>
            </li>
          ))}
        </ol>
      )}

      {journeys.length > 0 && query.timeMode !== 'arrive' && (
        <button type="button" className="btn-quiet more-btn" onClick={onLater} disabled={loadingMore}>
          {loadingMore ? '查詢中…' : '看更晚的班次'}
        </button>
      )}
      <p className="fineprint">班次、票價依 TDX 公共運輸旅運規劃，實際以各營運單位公告為準。</p>
    </section>
  );
}
