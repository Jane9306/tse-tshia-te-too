// 查詢表單：出發地、目的地、時間，加上常用地點和最近搜尋
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ALL_MODES, DEFAULT_OPTIONS } from '../api';
import { modeInfo } from '../lib/modes';
import { isVehicleMode, VehicleGlyph } from './VehicleGlyph';
import { PlaceInput } from './PlaceInput';
import { fmtDay, fmtTime, toLocalInput } from '../lib/format';
import type { Favorite, Place, SearchOptions, SearchQuery, TimeMode } from '../types';

export interface RecentSearch {
  from: Place;
  to: Place;
  at: string;
}

interface Props {
  from: Place | null;
  to: Place | null;
  setFrom: (p: Place | null) => void;
  setTo: (p: Place | null) => void;
  timeMode: TimeMode;
  setTimeMode: (m: TimeMode) => void;
  when: string;
  setWhen: (w: string) => void;
  favorites: Favorite[];
  recent: RecentSearch[];
  onSearch: () => void;
  onPickRecent: (r: RecentSearch) => void;
  onEditFavorites: () => void;
  busy: boolean;
  compact: boolean; // 已經有結果時，常用地點和最近搜尋收起來
  summary: SearchQuery | null; // 有值時只顯示一行摘要（從哪到哪、什麼時候），按「修改」才展開表單
  onEdit: () => void;
  options: SearchOptions;
  setOptions: (o: SearchOptions) => void;
}

/** TDX 運具代碼 → 畫面上的名稱和顏色 */
const MODE_CODES: Record<number, string> = { 3: 'thsr', 4: 'tra', 6: 'metro', 7: 'lightrail', 5: 'bus', 8: 'ferry', 9: 'cable' };
const TRANSFER_CHOICES = [0, 3, 5, 10];

/** 選項的一句話摘要，例如「不搭高鐵、公車・頭尾騎 YouBike・轉乘至少 5 分」；全部預設就回傳空字串 */
export function optionsText(o?: SearchOptions): string {
  if (!o) return '';
  const parts: string[] = [];
  const off = ALL_MODES.filter((m) => !o.modes.includes(m)).map((m) => modeInfo(MODE_CODES[m]).label);
  if (off.length) parts.push(`不搭${off.join('、')}`);
  if (o.bike) parts.push('頭尾騎 YouBike');
  if (o.minTransfer) parts.push(`轉乘至少 ${o.minTransfer} 分`);
  return parts.join('・');
}

function OptionsBox({ options, setOptions }: { options: SearchOptions; setOptions: (o: SearchOptions) => void }) {
  const [open, setOpen] = useState(false);
  const summary = optionsText(options);
  const toggleMode = (m: number) => {
    const has = options.modes.includes(m);
    if (has && options.modes.length === 1) return; // 至少要留一種
    setOptions({ ...options, modes: has ? options.modes.filter((x) => x !== m) : [...options.modes, m] });
  };
  return (
    <div className="opts">
      <button type="button" className="opts-toggle" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 4h7M12 4h2M2 12h2M7 12h7" /><circle cx="10.5" cy="4" r="1.6" /><circle cx="5.5" cy="12" r="1.6" /></svg>
        <span>選項</span>
        <span className="opts-sum">{summary || '全部交通工具'}</span>
      </button>
      {open && (
        <div className="opts-body">
          <p className="opts-label">交通工具</p>
          <div className="opts-modes">
            {ALL_MODES.map((m) => {
              const kind = MODE_CODES[m];
              const info = modeInfo(kind);
              const on = options.modes.includes(m);
              return (
                <button key={m} type="button" className="mode-chip" aria-pressed={on} onClick={() => toggleMode(m)}
                  style={{ ['--c' as string]: info.color, ['--ci' as string]: info.ink }}>
                  {isVehicleMode(kind) && <VehicleGlyph kind={kind} ink={on ? info.ink : info.color} bg={on ? info.color : 'var(--panel)'} height={10} />}
                  {info.label}
                </button>
              );
            })}
          </div>
          <label className="opts-check">
            <input type="checkbox" checked={options.bike} onChange={(e) => setOptions({ ...options, bike: e.target.checked })} />
            <span>頭尾兩段騎 YouBike</span>
          </label>
          <label className="opts-row">
            <span>轉乘至少留</span>
            <select value={options.minTransfer} onChange={(e) => setOptions({ ...options, minTransfer: Number(e.target.value) })}>
              {TRANSFER_CHOICES.map((m) => <option key={m} value={m}>{m ? `${m} 分鐘` : '不限'}</option>)}
            </select>
          </label>
          {summary && <button type="button" className="link-btn opts-reset" onClick={() => setOptions(DEFAULT_OPTIONS)}>恢復預設</button>}
        </div>
      )}
    </div>
  );
}

/** 摘要上的時間：「現在出發」「今天 08:30 出發」「明天 09:00 前抵達」 */
export function whenText(q: SearchQuery): string {
  if (q.timeMode === 'now') return '現在出發';
  const d = new Date(q.when);
  if (Number.isNaN(d.getTime())) return '';
  const iso = d.toISOString();
  return `${fmtDay(iso)} ${fmtTime(iso)} ${q.timeMode === 'arrive' ? '前抵達' : '出發'}`;
}

