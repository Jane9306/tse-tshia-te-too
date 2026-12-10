// 查詢表單：出發地、目的地、時間，加上常用地點和最近搜尋
import type { FormEvent } from 'react';
import { PlaceInput } from './PlaceInput';
import { toLocalInput } from '../lib/format';
import type { Favorite, Place, TimeMode } from '../types';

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

  return (
    <form className="search" onSubmit={submit} aria-label="查詢行程">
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

      <button type="submit" className="btn-primary search-btn" disabled={!canSearch}>
        {p.busy ? '查詢中…' : '搜尋行程'}
      </button>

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
