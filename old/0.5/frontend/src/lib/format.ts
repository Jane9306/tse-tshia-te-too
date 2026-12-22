// 時間、距離的顯示方式。時間一律用台灣時間顯示，不受手機時區影響。

const TZ = 'Asia/Taipei';
const clock = new Intl.DateTimeFormat('zh-TW', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hour12: false });
const dayKey = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
const dayLong = new Intl.DateTimeFormat('zh-TW', { timeZone: TZ, month: 'numeric', day: 'numeric', weekday: 'short' });

export function fmtTime(iso: string | null | undefined): string {
  if (!iso) return '--:--';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '--:--' : clock.format(d);
}

export function fmtDuration(seconds: number | null | undefined): string {
  if (seconds == null || !Number.isFinite(seconds)) return '';
  const mins = Math.max(1, Math.round(seconds / 60));
  if (mins < 60) return `${mins} 分`;
  const h = Math.floor(mins / 60);
  const m = mins % 60;
  return m ? `${h} 小時 ${m} 分` : `${h} 小時`;
}

export function fmtDistance(m: number | null | undefined): string {
  if (m == null || !Number.isFinite(m)) return '';
  return m < 1000 ? `${Math.round(m / 10) * 10 || m} 公尺` : `${(m / 1000).toFixed(1)} 公里`;
}

/** 「今天」「明天」或「12/5（六）」 */
export function fmtDay(iso: string | null | undefined, now = new Date()): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  const k = dayKey.format(d);
  if (k === dayKey.format(now)) return '今天';
  if (k === dayKey.format(new Date(now.getTime() + 86400000))) return '明天';
  return dayLong.format(d).replace(/\s/g, '');
}

export function fmtFare(fare: number | null, partial = false): string {
  if (fare == null) return '';
  return `${partial ? '約 ' : ''}NT$${fare.toLocaleString('zh-TW')}${partial ? ' 起' : ''}`;
}

export function secondsBetween(a: string | null, b: string | null): number | null {
  if (!a || !b) return null;
  const s = (new Date(b).getTime() - new Date(a).getTime()) / 1000;
  return Number.isFinite(s) ? s : null;
}

/** datetime-local 輸入框用的格式：2026-12-05T08:30（台灣時間） */
export function toLocalInput(date: Date): string {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('en-CA', {
      timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false,
    }).formatToParts(date).map((p) => [p.type, p.value]),
  );
  const hour = parts.hour === '24' ? '00' : parts.hour;
  return `${parts.year}-${parts.month}-${parts.day}T${hour}:${parts.minute}`;
}

/** 把 ISO 時間加幾分鐘，回傳 datetime-local 格式 */
export function addMinutes(iso: string, minutes: number): string {
  return toLocalInput(new Date(new Date(iso).getTime() + minutes * 60000));
}
