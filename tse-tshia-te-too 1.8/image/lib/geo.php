<?php
// 地理計算：距離、方位角、組 GeoJSON、解析 WKT、把列車位置「吸附」到鐵路線上、列車加減速。
// 台灣範圍不大，用等距圓柱投影把經緯度換成公尺就夠準了。座標一律是 [經度, 緯度]。

define('M_PER_DEG_LON', 111320 * cos(deg2rad(23.7)));
define('M_PER_DEG_LAT', 110574);

/** 兩點的球面距離（公尺）；參數順序：緯度1, 經度1, 緯度2, 經度2 */
function distance_m(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $dp = $p2 - $p1;
    $dl = deg2rad($lon2 - $lon1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
    return 2 * 6371000 * asin(min(1, sqrt($a)));
}

/** 平面近似距離（公尺），點是 [經度, 緯度] */
function flat_distance(array $a, array $b): float
{
    return hypot(($a[0] - $b[0]) * M_PER_DEG_LON, ($a[1] - $b[1]) * M_PER_DEG_LAT);
}

/** 從 a 往 b 的方位角（0 = 北、90 = 東）；兩點一樣回傳 null */
function bearing(?array $a, ?array $b): ?int
{
    if ($a === null || $b === null || (round($a[0], 6) == round($b[0], 6) && round($a[1], 6) == round($b[1], 6))) {
        return null;
    }
    [$lon1, $lat1, $lon2, $lat2] = array_map('deg2rad', [$a[0], $a[1], $b[0], $b[1]]);
    $dlon = $lon2 - $lon1;
    $x = sin($dlon) * cos($lat2);
    $y = cos($lat1) * sin($lat2) - sin($lat1) * cos($lat2) * cos($dlon);
    return ((int) round(fmod(rad2deg(atan2($x, $y)) + 360, 360))) % 360;
}

function point_feature(float $lon, float $lat, array $props): array
{
    return ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [round($lon, 6), round($lat, 6)]],
        'properties' => $props];
}

function line_feature(array $points, array $props): array
{
    return ['type' => 'Feature', 'geometry' => ['type' => 'LineString',
        'coordinates' => array_map(fn($p) => [round($p[0], 5), round($p[1], 5)], $points)], 'properties' => $props];
}

function collection(array $features, array $meta = []): array
{
    return ['type' => 'FeatureCollection', 'features' => array_values($features)] + $meta;
}

/** TDX 線型的 WKT（LINESTRING 或 MULTILINESTRING）→ [[ [經,緯], ... ], ...] */
function parse_wkt_lines(?string $wkt): array
{
    $lines = [];
    preg_match_all('/\(([^()]+)\)/', (string) $wkt, $m);
    foreach ($m[1] as $group) {
        $pts = [];
        foreach (explode(',', $group) as $pair) {
            $parts = preg_split('/\s+/', trim($pair));
            if (count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                $pts[] = [(float) $parts[0], (float) $parts[1]];
            }
        }
        if (count($pts) >= 2) {
            $lines[] = $pts;
        }
    }
    return $lines;
}

/** 一條折線：可以把點投影到線上（沿線距離），也能由沿線距離找回座標 */
class Polyline
{
    public array $points;
    public array $xy = [];
    public array $cum = [0.0];
    public float $length;
    private array $chunks = [];
    const CHUNK = 64;  // 每 64 個點記一個範圍框，找最近點時可以跳過很遠的區塊

    public function __construct(array $points)
    {
        $this->points = $points;
        foreach ($points as $p) {
            $this->xy[] = [$p[0] * M_PER_DEG_LON, $p[1] * M_PER_DEG_LAT];
        }
        for ($i = 1; $i < count($this->xy); $i++) {
            $this->cum[] = $this->cum[$i - 1] + hypot($this->xy[$i][0] - $this->xy[$i - 1][0], $this->xy[$i][1] - $this->xy[$i - 1][1]);
        }
        $this->length = end($this->cum);
        $n = count($this->xy);
        for ($start = 0; $start < $n - 1; $start += self::CHUNK) {
            $end = min($start + self::CHUNK, $n - 1);
            $xs = array_column(array_slice($this->xy, $start, $end - $start + 1), 0);
            $ys = array_column(array_slice($this->xy, $start, $end - $start + 1), 1);
            $this->chunks[] = [$start, $end, min($xs), min($ys), max($xs), max($ys)];
        }
    }

