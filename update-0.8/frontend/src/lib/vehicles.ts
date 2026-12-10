// 車輛的側面剪影：高鐵是長長的尖鼻子、臺鐵是電聯車、捷運是方頭列車、輕軌有集電弓、公車有車窗和輪子。
// 同一組路徑同時用在地圖圖示（canvas）和行程標籤（SVG），兩邊長得一模一樣。
// 座標：高 12、車頭朝右；寬度看車種。solid 是車身（白色），holes 是車窗（填回底色），lines 是集電弓（線條）。
import { modeInfo, textOn } from './modes';

export type VehicleKind = 'bus' | 'metro' | 'lightrail' | 'tra' | 'thsr';

interface Shape {
  w: number;
  solid: string;
  holes: string;
  lines?: string;
}

const circle = (cx: number, cy: number, r: number) =>
  `M${cx + r},${cy}A${r},${r} 0 1 0 ${cx - r},${cy}A${r},${r} 0 1 0 ${cx + r},${cy}Z`;
const rect = (x: number, y: number, w: number, h: number) => `M${x},${y}h${w}v${h}h${-w}Z`;
const windows = (xs: number[], y: number, w: number, h: number) => xs.map((x) => rect(x, y, w, h)).join('');
/** 轉向架：一塊底座加兩個輪子 */
const bogie = (x: number, y = 9.4) => `${rect(x, y, 5.4, 1.2)}${circle(x + 1.3, y + 1.4, 0.95)}${circle(x + 4.1, y + 1.4, 0.95)}`;

export const VEHICLE_SHAPES: Record<VehicleKind, Shape> = {
  bus: {
    w: 22,
    solid: 'M2.2,1.2H19Q21.4,1.2 21.4,3.6V8.6Q21.4,9.6 20.4,9.6H1.6Q0.6,9.6 0.6,8.6V2.8Q0.6,1.2 2.2,1.2Z'
      + circle(5.2, 10.1, 1.75) + circle(16.6, 10.1, 1.75),
    holes: windows([2, 6.2, 10.4, 14.6], 2.6, 3.4, 3.1) + 'M18.4,2.6H20Q20.5,2.6 20.5,3.2V7H18.4Z'
      + circle(5.2, 10.1, 0.7) + circle(16.6, 10.1, 0.7),
  },
  tra: {
    w: 30,
    solid: 'M0.6,3.4Q0.6,2.6 1.4,2.6H26L29.4,6.4V9Q29.4,9.6 28.8,9.6H1.2Q0.6,9.6 0.6,9Z' + bogie(3) + bogie(21),
    holes: windows([2.2, 6.2, 10.2, 14.2, 18.2], 4, 3, 2.4) + rect(22.2, 4, 2.6, 2.4)
      + 'M26.1,4H27.8L28.9,5.3V6.4H26.1Z' + rect(1.2, 7.5, 27.6, 0.7),
    lines: 'M10,2.6L12,0.9L14,2.6M10.9,0.9H13.1',
  },
  thsr: {
    w: 38,
    solid: 'M0.6,3.8Q0.6,2.8 1.6,2.8H20C27,2.8 33,5 37.4,9Q37.7,9.6 36.8,9.6H1.2Q0.6,9.6 0.6,9Z' + bogie(3) + bogie(24),
    holes: windows([2, 4.4, 6.8, 9.2, 11.6, 14, 16.4], 4.3, 1.6, 1.6)
      + 'M22.6,3.6C25.8,3.7 28.3,4.3 30.6,5.5L29.6,6.1H22.6Z' + 'M1.2,7.3H34.3L35,7.9H1.2Z',
  },
  metro: {
    w: 28,
    solid: 'M0.6,3.2Q0.6,2 1.8,2H25.6Q27.4,2 27.4,3.8V9Q27.4,9.6 26.8,9.6H1.2Q0.6,9.6 0.6,9Z' + bogie(2.4) + bogie(20.2),
    holes: rect(4.4, 3.4, 1.7, 5.4) + rect(11.6, 3.4, 1.7, 5.4) + rect(18.8, 3.4, 1.7, 5.4)
      + windows([1.8], 3.4, 2, 2.6) + windows([6.9, 14.1], 3.4, 4.1, 2.6) + rect(21.3, 3.4, 2.2, 2.6)
      + 'M24.4,3.3H25.9Q26.4,3.3 26.4,3.9V6.6H24.4Z',
  },
  lightrail: {
    w: 26,
    solid: 'M2.4,3H23Q25.4,3 25.4,5.8V9Q25.4,9.6 24.8,9.6H1.2Q0.6,9.6 0.6,9V5Q0.6,3 2.4,3Z'
      + circle(5, 10.1, 1.25) + circle(21, 10.1, 1.25),
    holes: windows([2.2, 7.4, 12.6], 4.2, 4.2, 2.8) + rect(17.8, 4.2, 4, 2.8)
      + 'M22.8,4.2H23.8Q24.6,4.4 24.6,5.6V7H22.8Z' + rect(1.2, 8, 23.6, 0.6),
    lines: 'M11,3L13,1.2L15,3M11.9,1.2H14.1',
  },
};

