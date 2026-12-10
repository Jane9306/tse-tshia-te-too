// 即時車輛：開著的圖層定時向後端要資料；切到別的分頁就暫停，節省 TDX 次數
import { useEffect, useState } from 'react';
import { api, StillLoading } from '../api';
import type { LiveId, LiveState } from '../types';

const EVERY: Record<LiveId, number> = { bus: 30, bike: 60, metro: 15, tra: 15, thsr: 15 }; // 秒
const PER_CITY: LiveId[] = ['bus', 'bike', 'metro'];
const LOADING_RETRY = 15;

const blank = (): LiveState => ({ data: null, updated: null, error: null, loading: null });
export const emptyLive = (): Record<LiveId, LiveState> =>
  ({ bus: blank(), metro: blank(), tra: blank(), thsr: blank(), bike: blank() });

export function useLive(on: Set<LiveId>, city: string) {
  const [state, setState] = useState<Record<LiveId, LiveState>>(emptyLive);
  const [visible, setVisible] = useState(() => !document.hidden);
  const key = [...on].sort().join(',');

  useEffect(() => {
    const onVis = () => setVisible(!document.hidden);
    document.addEventListener('visibilitychange', onVis);
    return () => document.removeEventListener('visibilitychange', onVis);
  }, []);

  // 換縣市：清掉跟縣市有關的圖層
  useEffect(() => {
    setState((s) => ({ ...s, ...Object.fromEntries(PER_CITY.map((id) => [id, blank()])) }));
  }, [city]);

  useEffect(() => {
    if (!visible) return;
    let stopped = false;
    const timers: number[] = [];
    const ids = key ? (key.split(',') as LiveId[]) : [];

    async function tick(id: LiveId) {
      let wait = EVERY[id];
      try {
        const data = await api.live(id, city);
        if (stopped) return;
        const loading = data.loading?.length ? `${data.loading.join('、')}下載中` : null;
        if (loading) wait = Math.min(wait, LOADING_RETRY);
        setState((s) => ({ ...s, [id]: { data, updated: new Date(), error: null, loading } }));
      } catch (err) {
        if (stopped) return;
        if (err instanceof StillLoading) {
          wait = LOADING_RETRY;
          setState((s) => ({ ...s, [id]: { ...s[id], error: null, loading: err.message } }));
        } else {
          setState((s) => ({ ...s, [id]: { ...s[id], error: (err as Error).message, loading: null } }));
        }
      }
      if (!stopped) timers.push(window.setTimeout(() => tick(id), wait * 1000));
    }

    ids.forEach((id) => tick(id));
    return () => {
      stopped = true;
      timers.forEach(clearTimeout);
    };
  }, [key, city, visible]);

  return state;
}
