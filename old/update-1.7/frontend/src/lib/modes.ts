// 各種運具的名稱、代表字、顏色（地圖、行程、標籤共用）
import type { Leg, Mode } from '../types';

interface ModeInfo {
  label: string;
  glyph: string; // 圓角方塊裡的一個字
  color: string; // 地圖用的實際顏色
  ink: string; // 在這個顏色上寫字要用的顏色
}

export const MODE_INFO: Record<Mode, ModeInfo> = {
  walk: { label: '步行', glyph: '走', color: '#7A8B93', ink: '#FFFFFF' },
  wait: { label: '等車', glyph: '等', color: '#B7C3C8', ink: '#1C2A32' },
  station: { label: '進出站', glyph: '站', color: '#7A8B93', ink: '#FFFFFF' },
  bike: { label: 'YouBike', glyph: '單', color: '#E8A800', ink: '#2A2100' },
  bus: { label: '公車', glyph: '公', color: '#0E8A9A', ink: '#FFFFFF' }, // 青綠：跟所有捷運路線色、臺鐵藍、捷運紫都分得開
  metro: { label: '捷運', glyph: '捷', color: '#6E4BB0', ink: '#FFFFFF' },
  lightrail: { label: '輕軌', glyph: '輕', color: '#3E9C6A', ink: '#FFFFFF' },
  tra: { label: '臺鐵', glyph: '鐵', color: '#1F5FAD', ink: '#FFFFFF' },
  thsr: { label: '高鐵', glyph: '高', color: '#E0661C', ink: '#FFFFFF' },
  ferry: { label: '渡輪', glyph: '船', color: '#455A64', ink: '#FFFFFF' },
  cable: { label: '纜車', glyph: '纜', color: '#5B8C2A', ink: '#FFFFFF' },
  transit: { label: '大眾運輸', glyph: '車', color: '#4C5D66', ink: '#FFFFFF' },
};

export const modeInfo = (mode: string): ModeInfo => MODE_INFO[mode as Mode] ?? MODE_INFO.transit;

/** 淺色底（黃色、米色）要用深色字才看得清楚 */
export function textOn(hex: string): string {
  const m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
  if (!m) return '#FFFFFF';
  const n = parseInt(m[1], 16);
  const lum = [n >> 16, (n >> 8) & 255, n & 255]
    .map((v) => v / 255)
    .map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
  return 0.2126 * lum[0] + 0.7152 * lum[1] + 0.0722 * lum[2] > 0.42 ? '#1C2A32' : '#FFFFFF';
}

/** 一段行程的顏色：捷運用路線色，其他用運具色 */
/** 不是「搭車」的段落：走路、等車、進出站（從出口走到月台） */
export const isQuiet = (mode: string) => mode === 'walk' || mode === 'wait' || mode === 'station';

export function legColor(leg: Pick<Leg, 'mode' | 'color'>): string {
  return leg.color || modeInfo(leg.mode).color;
}

/** 行程卡片上顯示的路線名稱，例如「板南線」「307」「自強 152」 */
export function legTitle(leg: Leg): string {
  if (leg.mode === 'walk') return '步行';
  if (leg.mode === 'wait') return '等車';
  if (leg.mode === 'station') return leg.name || '進站';
  if (leg.mode === 'bike') return 'YouBike';
  return leg.line || leg.name || modeInfo(leg.mode).label;
}

export const PLACE_KIND_LABEL: Record<string, string> = {
  thsr: '高鐵', tra: '臺鐵', metro: '捷運', lightrail: '輕軌', bus: '公車', bike: 'YouBike',
  hub: '轉乘站區', place: '地點', here: '目前位置', pin: '地圖上的點',
};

/** 轉乘站區的顏色（深色，代表「好幾種運具」） */
export const HUB_COLOR = '#1C2A32';
