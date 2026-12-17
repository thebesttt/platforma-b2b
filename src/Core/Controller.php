<?php

declare(strict_types=1);

namespace App\Core;

abstract class Controller
{
    protected function view(string $template, array $data = [], string $layout = 'app'): Response
    {
        return Response::html(View::render($template, $data, $layout));
    }

    protected function redirect(string $to, ?string $flash = null, string $type = 'success'): Response
    {
        if ($flash !== null) {
            Session::flash($type, $flash);
        }
        return Response::redirect($to);
    }

    /**
     * Powrót na stronę, z której przyszło żądanie (nagłówek Referer), albo na $fallback. Tylko na stronę panelu:
     * host z Referer musi być hostem panelu, a ścieżka zaczyna się od jednego ukośnika i nie ma „\” ani znaków sterujących
     * (przeglądarki czytają „/\host” jak „//host”, czyli adres obcej strony).
     */
    protected function back(Request $r, string $fallback, ?string $flash = null, string $type = 'success'): Response
    {
        $ref = parse_url((string) ($r->server['HTTP_REFERER'] ?? ''));
        $to = $fallback;
        if (is_array($ref) && is_string($ref['path'] ?? null)) {
            $own = [
                strtolower((string) parse_url($r->baseUrl(), PHP_URL_HOST)),
                strtolower((string) preg_replace('/:\d+$/', '', (string) ($r->server['HTTP_HOST'] ?? ''))),
            ];
            $path = $ref['path'] . (($ref['query'] ?? '') !== '' ? '?' . $ref['query'] : '');
            if (in_array(strtolower((string) ($ref['host'] ?? '')), $own, true) && str_starts_with($path, '/') && !str_starts_with($path, '//')
                && !preg_match('/[\\\\\x00-\x1f\x7f]/', $path)) {
                $to = $path;
            }
        }
        return $this->redirect($to, $flash, $type);
    }

    protected function notFound(string $what = 'Nie znaleziono'): Response
    {
        return Response::html(View::render('errors/message', ['title' => $what, 'message' => 'Element nie istnieje albo nie należy do Twojej firmy.']), 404);
    }

    protected function db(): Db
    {
        return Db::get();
    }

    protected function orgId(): int
    {
        return Auth::orgId();
    }
}