const LIGHT_RAIL_OPS = new Set(['NTDLRT', 'NTALRT', 'KLRT', 'TLRT']);

/** 即時圖層的一台車是哪一種車（捷運圖層裡的輕軌要分出來） */
export function vehicleKind(layer: string, props: Record<string, unknown>): VehicleKind {
  if (layer === 'metro') {
    const op = String(props.operator ?? '');
    return LIGHT_RAIL_OPS.has(op) || String(props.operator_name ?? '').includes('輕軌') ? 'lightrail' : 'metro';
  }
  return layer === 'bus' || layer === 'tra' || layer === 'thsr' ? layer : 'metro';
}

/** 方位角（0 北、90 東）換成車頭朝右（往東）或朝左（往西） */
export function facing(bearing: unknown): 'r' | 'l' {
  const b = Number(bearing);
  return Number.isFinite(b) && b > 180 && b < 360 ? 'l' : 'r';
}

/** 方位角換成 8 個方向（0 北、1 東北、2 東……7 西北）；沒有方向回傳 -1 */
export function octant(bearing: unknown): number {
  const b = Number(bearing);
  if (bearing == null || bearing === '' || !Number.isFinite(b)) return -1;
  return Math.round((((b % 360) + 360) % 360) / 45) % 8;
}

export interface IconSpec {
  kind: VehicleKind;
  color: string;
  dir: 'r' | 'l';
  label: string;
  oct?: number; // 膠囊外面的小三角形指向哪個方向（-1 不畫）
}

/** 地圖圖示的名稱，例如 veh|thsr|#E0661C|r|2|803。地圖缺這張圖時再依名稱畫出來 */
export function iconId(spec: IconSpec): string {
  return ['veh', spec.kind, spec.color, spec.dir, String(spec.oct ?? -1), spec.label.replace(/\|/g, '')].join('|');
}

