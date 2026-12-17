// 整個 App：左邊（手機是整頁）放查詢、行程、地圖設定，右邊（手機是上半部）放地圖
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactElement } from 'react';
import { api, DEFAULT_OPTIONS, StillLoading } from './api';
import { SearchPanel } from './components/SearchPanel';
import type { RecentSearch } from './components/SearchPanel';
import { JourneyList } from './components/JourneyList';
import { JourneyDetail } from './components/JourneyDetail';
import { MapView } from './components/MapView';
import type { Basemap } from './components/MapView';
import { LivePanel, nearestCity } from './components/LivePanel';
import { TripsPanel } from './components/TripsPanel';
import { StationBoard } from './components/StationBoard';
import { RouteSheet } from './components/RouteSheet';
import { useLive } from './lib/useLive';
import { useStored } from './lib/storage';
import { addMinutes, toLocalInput } from './lib/format';
import type { BoardRef, Favorite, Journey, JourneyResponse, LiveId, Place, RouteRef, SavedTrip, SearchOptions, SearchQuery, TimeMode } from './types';

type Tab = 'search' | 'map' | 'trips';

const DEFAULT_FAVORITES: Favorite[] = [
  { key: 'home', label: '住家', place: null },
  { key: 'school', label: '學校', place: null },
];

function useWide() {
  const query = '(min-width: 900px)';
  const [wide, setWide] = useState(() => matchMedia(query).matches);
  useEffect(() => {
    const mq = matchMedia(query);
    const on = (e: MediaQueryListEvent) => setWide(e.matches);
    mq.addEventListener('change', on);
    return () => mq.removeEventListener('change', on);
  }, []);
  return wide;
}

const NO_LIVE = new Set<LiveId>();

