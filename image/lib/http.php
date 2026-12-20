<?php
// 向外部網站要資料（TDX、市政府公車資料、臺北捷運 API……）。
// 課堂上用 file_get_contents；這裡改用 curl，因為要拿到 HTTP 狀態碼、回應標頭，也能設定逾時。

/**
 * 回傳 ['status' => 200, 'headers' => ['content-type' => '...'], 'body' => '...']。
 * $opt：method、headers（陣列，例如 ['Authorization: Bearer xxx']）、body、timeout（秒）
 */
function http_request(string $url, array $opt = []): array
{
    if (isset($GLOBALS['HTTP_FAKE'])) {  // 測試用：不連網路，改用假的回應
        return ($GLOBALS['HTTP_FAKE'])($url, $opt);
    }
    $ch = curl_init($url);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $opt['timeout'] ?? 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_ENCODING => '',  // 自動解開 gzip
        CURLOPT_USERAGENT => 'tse-tshia-te-too/1.0 (NTU WebGIS)',
        CURLOPT_HTTPHEADER => $opt['headers'] ?? [],
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    $method = strtoupper($opt['method'] ?? 'GET');
    if ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }
    if (isset($opt['body'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opt['body']);
    }
    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        $host = parse_url($url, PHP_URL_HOST);
        throw new AppError("連不上 {$host}：$err", 502);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

/** GET 一個 JSON 網址，回傳解開的陣列 */
function http_json(string $url, array $opt = [])
{
    $resp = http_request($url, $opt);
    if ($resp['status'] >= 400) {
        $host = parse_url($url, PHP_URL_HOST);
        throw new AppError("$host 回應 HTTP {$resp['status']}", 502);
    }
    $data = json_decode($resp['body'], true);
    if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
        throw new AppError('回應不是 JSON：' . mb_substr(trim($resp['body']), 0, 120), 502);
    }
    return $data;
}
