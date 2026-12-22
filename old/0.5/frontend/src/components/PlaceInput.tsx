// 地點輸入框：邊打字邊找車站；按 Enter 或選「搜尋地址或地標」才去查地址、地標
import { useEffect, useId, useRef, useState } from 'react';
import type { KeyboardEvent as ReactKeyboardEvent, PointerEvent as ReactPointerEvent } from 'react';
import { api, StillLoading } from '../api';
import { HUB_COLOR, PLACE_KIND_LABEL, modeInfo } from '../lib/modes';
import { fmtDistance } from '../lib/format';
import type { Favorite, Place } from '../types';

interface Props {
  label: string;
  marker: 'origin' | 'destination';
  value: Place | null;
  onChange: (place: Place | null) => void;
  favorites: Favorite[];
  placeholder?: string;
}

type Item =
  | { type: 'here' }
  | { type: 'place'; place: Place; note?: string }
  | { type: 'geocode'; text: string };

const KIND_GLYPH: Record<string, string> = { place: '地', here: '我', pin: '點' };

export function placeGlyph(kind: string) {
  if (kind === 'hub') return { glyph: '轉', color: HUB_COLOR, ink: '#FFFFFF' };
  if (KIND_GLYPH[kind]) return { glyph: KIND_GLYPH[kind], color: '#4C5D66', ink: '#FFFFFF' };
  const info = modeInfo(kind);
  return { glyph: info.glyph, color: info.color, ink: info.ink };
}

export function placeDetail(p: Place): string {
  const parts = [PLACE_KIND_LABEL[p.kind] && p.kind !== 'place' ? (p.operator || PLACE_KIND_LABEL[p.kind]) : p.operator];
  if (p.lines?.length) parts.push(p.lines.join('、'));
  if (p.distance != null) parts.push(fmtDistance(p.distance));
  return parts.filter(Boolean).join('　');
}

