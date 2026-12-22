// 營運通阻：停駛用紅色、其他異常用橘色，放在看板和行程的最上面
import type { Alert } from '../types';
import { fmtTime, fmtDay } from '../lib/format';

function period(a: Alert): string {
  if (!a.end) return a.start ? `${fmtDay(a.start)} ${fmtTime(a.start)} 起` : '';
  return `${a.start ? `${fmtDay(a.start)} ${fmtTime(a.start)}` : ''} 到 ${fmtDay(a.end)} ${fmtTime(a.end)}`.trim();
}

export function AlertList({ alerts }: { alerts: Alert[] }) {
  if (!alerts.length) return null;
  return (
    <ul className="alerts" aria-label="營運通阻">
      {alerts.map((a) => (
        <li key={a.id} className={`alert is-${a.level}`} role="alert">
          <p className="alert-head">
            <span className="alert-op">{a.operator}{a.level === 'stop' ? '停駛' : '異常'}</span>
            <span className="alert-title">{a.title}</span>
          </p>
          {a.description && a.description !== a.title && <p className="alert-text">{a.description}</p>}
          <p className="alert-meta">
            {period(a) && <span>{period(a)}</span>}
            {a.url && <a href={a.url} target="_blank" rel="noreferrer">官方公告</a>}
          </p>
        </li>
      ))}
    </ul>
  );
}
