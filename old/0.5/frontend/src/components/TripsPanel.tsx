// 行程分頁：儲存的行程，以及常用地點（住家、學校……）
import { useEffect, useState } from 'react';
import { PlaceInput } from './PlaceInput';
import { FavIcon } from './SearchPanel';
import { Ribbon } from './Ribbon';
import { fmtDay, fmtDuration, fmtTime } from '../lib/format';
import type { Favorite, Place, SavedTrip } from '../types';

interface Props {
  trips: SavedTrip[];
  onOpen: (trip: SavedTrip) => void;
  onDelete: (id: string) => void;
  favorites: Favorite[];
  setFavorite: (key: string, place: Place | null) => void;
  addFavorite: (label: string) => void;
  removeFavorite: (key: string) => void;
  focusFavorites: boolean;
}

export function TripsPanel(p: Props) {
  const [newLabel, setNewLabel] = useState('');
  useEffect(() => {
    if (p.focusFavorites) document.getElementById('favorites')?.focus();
  }, [p.focusFavorites]);
  const now = Date.now();
  const upcoming = p.trips.filter((t) => !t.journey.arrive || new Date(t.journey.arrive).getTime() >= now);
  const past = p.trips.filter((t) => t.journey.arrive && new Date(t.journey.arrive).getTime() < now);

  const tripItem = (t: SavedTrip) => (
    <li key={t.id} className="trip">
      <button type="button" className="trip-open" onClick={() => p.onOpen(t)}>
        <span className="trip-route">{t.from.name}<span className="trip-to">到</span>{t.to.name}</span>
        <span className="trip-when">
          {fmtDay(t.journey.depart)} {fmtTime(t.journey.depart)}–{fmtTime(t.journey.arrive)}
          <span className="muted">　{fmtDuration(t.journey.duration)}</span>
        </span>
        <Ribbon journey={t.journey} />
      </button>
      <button type="button" className="icon-btn" aria-label={`刪除 ${t.from.name} 到 ${t.to.name} 的行程`} onClick={() => p.onDelete(t.id)}>
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 4h10M6 4V2.5h4V4M4.5 4l.7 9.5h5.6l.7-9.5" /></svg>
      </button>
    </li>
  );

  return (
    <section className="trips" aria-labelledby="trips-title">
      <h2 id="trips-title" className="panel-title">我的行程</h2>
      {p.trips.length === 0 ? (
        <div className="empty">
          <p>還沒有儲存的行程。</p>
          <p className="muted">查詢行程後，在行程詳細裡按「儲存行程」，就會出現在這裡，沒網路也看得到。</p>
        </div>
      ) : (
        <>
          {upcoming.length > 0 && <ul className="trip-list">{upcoming.map(tripItem)}</ul>}
          {past.length > 0 && (
            <>
              <h3 className="sub-title">已經結束</h3>
              <ul className="trip-list is-past">{past.map(tripItem)}</ul>
            </>
          )}
        </>
      )}

      <h2 className="panel-title" id="favorites" tabIndex={-1}>常用地點</h2>
      <p className="muted">設定好之後，在查詢頁點一下就能填入。</p>
      <ul className="fav-list">
        {p.favorites.map((f) => (
          <li key={f.key} className="fav-edit">
            <span className="fav-label"><FavIcon k={f.key} />{f.label}</span>
            <PlaceInput label={f.label} marker="destination" value={f.place} favorites={[]}
              onChange={(place) => place && p.setFavorite(f.key, place)} placeholder={`搜尋${f.label}的位置`} />
            {!['home', 'school'].includes(f.key) && (
              <button type="button" className="icon-btn" aria-label={`刪除常用地點 ${f.label}`} onClick={() => p.removeFavorite(f.key)}>
                <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" /></svg>
              </button>
            )}
          </li>
        ))}
      </ul>
      <form className="fav-add" onSubmit={(e) => {
        e.preventDefault();
        if (newLabel.trim()) {
          p.addFavorite(newLabel.trim().slice(0, 8));
          setNewLabel('');
        }
      }}>
        <label className="visually-hidden" htmlFor="fav-new">新增常用地點的名稱</label>
        <input id="fav-new" type="text" placeholder="新增常用地點，例如 打工、社團" value={newLabel}
          onChange={(e) => setNewLabel(e.target.value)} maxLength={8} />
        <button type="submit" className="btn-secondary" disabled={!newLabel.trim()}>新增</button>
      </form>
    </section>
  );
}
