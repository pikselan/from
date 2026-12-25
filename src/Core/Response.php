<?php

declare(strict_types=1);

namespace From\Core;

final class Response
{
    /**
     * Send standard JSON success payload.
     * @param array<string, mixed> $data
     */
    public static function json(array $data = [], int $status = 200, array $headers = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        foreach ($headers as $name => $val) {
            header($name . ': ' . $val);
        }
        echo json_encode(array_merge(['ok' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Send standard JSON error payload with consistent contract (400, 401, 403, 404, 429, 500).
     * @param array<string, mixed> $details
     * @param array<string, string> $headers
     */
    public static function error(
        string $code,
        string $message,
        int $status = 400,
        array $details = [],
        array $headers = []
    ): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        foreach ($headers as $name => $val) {
            header($name . ': ' . $val);
        }
        $payload = [
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
        if ($details !== []) {
            $payload['error']['details'] = $details;
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Parse JSON or form request body safely.
     * @return array<string, mixed>
     */
    public static function requestBody(): array
    {
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            if ($raw === false || trim($raw) === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        if (!empty($_POST)) {
            /** @var array<string, mixed> $post */
            $post = $_POST;
            return $post;
        }
        $raw = file_get_contents('php://input');
        if ($raw !== false && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    /**
     * Send consistent security headers for HTML views.
     */
    public static function htmlSecurityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    }

    /**
     * Send strict privacy & no-cache headers for the collector endpoint.
     */
    public static function collectorSecurityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-Robots-Tag: noindex, nofollow');
    }
}