export function parseIconId(id: string): IconSpec | null {
  const [tag, kind, color, dir, oct, label] = id.split('|');
  if (tag !== 'veh' || !(kind in VEHICLE_SHAPES) || !/^#[0-9a-f]{6}$/i.test(color)) return null;
  return { kind: kind as VehicleKind, color, dir: dir === 'l' ? 'l' : 'r', oct: Number(oct) || (oct === '0' ? 0 : -1), label: label ?? '' };
}

/** 拉遠時的小圓點：有方向的話是一顆往上（北）的水滴形箭頭，地圖再依方位角轉過去 */
export function dotId(color: string, arrow: boolean): string {
  return `dot|${color}|${arrow ? 'a' : 'o'}`;
}

export function parseDotId(id: string): { color: string; arrow: boolean } | null {
  const [tag, color, kind] = id.split('|');
  if (tag !== 'dot' || !/^#[0-9a-f]{6}$/i.test(color)) return null;
  return { color, arrow: kind === 'a' };
}

export function drawDot(color: string, arrow: boolean): ImageData {
  const size = 24; // 圓點在中間，上面留空間給箭頭尖端；旋轉中心就是圖片中心
  const canvas = document.createElement('canvas');
  canvas.width = canvas.height = size * ICON_RATIO;
  const ctx = canvas.getContext('2d')!;
  ctx.scale(ICON_RATIO, ICON_RATIO);
  const c = size / 2;
  const r = 5.5;
  const shape = new Path2D();
  if (arrow) {
    const tip = c - 10; // 尖端在圓心上方 10px
    const half = Math.asin(r / 10); // 切線的角度
    shape.moveTo(c, tip);
    shape.lineTo(c + r * Math.cos(half), c - r * Math.sin(half));
    shape.arc(c, c, r, -half, Math.PI + half);
    shape.closePath();
  } else {
    shape.arc(c, c, r, 0, Math.PI * 2);
  }
  ctx.lineJoin = 'round';
  ctx.lineWidth = 3;
  ctx.strokeStyle = '#FFFFFF';
  ctx.stroke(shape);
  ctx.fillStyle = color;
  ctx.fill(shape);
  return ctx.getImageData(0, 0, canvas.width, canvas.height);
}

export const ICON_RATIO = 2; // 畫兩倍大，高解析度螢幕才清楚
const H = 22; // 圖示高度（CSS px）
const GLYPH_H = 12.5; // 剪影高度
const PAD = 6;
const BORDER = 2;
const FONT = '700 12px "Noto Sans TC","PingFang TC","Microsoft JhengHei",system-ui,sans-serif';

let measurer: CanvasRenderingContext2D | null = null;
function textWidth(text: string): number {
  measurer ??= document.createElement('canvas').getContext('2d');
  if (!measurer) return text.length * 7;
  measurer.font = FONT;
  return measurer.measureText(text).width;
}

/** 在 canvas 上畫車輛剪影（左上角在 (0,0)、高 height） */
export function drawGlyph(ctx: CanvasRenderingContext2D, kind: VehicleKind, dir: 'r' | 'l', height: number, ink: string, bg: string) {
  const shape = VEHICLE_SHAPES[kind];
  const k = height / 12;
  ctx.save();
  if (dir === 'l') {
    ctx.translate(shape.w * k, 0);
    ctx.scale(-1, 1);
  }
  ctx.scale(k, k);
  ctx.fillStyle = ink;
  ctx.fill(new Path2D(shape.solid));
  ctx.fillStyle = bg;
  ctx.fill(new Path2D(shape.holes));
  if (shape.lines) {
    ctx.strokeStyle = ink;
    ctx.lineWidth = 0.8;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.stroke(new Path2D(shape.lines));
  }
  ctx.restore();
}

/** 畫一個地圖圖示：圓角膠囊（運具或路線顏色、白邊）裡放剪影，有 label 的話右邊再寫路線或車次 */
export function drawVehicleIcon(spec: IconSpec): ImageData {
  const shape = VEHICLE_SHAPES[spec.kind];
  const glyphW = (shape.w / 12) * GLYPH_H;
  const label = spec.label.trim();
  const labelW = label ? Math.ceil(textWidth(label)) + 5 : 0;
  const w = Math.ceil(PAD + glyphW + labelW + PAD + BORDER * 2);
  const h = H;
  const oct = spec.oct ?? -1;
  const margin = oct >= 0 ? 8 : 2; // 陰影和方向三角形的空間（四邊一樣寬，圖示中心才會在車子的位置）
  const canvas = document.createElement('canvas');
  canvas.width = (w + margin * 2) * ICON_RATIO;
  canvas.height = (h + margin * 2) * ICON_RATIO;
  const ctx = canvas.getContext('2d')!;
  ctx.scale(ICON_RATIO, ICON_RATIO);
  ctx.translate(margin, margin);
  const ink = textOn(spec.color);

  // 方向三角形：從膠囊邊緣往外指（先畫，膠囊會蓋住它的底部）
  if (oct >= 0) {
    const ang = (oct * Math.PI) / 4;
    const dx = Math.sin(ang);
    const dy = -Math.cos(ang);
    const cx = w / 2;
    const cy = h / 2;
    const inside = (x: number, y: number) => { // 膠囊形狀（兩端半圓）
      const ex = Math.max(Math.abs(x - cx) - (w / 2 - h / 2), 0);
      return ex * ex + (y - cy) * (y - cy) <= (h / 2) * (h / 2);
    };
    let t = 0;
    while (t < w && inside(cx + dx * t, cy + dy * t)) t += 0.5;
    const bx = cx + dx * (t - 2);
    const by = cy + dy * (t - 2);
    const tri = new Path2D();
    tri.moveTo(bx + dx * 8, by + dy * 8);
    tri.lineTo(bx - dy * 5.5, by + dx * 5.5);
    tri.lineTo(bx + dy * 5.5, by - dx * 5.5);
    tri.closePath();
    ctx.lineJoin = 'round';
    ctx.lineWidth = 3;
    ctx.strokeStyle = '#FFFFFF';
    ctx.stroke(tri);
    ctx.fillStyle = spec.color;
    ctx.fill(tri);
  }

  // 膠囊：先畫一點陰影，再畫白邊和底色
  const pill = new Path2D();
  pill.roundRect(0, 0, w, h, h / 2);
  ctx.save();
  ctx.shadowColor = 'rgba(10, 25, 35, 0.35)';
  ctx.shadowBlur = 3;
  ctx.shadowOffsetY = 1;
  ctx.fillStyle = '#FFFFFF';
  ctx.fill(pill);
  ctx.restore();
  const inner = new Path2D();
  inner.roundRect(BORDER, BORDER, w - BORDER * 2, h - BORDER * 2, h / 2 - BORDER);
  ctx.fillStyle = spec.color;
  ctx.fill(inner);

  ctx.save();
  ctx.translate(BORDER + PAD - 1, (h - GLYPH_H) / 2);
  drawGlyph(ctx, spec.kind, spec.dir, GLYPH_H, ink, spec.color);
  ctx.restore();

  if (label) {
    ctx.fillStyle = ink;
    ctx.font = FONT;
    ctx.textBaseline = 'middle';
    ctx.fillText(label, BORDER + PAD - 1 + glyphW + 5, h / 2 + 0.5);
  }
  return ctx.getImageData(0, 0, canvas.width, canvas.height);
}

/** 圖層名稱 → 預設顏色（捷運用路線色） */
export function vehicleColor(layer: string, props: Record<string, unknown>): string {
  const c = String(props.color ?? '');
  if (layer === 'metro' && /^#[0-9a-f]{6}$/i.test(c)) return c.toUpperCase();
  return modeInfo(layer).color;
}

/** 圖示旁的文字：公車路線、臺鐵「自強 172」、高鐵車次、捷運路線名 */
export function vehicleLabel(layer: string, props: Record<string, unknown>): string {
  const s = (k: string) => String(props[k] ?? '').trim();
  if (layer === 'bus') return s('route');
  if (layer === 'tra') return [s('type').replace(/[（(].*$/, ''), s('no')].filter(Boolean).join(' ');
  if (layer === 'thsr') return s('no');
  if (layer === 'metro') return s('line_name');
  return '';
}

/** 車輛圖示底下的時速小標籤：0 顯示「停車」；沒有資料回傳空字串（不畫） */
export function speedId(kmh: unknown): string {
  const v = Number(kmh);
  if (kmh == null || kmh === '' || !Number.isFinite(v) || v < 0) return '';
  return `spd|${Math.round(v)}`;
}

export function parseSpeedId(id: string): number | null {
  const [tag, v] = id.split('|');
  return tag === 'spd' && /^\d+$/.test(v ?? '') ? Number(v) : null;
}

export function drawSpeed(kmh: number): ImageData {
  const text = kmh === 0 ? '停車' : `${kmh} km/h`;
  const font = '700 11px "Noto Sans TC","PingFang TC","Microsoft JhengHei",system-ui,sans-serif';
  const w = Math.ceil(textWidthWith(text, font)) + 12;
  const h = 17;
  const canvas = document.createElement('canvas');
  canvas.width = (w + 2) * ICON_RATIO;
  canvas.height = (h + 2) * ICON_RATIO;
  const ctx = canvas.getContext('2d')!;
  ctx.scale(ICON_RATIO, ICON_RATIO);
  ctx.translate(1, 1);
  const box = new Path2D();
  box.roundRect(0, 0, w, h, 5);
  ctx.fillStyle = 'rgba(255,255,255,0.94)';
  ctx.fill(box);
  ctx.strokeStyle = 'rgba(28,42,50,0.25)';
  ctx.lineWidth = 1;
  ctx.stroke(box);
  ctx.fillStyle = '#1C2A32';
  ctx.font = font;
  ctx.textBaseline = 'middle';
  ctx.textAlign = 'center';
  ctx.fillText(text, w / 2, h / 2 + 0.5);
  return ctx.getImageData(0, 0, canvas.width, canvas.height);
}

function textWidthWith(text: string, font: string): number {
  measurer ??= document.createElement('canvas').getContext('2d');
  if (!measurer) return text.length * 7;
  measurer.font = font;
  return measurer.measureText(text).width;
}
