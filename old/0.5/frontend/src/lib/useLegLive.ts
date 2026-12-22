// 行程詳細：每 60 秒向後端要一次每一段的即時資訊（公車到站、捷運下一班、臺鐵誤點、YouBike 車數）
import { useEffect, useState } from 'react';
import { api } from '../api';
import type { Alert, Journey, LegLive } from '../types';

const LIVE_MODES = new Set(['bus', 'metro', 'lightrail', 'tra', 'bike']);
const EVERY = 60;

/** 只有「快要出發或正在路上」的行程才查即時資訊；明天的行程查了也沒意義，還會浪費 TDX 次數 */
export function isCurrent(journey: Journey, now = Date.now()): boolean {
  const start = journey.depart ? new Date(journey.depart).getTime() : NaN;
  const end = journey.arrive ? new Date(journey.arrive).getTime() : start;
  if (Number.isNaN(start)) return false;
  return start - now < 2 * 3600 * 1000 && end - now > -30 * 60 * 1000;
}

export function useLegLive(journey: Journey | null) {
  const [live, setLive] = useState<(LegLive | null)[] | null>(null);
  const [alerts, setAlerts] = useState<Alert[]>([]);
  const [state, setState] = useState<'off' | 'loading' | 'ready' | 'error'>('off');

  useEffect(() => {
    setLive(null);
    setAlerts([]);
    if (!journey || !isCurrent(journey) || !journey.legs.some((l) => LIVE_MODES.has(l.mode))) {
      setState('off');
      return;
    }
    setState('loading');
    let stop = false;
    let timer = 0;
    const controller = new AbortController();
    async function tick() {
      if (!document.hidden) {
        try {
          const res = await api.legsLive(journey!.legs, controller.signal);
          if (stop) return;
          setLive(res.legs);
          setAlerts(res.alerts ?? []);
          setState('ready');
        } catch {
          if (!stop) setState((s) => (s === 'ready' ? s : 'error'));
        }
      }
      if (!stop) timer = window.setTimeout(tick, EVERY * 1000);
    }
    tick();
    return () => {
      stop = true;
      controller.abort();
      clearTimeout(timer);
    };
  }, [journey]);

  return { live, alerts, state };
}