    /** 回傳 [沿線距離, 垂直距離]（公尺）；離線超過 maxDist 回傳 null */
    public function project(array $p, float $maxDist = 800.0): ?array
    {
        $px = $p[0] * M_PER_DEG_LON;
        $py = $p[1] * M_PER_DEG_LAT;
        $best = null;
        foreach ($this->chunks as [$start, $end, $x0, $y0, $x1, $y1]) {
            if ($px < $x0 - $maxDist || $px > $x1 + $maxDist || $py < $y0 - $maxDist || $py > $y1 + $maxDist) {
                continue;
            }
            for ($i = $start; $i < $end; $i++) {
                [$ax, $ay] = $this->xy[$i];
                [$bx, $by] = $this->xy[$i + 1];
                $dx = $bx - $ax;
                $dy = $by - $ay;
                $seg2 = $dx * $dx + $dy * $dy;
                $t = $seg2 == 0 ? 0.0 : max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $seg2));
                $d = hypot($px - ($ax + $t * $dx), $py - ($ay + $t * $dy));
                if ($d <= $maxDist && ($best === null || $d < $best[1])) {
                    $best = [$this->cum[$i] + $t * sqrt($seg2), $d];
                }
            }
        }
        return $best;
    }

    private function index(float $dist): int
    {
        // 二分搜尋：cum[i] <= dist 的最大 i
        $lo = 0;
        $hi = count($this->cum) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->cum[$mid] <= $dist) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo;
    }

    public function interpolate(float $dist): array
    {
        $dist = max(0.0, min($this->length, $dist));
        $i = min(max($this->index($dist), 0), count($this->points) - 2);
        $seg = $this->cum[$i + 1] - $this->cum[$i];
        $t = $seg == 0 ? 0.0 : ($dist - $this->cum[$i]) / $seg;
        [$x1, $y1] = $this->points[$i];
        [$x2, $y2] = $this->points[$i + 1];
        return [$x1 + $t * ($x2 - $x1), $y1 + $t * ($y2 - $y1)];
    }

    /** 沿線距離 d0 到 d1 之間的折線（d0 > d1 就倒過來） */
    public function slice(float $d0, float $d1): array
    {
        $lo = max(0.0, min($this->length, min($d0, $d1)));
        $hi = max(0.0, min($this->length, max($d0, $d1)));
        $pts = [$this->interpolate($lo)];
        for ($i = $this->index($lo) + 1; $i < count($this->cum) && $this->cum[$i] < $hi; $i++) {
            $pts[] = $this->points[$i];
        }
        $pts[] = $this->interpolate($hi);
        return $d0 <= $d1 ? $pts : array_reverse($pts);
    }
}

/** 把「兩站之間走了幾成」換成鐵路線上的實際座標；找不到合適的線就用直線 */
class TrackSnapper
{
    /** @var Polyline[] */
    public array $lines = [];
    private array $projections = [];
    private array $segments = [];

    public function __construct(array $lines)
    {
        foreach ($lines as $pts) {
            if (count($pts) >= 2) {
                $this->lines[] = new Polyline($pts);
            }
        }
    }

    private function projectEverywhere(array $p): array
    {
        $key = round($p[0], 5) . ',' . round($p[1], 5);
        if (!isset($this->projections[$key])) {
            $this->projections[$key] = array_map(fn($line) => $line->project($p), $this->lines);
        }
        return $this->projections[$key];
    }

    private function segment(array $a, array $b): ?array
    {
        $key = implode(',', $a) . '|' . implode(',', $b);
        if (array_key_exists($key, $this->segments)) {
            return $this->segments[$key];
        }
        $straight = flat_distance($a, $b);
        $best = null;
        $pa = $this->projectEverywhere($a);
        $pb = $this->projectEverywhere($b);
        foreach ($pa as $idx => $ra) {
            $rb = $pb[$idx];
            if ($ra === null || $rb === null) {
                continue;
            }
            $along = abs($rb[0] - $ra[0]);
            // 鐵路會彎，但沿線距離不會比直線短太多，也不會繞超過 2.5 倍
            if ($along < $straight * 0.8 || $along > $straight * 2.5 + 1000) {
                continue;
            }
            $score = $ra[1] + $rb[1];
            if ($best === null || $score < $best[0]) {
                $best = [$score, $idx, $ra[0], $rb[0]];
            }
        }
        return $this->segments[$key] = $best === null ? null : array_slice($best, 1);
    }

