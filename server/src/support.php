<?php

declare(strict_types=1);

function now_iso(): string { return (new DateTimeImmutable())->format(DateTimeInterface::ATOM); }

function today(): string { return (new DateTimeImmutable('today'))->format('Y-m-d'); }

function json_response($data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function request_json(): array {
    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function fail(int $status, string $error, string $message = ''): never {
    json_response(array_filter(['error'=>$error, 'message'=>$message], fn($v) => $v !== ''), $status);
}

/** Führt einen Schreibzugriff aus und meldet doppelte Werte als 422 statt als Serverfehler. */
function unique_or_fail(callable $write, string $message): void {
    try { $write(); }
    catch (PDOException $e) {
        if ($e->getCode() !== '23000') throw $e;
        fail(422, 'validation_error', $message);
    }
}

function slugify(string $s): string {
    $s = strtr($s, [
        'ä'=>'ae','ö'=>'oe','ü'=>'ue','Ä'=>'ae','Ö'=>'oe','Ü'=>'ue','ß'=>'ss',
        'ı'=>'i','İ'=>'i','ş'=>'s','Ş'=>'s','ç'=>'c','Ç'=>'c','ğ'=>'g','Ğ'=>'g',
        'â'=>'a','Â'=>'a','î'=>'i','Î'=>'i','û'=>'u','Û'=>'u','é'=>'e','è'=>'e',
    ]);
    $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
    return $s ?: 'client-' . time();
}

function is_web_request(): bool { return PHP_SAPI !== 'cli'; }

function http_json(string $url): ?array {
    // Web-Anfragen dürfen nie lange auf Fremd-APIs warten, der Cronjob schon.
    $timeout = is_web_request() ? 4 : 20;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>$timeout, CURLOPT_CONNECTTIMEOUT=>min($timeout, 5), CURLOPT_FOLLOWLOCATION=>true, CURLOPT_USERAGENT=>'MosqueScreen', CURLOPT_HTTPHEADER=>['Accept: application/json']]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($raw === false || $code >= 400) return null;
    } else {
        $ctx = stream_context_create(['http'=>['timeout'=>$timeout, 'header'=>"Accept: application/json\r\nUser-Agent: MosqueScreen"]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) return null;
    }
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : null;
}