function SearchSummary({ q, onEdit }: { q: SearchQuery; onEdit: () => void }) {
  return (
    <div className="search-sum">
      <div className="search-sum-text">
        <p className="search-sum-route">
          <span>{q.from.name}</span>
          <svg viewBox="0 0 20 10" aria-label="到"><path d="M1 5h17M14 1l4 4-4 4" /></svg>
          <span>{q.to.name}</span>
        </p>
        <p className="search-sum-when">{[whenText(q), optionsText(q.options)].filter(Boolean).join('・')}</p>
      </div>
      <button type="button" className="btn-secondary" onClick={onEdit}>
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M10.5 2.5l3 3L6 13H3v-3z" /></svg>
        修改
      </button>
    </div>
  );
}

const TIME_MODES: { id: TimeMode; label: string }[] = [
  { id: 'now', label: '現在出發' },
  { id: 'depart', label: '指定出發' },
  { id: 'arrive', label: '指定抵達' },
];

export function SearchPanel(p: Props) {
  const canSearch = !!p.from && !!p.to && !p.busy;

  function submit(e: FormEvent) {
    e.preventDefault();
    if (canSearch) p.onSearch();
  }

  function swap() {
    const f = p.from;
    p.setFrom(p.to);
    p.setTo(f);
  }

  function useFavorite(fav: Favorite) {
    if (!fav.place) {
      p.onEditFavorites();
      return;
    }
    if (!p.from) p.setFrom(fav.place);
    else p.setTo(fav.place);
  }

  if (p.summary) return <SearchSummary q={p.summary} onEdit={p.onEdit} />;

  return (
    <form className="search" onSubmit={submit} aria-label="查詢行程">
      <div className="search-card">
      <div className="od">
        <div className="od-inputs">
          <PlaceInput label="出發地" marker="origin" value={p.from} onChange={p.setFrom} favorites={p.favorites}
            placeholder="出發地：車站、地址或地標" />
          <PlaceInput label="目的地" marker="destination" value={p.to} onChange={p.setTo} favorites={p.favorites}
            placeholder="目的地" />
        </div>
        <button type="button" className="swap-btn" onClick={swap} aria-label="交換出發地和目的地">
          <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M6 3v14M6 3 3 6M6 3l3 3M14 17V3M14 17l-3-3M14 17l3-3" /></svg>
        </button>
      </div>

      <fieldset className="time-row">
        <legend className="visually-hidden">出發時間</legend>
        <div className="seg" role="radiogroup" aria-label="時間">
          {TIME_MODES.map((m) => (
            <button key={m.id} type="button" role="radio" aria-checked={p.timeMode === m.id}
              className={p.timeMode === m.id ? 'is-on' : ''}
              onClick={() => {
                p.setTimeMode(m.id);
                if (m.id !== 'now' && !p.when) p.setWhen(toLocalInput(new Date(Date.now() + 15 * 60000)));
              }}>
              {m.label}
            </button>
          ))}
        </div>
        {p.timeMode !== 'now' && (
          <label className="when">
            <span className="visually-hidden">{p.timeMode === 'arrive' ? '抵達時間' : '出發時間'}</span>
            <input type="datetime-local" value={p.when} onChange={(e) => p.setWhen(e.target.value)} required />
          </label>
        )}
      </fieldset>

      <OptionsBox options={p.options} setOptions={p.setOptions} />

      <button type="submit" className="btn-primary search-btn" disabled={!canSearch}>
        {p.busy ? '查詢中…' : '搜尋行程'}
      </button>
      </div>

      {!p.compact && (
        <div className="shortcuts">
          <div className="fav-row" aria-label="常用地點">
            {p.favorites.map((f) => (
              <button key={f.key} type="button" className={`fav-chip${f.place ? '' : ' is-empty'}`} onClick={() => useFavorite(f)}
                title={f.place ? f.place.name : `設定${f.label}`}>
                <FavIcon k={f.key} />
                <span>{f.label}</span>
                {!f.place && <span className="fav-set">設定</span>}
              </button>
            ))}
          </div>
          {p.recent.length > 0 && (
            <div className="recent">
              <h3>最近搜尋</h3>
              <ul>
                {p.recent.slice(0, 5).map((r) => (
                  <li key={`${r.from.id}-${r.to.id}`}>
                    <button type="button" onClick={() => p.onPickRecent(r)}>
                      <span>{r.from.name}</span>
                      <svg viewBox="0 0 20 10" aria-label="到"><path d="M1 5h17M14 1l4 4-4 4" /></svg>
                      <span>{r.to.name}</span>
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>
      )}
    </form>
  );
}

export function FavIcon({ k }: { k: string }) {
  if (k === 'home') {
    return <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 8 8 2.5 14 8M4 7v6.5h3V10h2v3.5h3V7" /></svg>;
  }
  if (k === 'school') {
    return <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M1 6l7-3.5L15 6 8 9.5zM4 7.5V11c1 1.2 2.4 1.8 4 1.8s3-.6 4-1.8V7.5" /></svg>;
  }
  return <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 14s5-4.6 5-8.2A5 5 0 0 0 3 5.8C3 9.4 8 14 8 14z" /><circle cx="8" cy="6" r="1.8" /></svg>;
}
