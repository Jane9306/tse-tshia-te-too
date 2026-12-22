// 行程色帶：依時間比例畫出每一段（走路是灰色點點、搭車是運具顏色加上車子剪影和路線），一眼看出這趟怎麼搭
import { legColor, legTitle, textOn } from '../lib/modes';
import { fmtDuration, secondsBetween } from '../lib/format';
import { isVehicleMode, VehicleGlyph } from './VehicleGlyph';
import type { Journey } from '../types';

export function Ribbon({ journey }: { journey: Journey }) {
  const legs = journey.legs.filter((l) => l.mode !== 'wait');
  const seconds = legs.map((l) => Math.max(60, l.duration ?? secondsBetween(l.from.time, l.to.time) ?? 60));
  const total = seconds.reduce((a, b) => a + b, 0) || 1;
  return (
    <div className="ribbon" role="img" aria-label={legs.map((l) => `${legTitle(l)} ${fmtDuration(l.duration)}`).join('，')}>
      {legs.map((leg, i) => {
        const share = (seconds[i] / total) * 100;
        if (leg.mode === 'walk' || leg.mode === 'station') {
          return <span key={i} className="ribbon-walk" style={{ flexGrow: share }} />;
        }
        const color = legColor(leg);
        const ink = textOn(color);
        return (
          <span key={i} className="ribbon-ride" style={{ flexGrow: share, background: color, color: ink }}>
            {share > 10 && isVehicleMode(leg.mode) && <VehicleGlyph kind={leg.mode} ink={ink} bg={color} height={9} />}
            {share > 22 && <span className="ribbon-label">{legTitle(leg)}</span>}
          </span>
        );
      })}
    </div>
  );
}
