<?php
declare(strict_types=1);

namespace ObedPrint\Core;

/**
 * Same-origin deployments (XAMPP, or Vercel rewriting /api to this backend) need no CORS.
 * Cross-origin deployments list the frontend origin(s) in ALLOWED_ORIGINS (comma separated).
 */
final class Cors
{
    public static function allowedOrigins(): array
    {
        return array_values(array_filter(array_map(
            static fn ($o) => rtrim(trim($o), '/'),
            explode(',', Env::get('ALLOWED_ORIGINS', ''))
        )));
    }

    public static function handle(Request $req): void
    {
        $origin = $req->header('Origin');
        if ($origin === null || $origin === '') {
            return;
        }
        $origin = rtrim($origin, '/');
        $allowed = in_array($origin, self::allowedOrigins(), true);
        if ($allowed) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin');
            header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
            header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
            header('Access-Control-Max-Age: 600');
        }
        if ($req->method === 'OPTIONS') {
            http_response_code($allowed ? 204 : 403);
            exit;
        }
        // Reject state-changing requests from an origin that is neither allowed nor this server itself.
        if (!in_array($req->method, ['GET', 'HEAD'], true) && !$allowed) {
            $host = strtolower((string) ($req->server['HTTP_HOST'] ?? ''));
            $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : ''));
            if ($originHost !== $host) {
                // A rewriting proxy (Vercel) forwards the browser's Origin; allow it only when listed in ALLOWED_ORIGINS.
                throw new HttpException(403, 'Request origin is not allowed.');
            }
        }
    }
}
