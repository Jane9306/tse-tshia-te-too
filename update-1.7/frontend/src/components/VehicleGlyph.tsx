// 行程標籤裡的小車子（跟地圖上的車輛圖示同一組剪影）
import { VEHICLE_SHAPES } from '../lib/vehicles';
import type { VehicleKind } from '../lib/vehicles';

const KINDS = new Set<string>(Object.keys(VEHICLE_SHAPES));

export function isVehicleMode(mode: string): mode is VehicleKind {
  return KINDS.has(mode);
}

/** ink：車身顏色；bg：底色（車窗會填回這個顏色，看起來像透空） */
export function VehicleGlyph({ kind, ink, bg, height = 12 }: { kind: VehicleKind; ink: string; bg: string; height?: number }) {
  const s = VEHICLE_SHAPES[kind];
  return (
    <svg className="vglyph" viewBox={`0 0 ${s.w} 12`} width={(s.w / 12) * height} height={height} aria-hidden="true"
      style={{ stroke: 'none' }}>
      <path d={s.solid} style={{ fill: ink }} />
      <path d={s.holes} style={{ fill: bg }} />
      {s.lines && <path d={s.lines} style={{ fill: 'none', stroke: ink }} strokeWidth={0.8} strokeLinecap="round" strokeLinejoin="round" />}
    </svg>
  );
}
