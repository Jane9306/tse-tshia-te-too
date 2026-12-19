<?php
// 路線規劃回傳的「路線形狀」→ 座標 [[經度, 緯度], ...]。可能是 HERE Flexible Polyline、Google Encoded Polyline、座標陣列或 GeoJSON。
const FLEX_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

function poly_plausible(array $pts): bool
{
    if (!$pts) {
        return false;
    }
    foreach ($pts as [$lon, $lat]) {
        if ($lon < 117.5 || $lon > 123.5 || $lat < 20.5 || $lat > 27.0) {
            return false;
        }
    }
    return true;
}

function unzigzag(int $v): int
{
    return ($v & 1) ? ~($v >> 1) : ($v >> 1);
}

function decode_flexible(string $text): ?array
{
    $values = [];
    $cur = $shift = 0;
    for ($i = 0, $n = strlen($text); $i < $n; $i++) {
        $v = strpos(FLEX_CHARS, $text[$i]);
        if ($v === false) {
            return null;
        }
        $cur |= ($v & 0x1F) << $shift;
        if ($v & 0x20) {
            $shift += 5;
        } else {
            $values[] = $cur;
            $cur = $shift = 0;
        }
    }
    if ($shift || count($values) < 2 || $values[0] !== 1) {
        return null;
    }
    $precision = $values[1] & 15;
    $step = (($values[1] >> 4) & 7) ? 3 : 2;
    $body = array_slice($values, 2);
    if (count($body) % $step) {
        return null;
    }
    $scale = 10 ** $precision;
    $pts = [];
    $lat = $lon = 0;
    for ($i = 0; $i < count($body); $i += $step) {
        $lat += unzigzag($body[$i]);
        $lon += unzigzag($body[$i + 1]);
        $pts[] = [$lon / $scale, $lat / $scale];
    }
    return $pts;
}

function decode_google(string $text, int $precision = 5): ?array
{
    $pts = [];
    $i = $lat = $lon = 0;
    $n = strlen($text);
    $scale = 10 ** $precision;
    while ($i < $n) {
        $d = [];
        for ($k = 0; $k < 2; $k++) {
            $shift = $result = 0;
            do {
                if ($i >= $n) {
                    return null;
                }
                $b = ord($text[$i++]) - 63;
                $result |= ($b & 0x1F) << $shift;
                $shift += 5;
            } while ($b >= 0x20);
            $d[] = ($result & 1) ? ~($result >> 1) : ($result >> 1);
        }
        $lat += $d[0];
        $lon += $d[1];
        $pts[] = [$lon / $scale, $lat / $scale];
    }
    return $pts;
}

function decode_any($shape): array
{
    if (!$shape) {
        return [];
    }
    if (is_array($shape) && ($shape['type'] ?? null) === 'LineString') {
        $pts = array_map(fn($c) => [(float) $c[0], (float) $c[1]], $shape['coordinates'] ?? []);
        return poly_plausible($pts) ? $pts : [];
    }
    if (is_array($shape) && array_is_list($shape)) {
        $pts = [];
        foreach ($shape as $c) {
            if (isset($c['lat'])) {
                $pts[] = [(float) ($c['lng'] ?? $c['lon']), (float) $c['lat']];
            } elseif (is_array($c) && count($c) >= 2) {
                $pts[] = [(float) $c[1], (float) $c[0]];
            }
        }
        if (!poly_plausible($pts)) {
            $pts = array_map(fn($p) => [$p[1], $p[0]], $pts);
        }
        return poly_plausible($pts) ? $pts : [];
    }
    if (is_string($shape)) {
        foreach ([fn($t) => decode_flexible($t), fn($t) => decode_google($t), fn($t) => decode_google($t, 6)] as $dec) {
            $pts = $dec($shape);
            if ($pts && poly_plausible($pts)) {
                return $pts;
            }
        }
    }
    return [];
}