export function PlaceInput({ label, marker, value, onChange, favorites, placeholder }: Props) {
  const id = useId();
  const [text, setText] = useState(value?.name ?? '');
  const [open, setOpen] = useState(false);
  const [items, setItems] = useState<Item[]>([]);
  const [active, setActive] = useState(-1);
  const [message, setMessage] = useState('');
  const abort = useRef<AbortController | null>(null);
  const box = useRef<HTMLDivElement>(null);

  // 外面換了地點（例如交換起訖點、從地圖選點），輸入框跟著改
  useEffect(() => {
    setText(value?.name ?? '');
  }, [value]);

  const favoriteItems = (t: string): Item[] =>
    favorites
      .filter((f) => f.place && (!t || f.label.includes(t) || f.place.name.includes(t)))
      .map((f) => ({ type: 'place', place: f.place as Place, note: f.label }));

  // 邊打字邊找車站（停下來 0.25 秒才查）
  useEffect(() => {
    if (!open) return;
    const t = text.trim();
    if (value && t === value.name) return;
    abort.current?.abort();
    if (!t) {
      setItems([{ type: 'here' }, ...favoriteItems('')]);
      setMessage('');
      return;
    }
    const controller = new AbortController();
    abort.current = controller;
    const timer = setTimeout(async () => {
      try {
        const res = await api.searchPlaces(t, false, controller.signal);
        if (controller.signal.aborted) return;
        const found: Item[] = res.places.map((place) => ({ type: 'place', place }));
        setItems([...favoriteItems(t), ...found, ...(t.length >= 2 ? [{ type: 'geocode', text: t } as Item] : [])]);
        setMessage(found.length ? '' : '車站裡找不到，可以按 Enter 查地址或地標');
      } catch (err) {
        if (controller.signal.aborted) return;
        setItems(t.length >= 2 ? [{ type: 'geocode', text: t }] : []);
        setMessage(err instanceof StillLoading ? '車站資料還在下載，可以先查地址或地標' : (err as Error).message);
      }
      setActive(-1);
    }, 250);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [text, open]);

  // 點輸入框外面就收起清單
  useEffect(() => {
    const onDown = (e: PointerEvent) => {
      if (box.current && !box.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('pointerdown', onDown);
    return () => document.removeEventListener('pointerdown', onDown);
  }, []);

  async function geocode(t: string) {
    abort.current?.abort();
    setMessage(`正在查「${t}」…`);
    setItems([]);
    try {
      const res = await api.searchPlaces(t, true);
      const found: Item[] = res.places.map((place) => ({ type: 'place', place }));
      setItems(found);
      setMessage(found.length ? '' : `找不到「${t}」。換個說法，或在地圖上長按選點`);
    } catch (err) {
      setMessage(err instanceof StillLoading ? '資料還在下載，稍等一下再試' : (err as Error).message);
    }
    setActive(-1);
  }

  function locate() {
    if (!('geolocation' in navigator)) {
      setMessage('這個瀏覽器不能定位');
      return;
    }
    setMessage('正在取得目前位置…');
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        choose({ id: 'here', name: '目前位置', kind: 'here', lat: pos.coords.latitude, lon: pos.coords.longitude });
      },
      (err) => {
        setMessage(err.code === err.PERMISSION_DENIED
          ? '沒有定位權限。請在瀏覽器設定允許定位，或直接輸入地點'
          : '定位失敗，請直接輸入地點（定位需要 https 網址）');
      },
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
    );
  }

  function choose(place: Place) {
    onChange(place);
    setText(place.name);
    setOpen(false);
    setMessage('');
  }

  function pick(item: Item) {
    if (item.type === 'here') locate();
    else if (item.type === 'geocode') geocode(item.text);
    else choose(item.place);
  }

  function onKeyDown(e: ReactKeyboardEvent<HTMLInputElement>) {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setOpen(true);
      setActive((i) => Math.min(items.length - 1, i + 1));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActive((i) => Math.max(-1, i - 1));
    } else if (e.key === 'Enter') {
      e.preventDefault();
      if (active >= 0 && items[active]) pick(items[active]);
      else if (text.trim().length >= 2) geocode(text.trim());
    } else if (e.key === 'Escape') {
      setOpen(false);
    }
  }

  const listId = `${id}-list`;
  return (
    <div className={`place-input is-${marker}`} ref={box}>
      <label htmlFor={`${id}-input`} className="visually-hidden">{label}</label>
      <span className="place-dot" aria-hidden="true" />
      <input
        id={`${id}-input`}
        type="text"
        role="combobox"
        aria-expanded={open && (items.length > 0 || !!message)}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={active >= 0 ? `${id}-opt-${active}` : undefined}
        autoComplete="off"
        enterKeyHint="search"
        placeholder={placeholder ?? label}
        value={text}
        onChange={(e) => {
          setText(e.target.value);
          setOpen(true);
          if (value) onChange(null);
        }}
        onFocus={(e) => {
          setOpen(true);
          e.target.select();
        }}
        onKeyDown={onKeyDown}
      />
      {text && (
        <button type="button" className="place-clear" aria-label={`清除${label}`}
          onClick={() => { setText(''); onChange(null); setOpen(true); }}>
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" /></svg>
        </button>
      )}
      {open && (items.length > 0 || message) && (
        <div className="suggest">
          {message && <p className="suggest-msg" role="status">{message}</p>}
          <ul id={listId} role="listbox" aria-label={`${label}建議`}>
            {items.map((item, i) => {
              const optId = `${id}-opt-${i}`;
              const common = {
                id: optId, role: 'option' as const, 'aria-selected': i === active,
                className: `suggest-item${i === active ? ' is-active' : ''}`,
                onMouseEnter: () => setActive(i),
                onPointerDown: (e: ReactPointerEvent) => e.preventDefault(),
                onClick: () => pick(item),
              };
              if (item.type === 'here') {
                return (
                  <li key="here" {...common}>
                    <span className="kind-chip" style={{ background: '#1C2A32', color: '#fff' }} aria-hidden="true">我</span>
                    <span className="suggest-text"><span className="suggest-name">目前位置</span></span>
                  </li>
                );
              }
              if (item.type === 'geocode') {
                return (
                  <li key="geocode" {...common}>
                    <span className="kind-chip is-search" aria-hidden="true">
                      <svg viewBox="0 0 16 16"><circle cx="7" cy="7" r="4.5" /><path d="M10.5 10.5 14 14" /></svg>
                    </span>
                    <span className="suggest-text">
                      <span className="suggest-name">查地址或地標「{item.text}」</span>
                    </span>
                  </li>
                );
              }
              const g = placeGlyph(item.place.kind);
              return (
                <li key={`${item.note ?? ''}${item.place.id}`} {...common}>
                  <span className="kind-chip" style={{ background: g.color, color: g.ink }} aria-hidden="true">{g.glyph}</span>
                  <span className="suggest-text">
                    <span className="suggest-name">{item.note ? `${item.note}：${item.place.name}` : item.place.name}</span>
                    <span className="suggest-sub">{placeDetail(item.place)}</span>
                  </span>
                </li>
              );
            })}
          </ul>
        </div>
      )}
    </div>
  );
}