export default function App() {
  const wide = useWide();
  const [tab, setTab] = useState<Tab>('search');
  const [from, setFrom] = useState<Place | null>(null);
  const [to, setTo] = useState<Place | null>(null);
  const [timeMode, setTimeMode] = useState<TimeMode>('now');
  const [when, setWhen] = useState('');
  const [query, setQuery] = useState<SearchQuery | null>(null);
  const [response, setResponse] = useState<JourneyResponse | null>(null);
  const [busy, setBusy] = useState(false);
  const [loadingMore, setLoadingMore] = useState<'earlier' | 'later' | null>(null);
  const [editing, setEditing] = useState(false); // 有結果時，查詢表單收成一行摘要；按「修改」才展開
  const [googleOk, setGoogleOk] = useState(false);
  const [googleTilesOk, setGoogleTilesOk] = useState(true); // Google 底圖拿得到（Map Tiles API 有啟用）
  const [sheet, setSheet] = useState<RouteRef | null>(null); // 打開的路線動態／列車時刻表
  const [error, setError] = useState('');
  const [selected, setSelected] = useState<Journey | null>(null);
  const [mapOpen, setMapOpen] = useState(false); // 手機：行程詳細裡按「看地圖」
  const [notice, setNotice] = useState('');
  const [usage, setUsage] = useState('');
  const [dbNote, setDbNote] = useState('');
  const [focusFav, setFocusFav] = useState(false);
  const [boards, setBoards] = useState<BoardRef[]>([]); // 打開的看板（可以一層一層往下點，再按返回）
  const [focus, setFocus] = useState<Place | null>(null);
  const [detailed, setDetailed] = useState<Journey | null>(null); // 打開的行程換上詳細路線（公車線型、沿著鐵路）

  const [favorites, setFavorites] = useStored<Favorite[]>('favorites', DEFAULT_FAVORITES);
  const [trips, setTrips] = useStored<SavedTrip[]>('trips', []);
  const [recent, setRecent] = useStored<RecentSearch[]>('recent', []);
  const [liveList, setLiveList] = useStored<LiveId[]>('live-layers', ['bus', 'metro', 'tra', 'thsr']);
  const [city, setCity] = useStored('city', 'Taipei');
  const [basemap, setBasemap] = useStored<Basemap>('basemap', 'gray');
  const [showStations, setShowStations] = useStored('stations', true);
  const [options, setOptions] = useStored<SearchOptions>('search-options', DEFAULT_OPTIONS);

  const liveOn = useMemo(() => new Set(liveList), [liveList]);

  // 打開一個行程時，向後端要每一段的詳細路線；拿到之前地圖先用站點連線
  useEffect(() => {
    setDetailed(null);
    if (!selected) return;
    const controller = new AbortController();
    api.legShapes(selected.legs, controller.signal)
      .then((res) => {
        if (!res.geometry.some(Boolean)) return;
        setDetailed({ ...selected, legs: selected.legs.map((l, i) => (res.geometry[i] ? { ...l, geometry: res.geometry[i]! } : l)) });
      })
      .catch(() => { /* 補不到就用原本的線 */ });
    return () => controller.abort();
  }, [selected]);
  const mapVisible = wide || tab === 'map' || mapOpen;
  const live = useLive(mapVisible ? liveOn : NO_LIVE, city);

  const [nearby, setNearby] = useState<Place[]>([]);
  const [nearbyStatus, setNearbyStatus] = useState('');
  const center = useRef({ lat: 25.0418, lon: 121.5435 });

  // 後端狀態：有沒有金鑰、TDX 用量
  useEffect(() => {
    let stop = false;
    async function check() {
      try {
        const s = await api.status();
        if (stop) return;
        if (!s.tdx) setNotice('還沒設定 TDX 金鑰，所以查不到行程和車輛。照 README 把金鑰填進 .env，再重新啟動 docker compose。');
        const database = s.database as { state: string; step: string; done: number; total: number } | undefined;
        setDbNote(database?.state === '建置中'
          ? `車站資料庫建置中（${database.done}/${database.total}，${database.step}）。第一次大約 10 分鐘，建好之後就有車站圖層、轉乘站區和公車到站時間。`
          : '');
        setGoogleOk(!!s.google_maps);
        const calls = s.tdx_calls as { today: number; this_month: number } | undefined;
        if (calls) {
          setUsage(`TDX 用量：今天 ${calls.today} 次、本月 ${calls.this_month} 次（每分鐘上限 ${s.tdx_rate_per_minute} 次${s.tdx_queue ? `，排隊 ${s.tdx_queue} 筆` : ''}）`);
        }
      } catch {
        if (!stop) setNotice('連不到後端伺服器。請確認 docker compose up 還在執行。');
      }
    }
    check();
    const timer = window.setInterval(() => !document.hidden && check(), 60000);
    return () => {
      stop = true;
      clearInterval(timer);
    };
  }, []);

  // page：「更早」「更晚」按鈕；結果會併進目前的清單，依出發時間排好
  const runSearch = useCallback(async (q: SearchQuery, page?: { when: string; arriveBy: boolean; where: 'earlier' | 'later' }) => {
    const append = !!page;
    append ? setLoadingMore(page.where) : setBusy(true);
    setError('');
    if (!append) {
      setSelected(null);
      setMapOpen(false);
    }
    try {
      const res = await api.journeys(q, page);
      setQuery(q);
      setResponse((prev) => {
        if (!append || !prev) return res;
        const seen = new Set(prev.journeys.map((j) => j.id));
        const merged = [...prev.journeys, ...res.journeys.filter((j) => !seen.has(j.id))];
        merged.sort((a, b) => (a.depart ?? '').localeCompare(b.depart ?? '') || (a.arrive ?? '').localeCompare(b.arrive ?? ''));
        return { ...res, journeys: merged };
      });
      if (!append) {
        setEditing(false);
        setRecent((list) => [{ from: q.from, to: q.to, at: new Date().toISOString() },
          ...list.filter((r) => !(r.from.id === q.from.id && r.to.id === q.to.id))].slice(0, 8));
        setCity(nearestCity(q.from.lat, q.from.lon));
      }
    } catch (err) {
      setError(err instanceof StillLoading ? '路線規劃服務正在排隊，請稍等一下再按一次搜尋。' : (err as Error).message);
    } finally {
      setBusy(false);
      setLoadingMore(null);
    }
  }, [setRecent, setCity]);

  function search() {
    if (!from || !to) return;
    if (from.lat === to.lat && from.lon === to.lon) {
      setError('出發地和目的地是同一個地方。');
      return;
    }
    runSearch({ from, to, timeMode, when: when || toLocalInput(new Date()), options });
  }

  // 從行程中的某一站重新規劃（錯過車、前一班誤點時）：出發地換成那一站，時間是現在或預估抵達的時間
  function replan(place: Place, atIso?: string) {
    if (!query) return;
    const later = atIso && new Date(atIso).getTime() > Date.now() + 60000;
    const q: SearchQuery = { ...query, from: place, timeMode: later ? 'depart' : 'now', when: later ? toLocalInput(new Date(atIso!)) : toLocalInput(new Date()) };
    setFrom(place);
    setTimeMode(q.timeMode);
    if (later) setWhen(q.when);
    runSearch(q);
    window.scrollTo(0, 0);
  }

  function later() {
    if (!query || !response?.journeys.length) return;
    const lastDepart = response.journeys.map((j) => j.depart).filter(Boolean).sort().pop();
    if (lastDepart) runSearch(query, { when: addMinutes(lastDepart, 1), arriveBy: false, where: 'later' });
  }

  // 更早的班次：問「在最早那班抵達之前到」的方案
  function earlier() {
    if (!query || !response?.journeys.length) return;
    const firstArrive = response.journeys.map((j) => j.arrive).filter(Boolean).sort()[0];
    if (firstArrive) runSearch(query, { when: addMinutes(firstArrive, -1), arriveBy: true, where: 'earlier' });
  }
  const firstDepart = response?.journeys.map((j) => j.depart).filter(Boolean).sort()[0];
  const canEarlier = !!firstDepart && new Date(firstDepart).getTime() > Date.now() + 10 * 60000;

  function pickFromMap(role: 'from' | 'to', place: Place) {
    if (role === 'from') setFrom(place);
    else setTo(place);
    setSelected(null);
    setMapOpen(false);
    setBoards([]);
    setTab('search');
  }

  const openRoute = useCallback((ref: RouteRef) => {
    setSheet(ref);
    window.scrollTo(0, 0);
  }, []);

  const openBoard = useCallback((ref: BoardRef) => {
    setBoards((list) => (list[list.length - 1]?.id === ref.id ? list : [...list.filter((b) => b.id !== ref.id), ref].slice(-8)));
    window.scrollTo(0, 0);
  }, []);

  function closeBoard() {
    setBoards((list) => list.slice(0, -1));
    if (boards.length <= 1) setFocus(null);
  }

  async function findNearby() {
    setNearbyStatus('正在找附近的車站和站點…');
    try {
      const res = await api.nearby(center.current.lat, center.current.lon);
      setNearby(res.places);
      setNearbyStatus(res.places.length ? '' : '地圖中心 600 公尺內沒有車站或站點，移動地圖再試一次。');
    } catch (err) {
      setNearbyStatus(err instanceof StillLoading ? '車站資料還在下載，稍等一下再試。' : (err as Error).message);
    }
  }

  const savedIds = new Set(trips.map((t) => t.id));
  function toggleSave(j: Journey) {
    if (!query) return;
    setTrips((list) => (list.some((t) => t.id === j.id)
      ? list.filter((t) => t.id !== j.id)
      : [{ id: j.id, savedAt: new Date().toISOString(), from: query.from, to: query.to, journey: j }, ...list].slice(0, 50)));
  }

  function openTrip(t: SavedTrip) {
    const q: SearchQuery = { from: t.from, to: t.to, timeMode: 'depart', when: t.journey.depart ? toLocalInput(new Date(t.journey.depart)) : '' };
    setFrom(t.from);
    setTo(t.to);
    setQuery(q);
    setResponse({ journeys: [t.journey], query: {}, warnings: [], generated: t.savedAt });
    setSelected(t.journey);
    setTab('search');
  }

  function editFavorites() {
    setTab('trips');
    setFocusFav(true);
    setTimeout(() => setFocusFav(false), 100);
  }

  // Google 規劃的路線依規定要畫在 Google 地圖上：打開 Google 方案時換成 Google 底圖
  // （有金鑰的官方圖磚優先，拿不到就用課堂網址的 Google 圖磚）
  const googleView = selected?.source === 'google' && tab === 'search';
  const googleBase: Basemap = googleOk && googleTilesOk ? 'google' : 'gmap';
  const shown = detailed && detailed.id === selected?.id ? detailed : selected;
  const mapJourney = shown;

  const toggleLive = (id: LiveId) =>
    setLiveList((list) => (list.includes(id) ? list.filter((x) => x !== id) : [...list, id]));

  const tabs: { id: Tab; label: string; icon: ReactElement }[] = [
    { id: 'search', label: '查詢', icon: <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6" /><path d="M15 15l5.5 5.5" /></svg> },
    { id: 'map', label: '地圖', icon: <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6l6-2 6 2 6-2v14l-6 2-6-2-6 2z M9 4v14 M15 6v14" /></svg> },
    { id: 'trips', label: '行程', icon: <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-6-4-6 4z" /></svg> },
  ];

  return (
    <div className="app" data-tab={tab} data-map={mapVisible ? 'on' : 'off'} data-mapopen={mapOpen ? 'on' : 'off'}>
      <aside className="panel">
        <header className="brand">
          <span className="brand-mark" aria-hidden="true"><i /><i /><i /><i /><i /></span>
          <h1 className="brand-name">
            <span className="brand-tl" lang="nan-Latn-tailo">tse tshia te too</span>
            <span className="brand-zh">坐車地圖</span>
          </h1>
        </header>

        <nav className="tabbar" aria-label="主要功能">
          {tabs.map((t) => (
            <button key={t.id} type="button" className="tab" aria-current={tab === t.id ? 'page' : undefined}
              onClick={() => { setTab(t.id); setMapOpen(false); setBoards([]); setFocus(null); setSheet(null); }}>
              {t.icon}<span>{t.label}</span>
              {t.id === 'trips' && trips.length > 0 && <span className="tab-count">{trips.length}</span>}
            </button>
          ))}
        </nav>

        {notice && <p className="notice" role="alert">{notice}</p>}

        <div className={`panel-body${!sheet && boards.length === 0 && tab === 'search' ? ' is-cards' : ''}`}>
          {sheet && <RouteSheet target={sheet} onBack={() => setSheet(null)} />}
          {!sheet && boards.length > 0 && (
            <StationBoard target={boards[boards.length - 1]} canBack={boards.length > 1} onBack={closeBoard}
              onOpen={openBoard} onPick={pickFromMap} onLoaded={setFocus} />
          )}
          {!sheet && boards.length === 0 && tab === 'search' && (selected && query ? (
            <JourneyDetail journey={selected} query={query} saved={savedIds.has(selected.id)} onReplan={replan} onRoute={openRoute}
              onToggleSave={() => toggleSave(selected)} onBack={() => { setSelected(null); setMapOpen(false); }}
              onShowMap={wide ? undefined : () => setMapOpen(true)} onOpenBoard={openBoard} />
          ) : (
            <>
              <SearchPanel from={from} to={to} setFrom={setFrom} setTo={setTo} timeMode={timeMode} setTimeMode={setTimeMode}
                when={when} setWhen={setWhen} favorites={favorites} recent={recent} onSearch={search}
                onPickRecent={(r) => { setFrom(r.from); setTo(r.to); }} onEditFavorites={editFavorites}
                busy={busy} compact={!!response} summary={response && query && !editing && !busy ? query : null}
                options={options} setOptions={setOptions}
                onEdit={() => setEditing(true)} />
              {error && <p className="error" role="alert">{error}</p>}
              {busy && <p className="muted searching" role="status">正在規劃行程…</p>}
              {response && query && !busy && (
                <JourneyList query={query} response={response} selectedId={null}
                  onSelect={(j) => { setSelected(j); window.scrollTo(0, 0); }}
                  onLater={later} onEarlier={canEarlier ? earlier : undefined} loadingMore={loadingMore} />
              )}
              {!response && !busy && !error && recent.length === 0 && (
                <p className="hint">輸入出發地和目的地，例如「公館」到「臺中車站」。也可以在地圖上點一下，選「從這裡出發」或「到這裡」。</p>
              )}
            </>
          ))}
          {!sheet && boards.length === 0 && tab === 'map' && (
            <LivePanel liveOn={liveOn} toggle={toggleLive} live={live} city={city} setCity={setCity}
              basemap={basemap} setBasemap={setBasemap} googleOk={googleOk} nearby={nearby} nearbyStatus={nearbyStatus}
              onFindNearby={findNearby} onPick={pickFromMap} onBoard={openBoard} usage={usage}
              showStations={showStations} toggleStations={() => setShowStations((v) => !v)} dbNote={dbNote} />
          )}
          {!sheet && boards.length === 0 && tab === 'trips' && (
            <TripsPanel trips={trips} onOpen={openTrip} onDelete={(id) => setTrips((l) => l.filter((t) => t.id !== id))}
              favorites={favorites} focusFavorites={focusFav}
              setFavorite={(key, place) => setFavorites((l) => l.map((f) => (f.key === key ? { ...f, place } : f)))}
              addFavorite={(label) => setFavorites((l) => [...l, { key: `custom-${Date.now()}`, label, place: null }])}
              removeFavorite={(key) => setFavorites((l) => l.filter((f) => f.key !== key))} />
          )}
        </div>
      </aside>

      <main className="map-wrap" aria-hidden={!mapVisible}>
        <MapView journey={tab === 'search' && mapJourney ? mapJourney : null} from={tab === 'search' ? from : null} to={tab === 'search' ? to : null}
          live={live} liveOn={liveOn} city={city} nearby={tab === 'map' ? nearby : []} basemap={googleView ? googleBase : basemap} onRoute={openRoute}
          showStations={showStations} focus={boards.length ? focus : null}
          onPick={pickFromMap} onBoard={openBoard} onMoveEnd={(c) => { center.current = c; }}
          onBasemapError={(msg) => { setNotice(msg); if (googleView) setGoogleTilesOk(false); else setBasemap('gray'); }} />
        {mapOpen && (
          <button type="button" className="map-close" onClick={() => setMapOpen(false)}>
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" /></svg>
            收起地圖
          </button>
        )}
      </main>
    </div>
  );
}