    /** 兩站之間沿鐵路的距離（公尺）；對不到線就用直線 × 1.1 */
    public function length(array $a, array $b): float
    {
        $seg = ($a != $b && $this->lines) ? $this->segment($a, $b) : null;
        return $seg ? abs($seg[2] - $seg[1]) : flat_distance($a, $b) * 1.1;
    }

    public function position(array $a, array $b, float $f): array
    {
        $f = max(0.0, min(1.0, $f));
        $straight = [$a[0] + $f * ($b[0] - $a[0]), $a[1] + $f * ($b[1] - $a[1])];
        if ($a == $b || !$this->lines) {
            return $straight;
        }
        $seg = $this->segment($a, $b);
        if (!$seg) {
            return $straight;
        }
        [$idx, $da, $db] = $seg;
        return $this->lines[$idx]->interpolate($da + $f * ($db - $da));
    }

    /** 兩站之間（走了 f0 到 f1 成）沿鐵路的折線 */
    public function path(array $a, array $b, float $f0 = 0.0, float $f1 = 1.0): array
    {
        $f0 = max(0.0, min(1.0, $f0));
        $f1 = max(0.0, min(1.0, $f1));
        $seg = ($a != $b && $this->lines) ? $this->segment($a, $b) : null;
        if (!$seg) {
            return [$this->position($a, $b, $f0), $this->position($a, $b, $f1)];
        }
        [$idx, $da, $db] = $seg;
        return $this->lines[$idx]->slice($da + $f0 * ($db - $da), $da + $f1 * ($db - $da));
    }

    /** 走了 f 成時，車頭的方位角（沿著彎道算） */
    public function heading(array $a, array $b, float $f): ?int
    {
        $h = bearing($this->position($a, $b, max(0.0, $f - 0.02)), $this->position($a, $b, min(1.0, $f + 0.02)));
        return $h !== null ? $h : bearing($a, $b);  // 0（正北）也是有效方向
    }
}

// ---------- 列車加減速（梯形速度曲線） ----------
// 時刻表只說「幾點離開 A、幾點到 B」。假設等速的話，剛出站、快進站時會差好幾百公尺，
// 所以用固定的加減速度算出「時間過了幾成」時「距離走了幾成」。

const ACCEL = ['thsr' => 0.5, 'tra' => 0.6, 'metro' => 0.9];  // 公尺/秒²

function motion_profile(float $length, float $run, float $accel): array
{
    $disc = ($accel * $run) ** 2 - 4 * $accel * $length;
    if ($disc < 0) {  // 距離太長、時間太短：一路加速到中點再減速（三角形）
        $a = 4 * $length / $run ** 2;
        return [$a, $a * $run / 2, $run / 2];
    }
    $v = ($accel * $run - sqrt($disc)) / 2;
    return [$accel, $v, $v / $accel];
}

/** 這個時間點的時速（公里）；資料不夠回傳 null */
function motion_speed(float $timeFraction, float $length, float $run, float $accel): ?float
{
    if ($length <= 0 || $run <= 0 || $accel <= 0) {
        return null;
    }
    $t = max(0.0, min(1.0, $timeFraction)) * $run;
    [$a, $v, $ta] = motion_profile($length, $run, $accel);
    $ms = $t <= $ta ? $a * $t : ($t <= $run - $ta ? $v : $a * ($run - $t));
    return max(0.0, $ms) * 3.6;
}

/** 時間比例 → 距離比例 */
function motion_distance(float $timeFraction, float $length, float $run, float $accel): float
{
    $t = max(0.0, min(1.0, $timeFraction));
    if ($length <= 0 || $run <= 0 || $accel <= 0) {
        return $t;
    }
    [$a, $v, $ta] = motion_profile($length, $run, $accel);
    $x = $t * $run;
    if ($x <= $ta) {
        $s = 0.5 * $a * $x * $x;
    } elseif ($x <= $run - $ta) {
        $s = 0.5 * $a * $ta * $ta + $v * ($x - $ta);
    } else {
        $s = $length - 0.5 * $a * ($run - $x) ** 2;
    }
    return max(0.0, min(1.0, $s / $length));
}
