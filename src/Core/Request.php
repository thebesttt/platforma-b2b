<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    public array $params = [];

    /** Surowa treść zapytania. W testach ustawiana wprost. */
    public ?string $rawBody = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $files,
        public readonly array $server,
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = rawurldecode(parse_url($uri, PHP_URL_PATH) ?: '/');
        $path = '/' . trim($path, '/');
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $_POST,
            $_FILES,
            $_SERVER
        );
    }

    public function body(): string
    {
        return $this->rawBody ??= (string) file_get_contents('php://input');
    }

    /** Treść zapytania jako JSON (tablica); pusta tablica, gdy to nie jest poprawny obiekt JSON. */
    public function json(): array
    {
        $j = json_decode($this->body(), true);
        return is_array($j) ? $j : [];
    }

    public function header(string $name): string
    {
        return trim((string) ($this->server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? ''));
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->input($key, $default);
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input($key);
        return is_numeric($v) ? (int) $v : $default;
    }

    public function param(string $key): string
    {
        return (string) ($this->params[$key] ?? '');
    }

    /**
     * Adres odwiedzającego do limitów prób i dziennika.
     *
     * Render nie czyści nagłówka X-Forwarded-For, tylko dopisuje do niego adresy, więc jego pierwszą pozycję może zmyślić
     * odwiedzający. Na Render bierzemy adres z True-Client-IP, który ustawia brzeg sieci Cloudflare przed Render (tak radzi
     * wsparcie Render), a gdy go brak, z CF-Connecting-IP. Na innym hostingu wskaż nagłówek, który ustawia tamtejsze proxy
     * (CLIENT_IP_HEADER), albo wpisz REMOTE_ADDR, gdy przed aplikacją nie ma proxy.
     */
    public function ip(): string
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        $header = strtoupper(str_replace('-', '_', trim((string) Config::get('CLIENT_IP_HEADER'))));
        if ($header === 'REMOTE_ADDR') {
            return $remote;
        }
        $headers = match (true) {
            $header !== '' => [$header],
            Config::onRender() => ['TRUE_CLIENT_IP', 'CF_CONNECTING_IP', 'X_FORWARDED_FOR'],
            default => ['X_FORWARDED_FOR'],
        };
        foreach ($headers as $h) {
            $ip = trim(explode(',', (string) ($this->server['HTTP_' . $h] ?? ''))[0]);
            // Wartość, która nie jest adresem IP, nie trafia do limitów ani do dziennika.
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return $ip;
            }
        }
        return $remote;
    }

    public function isHttps(): bool
    {
        $proto = strtolower(explode(',', (string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]);
        return $proto === 'https' || (!empty($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off');
    }

    public function baseUrl(): string
    {
        // APP_URL jest opcjonalny: na Render adres usługi jest w RENDER_EXTERNAL_URL, a w ostateczności bierzemy go z zapytania.
        $configured = Config::appUrl();
        if ($configured !== '') {
            return $configured;
        }
        $host = preg_replace('/[^a-z0-9.:\-\[\]]/i', '', (string) ($this->server['HTTP_HOST'] ?? 'localhost'));
        return ($this->isHttps() ? 'https' : 'http') . '://' . $host;
    }

    /**
     * Adres panelu do linków w wiadomościach wysyłanych na prośbę osoby niezalogowanej (nowe hasło, potwierdzenie zgody,
     * powiadomienie o zapytaniu z widżetu). Nagłówek Host ustawia ten, kto wysyła zapytanie, więc poza pracą lokalną
     * bierzemy adres wyłącznie z konfiguracji. Pusty, gdy adresu nie ustawiono: wtedy wiadomość idzie bez linku albo wcale.
     */
    public function mailBaseUrl(): string
    {
        return Config::appUrl() !== '' || Config::isDev() ? $this->baseUrl() : '';
    }
}
