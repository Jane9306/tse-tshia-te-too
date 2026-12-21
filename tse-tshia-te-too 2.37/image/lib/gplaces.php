<?php
// Google 地點搜尋（Places API (New)）：邊打字邊用 Autocomplete 找地標、地址；選了之後用 Place Details 拿座標。
// 同一次輸入用同一個 sessionToken，Google 會把「打字＋選一個」算成一次，比較省額度。結果存檔，重複查不再花錢。
define('GOOGLE_PLACES', env_flag('GOOGLE_PLACES', true) && (string) GOOGLE_MAPS_API_KEY !== '');
const GPLACES_AUTOCOMPLETE = 'https://places.googleapis.com/v1/places:autocomplete';
const GPLACES_DETAILS = 'https://places.googleapis.com/v1/places/';

function gplaces_request(string $url, string $method, ?array $body, string $fieldMask = ''): array
{
    $headers = ['Content-Type: application/json', 'X-Goog-Api-Key: ' . GOOGLE_MAPS_API_KEY];
    if ($fieldMask) {
        $headers[] = "X-Goog-FieldMask: $fieldMask";
    }
    $res = http_request($url, ['method' => $method, 'timeout' => 10, 'headers' => $headers,
        'body' => $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE)]);
    $data = json_decode($res['body'], true) ?: [];
    if ($res['status'] >= 400) {
        $msg = $data['error']['message'] ?? "HTTP {$res['status']}";
        if (str_contains($msg, 'not been used') || str_contains($msg, 'disabled')) {
            $msg = '這把 Google 金鑰還沒開啟「Places API (New)」，請到 Google Cloud Console 啟用';
        }
        throw new AppError("Google 地點搜尋：$msg", 502);
    }
    return $data;
}

/** 打字建議：[{id: 'gplace:...', name, detail, kind: 'place', source: 'google'}]（還沒有座標） */
function gplaces_autocomplete(string $q, ?float $lat, ?float $lon, string $session, int $limit = 5): array
{
    if (!GOOGLE_PLACES || mb_strlen($q) < 2) {
        return [];
    }
    $area = $lat !== null ? sprintf('%.2f,%.2f', $lat, $lon) : '';
    return cache_get('gplaces:ac:' . md5("$q|$area"), DAY, function () use ($q, $lat, $lon, $session, $limit) {
        $body = ['input' => $q, 'languageCode' => 'zh-TW', 'includedRegionCodes' => ['tw']];
        if ($session !== '') {
            $body['sessionToken'] = $session;
        }
        if ($lat !== null) {
            $body['locationBias'] = ['circle' => ['center' => ['latitude' => $lat, 'longitude' => $lon], 'radius' => 30000.0]];
        }
        $data = gplaces_request(GPLACES_AUTOCOMPLETE, 'POST', $body);
        $out = [];
        foreach ($data['suggestions'] ?? [] as $s) {
            $p = $s['placePrediction'] ?? null;
            if (!$p || empty($p['placeId'])) {
                continue;
            }
            $main = $p['structuredFormat']['mainText']['text'] ?? ($p['text']['text'] ?? '');
            $out[] = ['id' => 'gplace:' . $p['placeId'], 'name' => $main, 'detail' => $p['structuredFormat']['secondaryText']['text'] ?? '',
                'kind' => 'place', 'source' => 'google', 'lat' => null, 'lon' => null];
        }
        return array_slice($out, 0, $limit);
    }, ['error_ttl' => 60]);
}

/** 選了一個建議：拿名稱、地址、座標（存 30 天） */
function gplaces_details(string $placeId, string $session = ''): array
{
    if (!GOOGLE_PLACES) {
        throw new AppError('沒有設定 Google 金鑰', 503);
    }
    if (!preg_match('/^[A-Za-z0-9_-]{10,300}$/', $placeId)) {
        throw new AppError('地點代碼不對', 400);
    }
    return cache_get("gplaces:detail:$placeId", 30 * DAY, function () use ($placeId, $session) {
        $url = GPLACES_DETAILS . $placeId . '?languageCode=zh-TW' . ($session !== '' ? '&sessionToken=' . rawurlencode($session) : '');
        $d = gplaces_request($url, 'GET', null, 'id,displayName,formattedAddress,location');
        if (!isset($d['location']['latitude'])) {
            throw new AppError('Google 沒有這個地點的座標', 404);
        }
        return ['id' => 'gplace:' . $placeId, 'name' => $d['displayName']['text'] ?? '地點', 'detail' => preg_replace('/^\d{3,6}\s*/', '', (string) ($d['formattedAddress'] ?? '')),
            'kind' => 'place', 'source' => 'google', 'lat' => (float) $d['location']['latitude'], 'lon' => (float) $d['location']['longitude']];
    }, ['error_ttl' => 60]);
}
