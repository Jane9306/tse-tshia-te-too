// 行程色帶：依時間比例畫出每一段（走路是灰色虛線、搭車是運具顏色），一眼看出這趟怎麼搭
import { legColor, legTitle, modeInfo, textOn } from '../lib/modes';
import { fmtDuration, secondsBetween } from '../lib/format';
import type { Journey } from '../types';

export function Ribbon({ journey }: { journey: Journey }) {
  const legs = journey.legs.filter((l) => l.mode !== 'wait');
  const seconds = legs.map((l) => Math.max(60, l.duration ?? secondsBetween(l.from.time, l.to.time) ?? 60));
  const total = seconds.reduce((a, b) => a + b, 0) || 1;
  return (
    <div className="ribbon" role="img" aria-label={legs.map((l) => `${legTitle(l)} ${fmtDuration(l.duration)}`).join('，')}>
      {legs.map((leg, i) => {
        const share = (seconds[i] / total) * 100;
        if (leg.mode === 'walk') {
          return <span key={i} className="ribbon-walk" style={{ flexGrow: share }} />;
        }
        const color = legColor(leg);
        const info = modeInfo(leg.mode);
        const label = share > 22 ? legTitle(leg) : share > 9 ? info.glyph : '';
        return (
          <span key={i} className="ribbon-ride" style={{ flexGrow: share, background: color, color: textOn(color) }}>
            {label}
          </span>
        );
      })}
    </div>
  );
}
