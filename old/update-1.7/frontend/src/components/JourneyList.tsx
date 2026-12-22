// 行程比較（像 DB Navigator 的「連線」清單）：每個方案一張卡片，
// 大字的出發→抵達時間、即時誤點、總時間、轉乘次數、依時間比例的色帶、在哪裡上車和票價。
import { Ribbon } from './Ribbon';
import { fmtDay, fmtDistance, fmtDuration, fmtFare, fmtTime } from '../lib/format';
import { isQuiet, legTitle } from '../lib/modes';
import type { Journey, JourneyResponse, Leg, SearchQuery } from '../types';

interface Props {
  query: SearchQuery;
  response: JourneyResponse;
  selectedId: string | null;
  onSelect: (journey: Journey) => void;
  onLater: () => void;
  onEarlier?: () => void; // 第一班離現在太近時不給「更早」
  loadingMore: 'earlier' | 'later' | null;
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

const isRide = (l: Leg) => !isQuiet(l.mode);
const plus = (iso: string | null, minutes: number) => (iso ? new Date(new Date(iso).getTime() + minutes * 60000).toISOString() : null);

/** 時間底下的即時時間（像 DB Navigator：準點綠色、誤點紅色）；沒有即時資料就不顯示 */
function RtTime({ iso, delay }: { iso: string | null; delay: number | null | undefined }) {
  if (delay == null || !iso) return <span className="rt-time" />;
  return (
    <span className={`rt-time ${delay > 0 ? 'is-late' : 'is-ok'}`} title={delay > 0 ? `誤點 ${delay} 分` : '準點'}>
      {fmtTime(plus(iso, delay))}
    </span>
  );
}

function JourneyCard({ j, selected, tags, onSelect }: { j: Journey; selected: boolean; tags?: string[]; onSelect: () => void }) {
  const rides = j.legs.filter(isRide);
  const board = rides[0];
  const firstDelay = board?.realtime?.delay;
  const lastDelay = rides[rides.length - 1]?.realtime?.delay;
  const late = rides.some((l) => (l.realtime?.delay ?? 0) > 0);
  return (
    <button type="button" className={`journey-card${selected ? ' is-selected' : ''}`} onClick={onSelect}
      aria-label={`${fmtTime(j.depart)} 出發，${fmtTime(j.arrive)} 抵達，共 ${fmtDuration(j.duration)}，轉乘 ${j.transfers} 次${late ? '，有誤點' : ''}`}>
      <span className="jc-top">
        <span className="jc-time">
          <b>{fmtTime(j.depart)}</b>
          <RtTime iso={j.depart} delay={firstDelay} />
        </span>
        <svg className="jc-arrow" viewBox="0 0 20 10" aria-hidden="true"><path d="M1 5h17M14 1l4 4-4 4" /></svg>
        <span className="jc-time">
          <b>{fmtTime(j.arrive)}</b>
          <RtTime iso={j.arrive} delay={lastDelay} />
        </span>
        <span className="jc-right">
          <span className="jc-duration">{fmtDuration(j.duration)}</span>
          <span className="jc-transfers">{j.transfers ? `轉乘 ${j.transfers} 次` : '直達'}</span>
        </span>
      </span>
      <Ribbon journey={j} />
      <span className="jc-bottom">
        <span className="jc-board">
          <span>{board ? <>{fmtTime(board.from.time)} 在 <b>{board.from.name || '起點'}</b> {board.mode === 'bike' ? '借 YouBike' : `搭 ${legTitle(board)}`}</> : '全程步行'}</span>
          {j.walk_m > 0 && <span className="jc-walk">步行 {fmtDistance(j.walk_m)}</span>}
        </span>
        {j.fare != null && <span className="jc-fare">{fmtFare(j.fare, j.fare_partial)}</span>}
      </span>
      {(tags || late || j.labels?.length) && (
        <span className="jc-tags">
          {j.labels?.map((t) => (t === 'Google'
            ? <span key={t} className="tag is-google" title="這個方案是 Google 路線規劃給的">Google</span>
            : <span key={t} className="tag is-multi" title="TDX 沒給這種搭法，是我們把「到車站」和「車站到目的地」組起來的">{t}</span>))}
          {late && <span className="tag is-late">有誤點</span>}
          {tags?.map((t) => <span key={t} className="tag">{t}</span>)}
        </span>
      )}
    </button>
  );
}

export function JourneyList({ query, response, selectedId, onSelect, onLater, onEarlier, loadingMore }: Props) {
  const { journeys } = response;
  const tags = badges(journeys);
  const showMore = journeys.length > 0;
  return (
    <section className="results" aria-labelledby="results-title">
      <h2 id="results-title" className="visually-hidden">{query.from.name} 到 {query.to.name} 的行程</h2>

      {showMore && onEarlier && (
        <button type="button" className="page-btn" onClick={onEarlier} disabled={!!loadingMore}>
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 10l4-4 4 4" /></svg>
          {loadingMore === 'earlier' ? '查詢中…' : '更早的班次'}
        </button>
      )}

      {journeys.length === 0 ? (
        <div className="empty card">
          <p>這個時間找不到可以搭的方案。</p>
          <p className="muted">{response.warnings[0] ?? '試試看換個出發時間，或選離車站近一點的起訖點。'}</p>
        </div>
      ) : (
        <ol className="journey-list">
          {journeys.map((j, i) => {
            const day = fmtDay(j.depart);
            const prevDay = i > 0 ? fmtDay(journeys[i - 1].depart) : null;
            return (
              <li key={j.id}>
                {day !== prevDay && <p className="day-sep">{day}</p>}
                <JourneyCard j={j} selected={j.id === selectedId} tags={tags[j.id]} onSelect={() => onSelect(j)} />
              </li>
            );
          })}
        </ol>
      )}

      {showMore && (
        <button type="button" className="page-btn" onClick={onLater} disabled={!!loadingMore}>
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 6l4 4 4-4" /></svg>
          {loadingMore === 'later' ? '查詢中…' : '更晚的班次'}
        </button>
      )}
      {journeys.length > 0 && response.warnings.length > 0 && <p className="fineprint">{response.warnings.join('；')}</p>}
      <p className="fineprint">班次、票價依 TDX 公共運輸旅運規劃{journeys.some((j) => j.source === 'google') ? '與 Google 地圖' : ''}，實際以各營運單位公告為準。</p>
    </section>
  );
}
