<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    public array $params = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $files,
        private readonly array $server,
        private readonly string $rawBody = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $base = rtrim((string) App::config('base_path', ''), '/');
        if ($base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base)) ?: '/';
        }
        $raw = file_get_contents('php://input') ?: '';
        $post = $_POST;
        if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            $post = json_decode($raw, true) ?: [];
        }
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), '/' . trim($uri, '/'), $_GET, $post, $_FILES, $_SERVER, $raw);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        // Under PHP-FPM/CGI (one.com) Apache only hands the Authorization header to PHP when
        // .htaccess forwards it, and after the front-controller rewrite it arrives as
        // REDIRECT_HTTP_AUTHORIZATION. Without this fallback every API call looks keyless (401).
        return $this->server[$key] ?? $this->server['REDIRECT_' . $key] ?? null;
    }

    public function wantsJson(): bool
    {
        return str_contains($this->header('Accept') ?? '', 'application/json')
            || str_contains($this->server['CONTENT_TYPE'] ?? '', 'application/json');
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '');
    }
}
