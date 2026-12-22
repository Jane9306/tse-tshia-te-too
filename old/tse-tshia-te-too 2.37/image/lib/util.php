<?php
// 小工具：TDX 名稱欄位、搜尋用的寫法、時間格式。

/** TDX 的名稱欄位長這樣：{"Zh_tw": "臺北", "En": "Taipei"}，取中文 */
function zh($name): string
{
    if (is_array($name)) {
        return trim((string) ($name['Zh_tw'] ?? $name['En'] ?? ''));
    }
    return is_string($name) ? trim($name) : '';
}

function en($name): ?string
{
    $v = is_array($name) ? trim((string) ($name['En'] ?? '')) : '';
    return $v === '' ? null : $v;
}

/** TDX v2 多半直接回傳陣列；v3 會多包一層，例如 {"Stations": [...]}。兩種都能處理 */
function unwrap($data, ?string $preferred = null): array
{
    if (!is_array($data)) {
        return [];
    }
    if (array_is_list($data)) {
        return $data;
    }
    if ($preferred && isset($data[$preferred]) && is_array($data[$preferred])) {
        return $data[$preferred];
    }
    foreach ($data as $v) {
        if (is_array($v) && array_is_list($v) && (!$v || is_array($v[0]))) {
            return $v;
        }
    }
    return [];
}

function to_int($v, ?int $default = null): ?int
{
    if (is_int($v)) {
        return $v;
    }
    if (is_numeric($v)) {
        return (int) $v;
    }
    return $default;
}

/** 搜尋用的寫法：臺→台、全形轉半形、去掉空白和「車站／站」、英文轉小寫 */
function normalize(?string $text): string
{
    $t = mb_strtolower(trim((string) $text));
    $t = str_replace('臺', '台', $t);
    $t = mb_convert_kana_like($t);
    $t = preg_replace('/[\s()（）\-_%]/u', '', $t);
    foreach (['火車站', '車站', '站'] as $suffix) {
        if (mb_substr($t, -mb_strlen($suffix)) === $suffix && mb_strlen($t) > mb_strlen($suffix) + 1) {
            $t = mb_substr($t, 0, mb_strlen($t) - mb_strlen($suffix));
            break;
        }
    }
    return $t;
}

/**
 * 站名後面黏著站碼的（TDX 路線規劃會給「中正紀念堂站_G10_R08」）：拆成站名、站碼。
 * 只拆「底線＋英文字母 1–3 個＋數字」結尾的部分，一般站名不動（「台北101/世貿」、公車站牌「○○ B1」不會被拆）。
 * 回傳 ['name' => '中正紀念堂', 'codes' => ['G10', 'R08']]
 */
function station_name_parts(string $name): array
{
    $name = trim($name);
    $codes = [];
    while (preg_match('/^(.+?)[_＿]+([A-Za-z]{1,3}\d{1,3}[A-Za-z]?)$/u', $name, $m)) {
        array_unshift($codes, strtoupper($m[2]));
        $name = trim($m[1]);
    }
    if ($codes && mb_substr($name, -1) === '站' && mb_strlen($name) > 2) {
        $name = mb_substr($name, 0, -1);
    }
    return ['name' => $name, 'codes' => $codes];
}

/** 全形英數、符號（！到～）轉成半形，全形空白轉半形空白 */
function mb_convert_kana_like(string $s): string
{
    $out = '';
    foreach (mb_str_split($s) as $ch) {
        $code = mb_ord($ch);
        if ($code === 0x3000) {
            $out .= ' ';
        } elseif ($code >= 0xFF01 && $code <= 0xFF5E) {
            $out .= chr($code - 0xFF01 + 0x21);
        } else {
            $out .= $ch;
        }
    }
    return $out;
}

/** '06:15' 或 '06:15:30' → 從午夜起算的秒數；看不懂回傳 null */
function clock_seconds($text): ?int
{
    if (!preg_match('/^\s*(\d{1,2}):(\d{2})(?::(\d{2}))?/', (string) $text, $m)) {
        return null;
    }
    return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ($m[3] ?? 0);
}

/** 秒數 → 'HH:MM'（超過 24 點會換回隔天的時間） */
function clock_text(?int $seconds): ?string
{
    if ($seconds === null) {
        return null;
    }
    $m = intdiv(((int) round($seconds / 60)) % 1440 + 1440, 1) % 1440;
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

/** 現在的台北時間（DateTimeImmutable） */
function now_taipei(): DateTimeImmutable
{
    $fixed = getenv('FAKE_NOW');  // 測試用：固定現在時間
    return new DateTimeImmutable($fixed ?: 'now', new DateTimeZone('Asia/Taipei'));
}

/** 今天午夜起算的秒數 */
function seconds_of_day(DateTimeInterface $t): float
{
    return (int) $t->format('G') * 3600 + (int) $t->format('i') * 60 + (int) $t->format('s') + (int) $t->format('v') / 1000;
}

/** 星期幾：0 = 星期一 … 6 = 星期日（跟 TDX 的 ServiceDay 一樣從星期一開始） */
function weekday(DateTimeInterface $t): int
{
    return (int) $t->format('N') - 1;
}

const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

function iso_time(DateTimeInterface $t): string
{
    return $t->format('Y-m-d\TH:i:sP');
}

/** 依照 key 函式排序（穩定排序），例如 sort_by($rows, fn($r) => [$r['rank'], $r['name']]) */
function sort_by(array &$items, callable $key): void
{
    $keys = [];
    foreach ($items as $i => $item) {
        $keys[$i] = [$key($item), $i];
    }
    uasort($keys, fn($a, $b) => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
    $sorted = [];
    foreach ($keys as $i => $_) {
        $sorted[] = $items[$i];
    }
    $items = $sorted;
}

function median(array $values): float
{
    sort($values);
    $n = count($values);
    if ($n === 0) {
        return 0.0;
    }
    $mid = intdiv($n, 2);
    return $n % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
}
