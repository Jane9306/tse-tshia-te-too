// 存在這支手機（瀏覽器）裡的資料：常用地點、儲存的行程、最近搜尋、圖層設定。
// 不會上傳到伺服器；私密模式或清除網站資料時會不見。
import { useEffect, useState } from 'react';

const PREFIX = 'ttm.';

export function load<T>(key: string, fallback: T): T {
  try {
    const raw = localStorage.getItem(PREFIX + key);
    return raw === null ? fallback : (JSON.parse(raw) as T);
  } catch {
    return fallback;
  }
}

export function save(key: string, value: unknown): void {
  try {
    localStorage.setItem(PREFIX + key, JSON.stringify(value));
  } catch {
    /* 存不了也沒關係，只是下次不會記得 */
  }
}

/** 像 useState，但會記在瀏覽器裡 */
export function useStored<T>(key: string, fallback: T) {
  const [value, setValue] = useState<T>(() => load(key, fallback));
  useEffect(() => save(key, value), [key, value]);
  return [value, setValue] as const;
}
