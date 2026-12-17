<?php

declare(strict_types=1);

namespace App\Modules\Ai;

use App\Core\Config;
use App\Core\Http;

/**
 * Klient Claude (Anthropic Messages API). Bez klucza ANTHROPIC_API_KEY funkcje AI są wyłączone,
 * a aplikacja korzysta z analizy regułowej treści ogłoszenia.
 */
final class Claude
{
    public const URL = 'https://api.anthropic.com/v1/messages';

    /** Firma i rodzaj użycia dla zapytań spoza zalogowanej sesji (czat w widżecie, zadania w tle). Null: bierzemy zalogowaną firmę. */
    private static ?array $scope = null;

    public static function enabled(): bool
    {
        return (string) Config::get('ANTHROPIC_API_KEY') !== '';
    }

    /**
     * Wykonuje funkcję z użyciami AI przypisanymi do podanej firmy. $kind: ops (funkcje panelu) albo chat (czat na stronie).
     * Potrzebne tam, gdzie nikt nie jest zalogowany: widżet na stronie klienta i zadania dzienne.
     */
    public static function as(int $orgId, string $kind, callable $fn): mixed
    {
        $before = self::$scope;
        self::$scope = [$orgId, $kind === 'chat' ? 'chat' : 'ops'];
        try {
            return $fn();
        } finally {
            self::$scope = $before;
        }
    }

    /** @return array{0: int, 1: string} firma i rodzaj użycia dla bieżącego zapytania */
    private static function scope(): array
    {
        return self::$scope ?? [\App\Core\Auth::orgId(), 'ops'];
    }

    /**
     * @param ?string $cachedContext Długa, powtarzalna część zapytania (dokumentacja przetargu, biblioteka firmy).
     *   Trafia na początek wiadomości z oznaczeniem pamięci podręcznej: kolejne zapytania o tę samą dokumentację
     *   w ciągu kilku minut (analiza, potem pytania) są rozliczane ułamkiem ceny.
     * @return array{ok: bool, text?: string, error?: string, usage?: array}
     */
    public static function complete(string $system, string $user, int $maxTokens = 4000, ?string $cachedContext = null, array $history = []): array
    {
        if (!self::enabled()) {
            return ['ok' => false, 'error' => 'Funkcje AI są wyłączone: brak klucza ANTHROPIC_API_KEY.'];
        }
        // Przydział AI z pakietu firmy, rezerwowany przed wywołaniem. Zapytania bez firmy (test połączenia administratora,
        // wiersz poleceń) nie są liczone.
        [$orgId, $kind] = self::scope();
        $month = null;
        if ($orgId > 0 && ($month = \App\Core\Plans::aiReserve($orgId, $kind)) === null) {
            return ['ok' => false, 'limit' => true, 'error' => \App\Core\Plans::aiLimitMessage($orgId)];
        }
        $model = \App\Core\Plans::model($orgId);
        $messages = self::turns($history, $user);
        if ($cachedContext !== null && trim($cachedContext) !== '') {
            // Dokumentacja na początku pierwszej wiadomości: ta sama pozycja przy każdym pytaniu, więc działa pamięć podręczna.
            $messages[0]['content'] = [
                ['type' => 'text', 'text' => $cachedContext, 'cache_control' => ['type' => 'ephemeral']],
                ['type' => 'text', 'text' => $messages[0]['content']],
            ];
        }
        // Czat na stronie klienta: krótszy limit i jedno ponowienie, żeby odwiedzający nie czekał dłużej niż widżet.
        [$timeout, $retries] = $kind === 'chat' ? [40, 1] : [180, 2];
        $r = self::post([
            'model' => $model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => $messages,
        ], $timeout, $retries);
        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($j)) {
            // Usługa nie odpowiedziała: użycie wraca do przydziału firmy.
            if ($month !== null) {
                \App\Core\Plans::aiRelease($orgId, $kind, $month);
            }
            return ['ok' => false, 'error' => self::failure($r, $j)];
        }
        $text = '';
        foreach ((array) ($j['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        $usage = (array) ($j['usage'] ?? []);
        // Zużycie: tokeny do licznika pakietu (użycie zarezerwowane wyżej) i wpis w dzienniku.
        try {
            if ($month !== null) {
                \App\Core\Plans::aiRecord($orgId, $kind, $usage, $month);
            }
            \App\Core\AuditLog::add('ai.call', null, null, [
                'model' => $model, 'kind' => $kind,
                'input' => (int) ($usage['input_tokens'] ?? 0),
                'cache_write' => (int) ($usage['cache_creation_input_tokens'] ?? 0),
                'cache_read' => (int) ($usage['cache_read_input_tokens'] ?? 0),
                'output' => (int) ($usage['output_tokens'] ?? 0),
            ]);
        } catch (\Throwable) {
            // brak dziennika nie może zablokować odpowiedzi
        }
        if (($j['stop_reason'] ?? '') === 'max_tokens') {
            return ['ok' => false, 'error' => 'Odpowiedź modelu była za długa i została ucięta. Spróbuj ponownie albo zadaj węższe pytanie.'];
        }
        // Jedna konwencja w całej aplikacji: zwykły łącznik zamiast pauzy i półpauzy, także w tekstach z AI
        // (oferty, wiadomości, analizy).
        $text = str_replace(["\u{2013}", "\u{2014}"], '-', $text);
        return ['ok' => true, 'text' => $text, 'usage' => $usage];
    }

    /**
     * Wiadomości do API: wcześniejsze wypowiedzi (najstarsza pierwsza) i bieżące pytanie. API wymaga, by rozmowa zaczynała się
     * od użytkownika i by role się przeplatały, więc wypowiedzi asystenta na początku pomijamy, a sąsiednie tej samej roli łączymy.
     * @param array<int, array{0: string, 1: string}> $history pary [rola, tekst]: user albo assistant
     * @return array<int, array{role: string, content: string}>
     */
    public static function turns(array $history, string $user): array
    {
        $out = [];
        foreach ([...$history, ['user', $user]] as [$role, $text]) {
            $role = $role === 'assistant' ? 'assistant' : 'user';
            $text = (string) $text;
            if (trim($text) === '' || ($out === [] && $role === 'assistant')) {
                continue;
            }
            if ($out !== [] && $out[count($out) - 1]['role'] === $role) {
                $out[count($out) - 1]['content'] .= "\n\n" . $text;
            } else {
                $out[] = ['role' => $role, 'content' => $text];
            }
        }
        return $out ?: [['role' => 'user', 'content' => $user]];
    }

    /** Tokeny wyszukiwania do licznika pakietu (użycie zarezerwowane przed wywołaniem) i wpis w dzienniku. */
    private static function recordSearch(int $orgId, string $kind, ?string $month, string $model, array $usage, int $searches): void
    {
        try {
            if ($month !== null) {
                \App\Core\Plans::aiRecord($orgId, $kind, $usage, $month);
            }
            \App\Core\AuditLog::add('ai.search', null, null, ['model' => $model, 'kind' => $kind, 'searches' => $searches, 'input' => $usage['input_tokens'], 'output' => $usage['output_tokens']]);
        } catch (\Throwable) {
            // brak dziennika nie może zablokować odpowiedzi
        }
    }

    /** Wersja narzędzia wyszukiwarki w Messages API: podstawowa, wywoływana bezpośrednio przez model. */
    public const SEARCH_TOOL = 'web_search_20250305';

    /**
     * Zapytanie z wyszukiwarką internetową (narzędzie web search po stronie Anthropic): model sam szuka i odpowiada z podaniem źródeł.
     *
     * Zwracamy tekst odpowiedzi i listę stron, które wyszukiwarka naprawdę zwróciła. Dzięki tej liście wywołujący może odrzucić
     * adresy, których w wynikach nie było, czyli wymyślone przez model. Jedno wywołanie liczy się jako jedno użycie AI z pakietu,
     * a liczba wyszukiwań jest ograniczona parametrem $maxSearches (każde wyszukiwanie jest dodatkowo płatne u dostawcy).
     * Wywołanie jest napisane według dokumentacji narzędzia i sprawdzone na odpowiedziach w jej formacie.
     *
     * @return array{ok: bool, text?: string, sources?: array<string, array{title: string, age: string}>, quotes?: array<string, string>, searches?: int, usage?: array, error?: string, limit?: bool}
     */
    public static function search(string $system, string $user, int $maxSearches = 5, int $maxTokens = 4000): array
    {
        if (!self::enabled()) {
            return ['ok' => false, 'error' => 'Funkcje AI są wyłączone: brak klucza ANTHROPIC_API_KEY.'];
        }
        [$orgId, $kind] = self::scope();
        $month = null;
        if ($orgId > 0 && ($month = \App\Core\Plans::aiReserve($orgId, $kind)) === null) {
            return ['ok' => false, 'limit' => true, 'error' => \App\Core\Plans::aiLimitMessage($orgId)];
        }
        // Wyszukiwanie zawsze na głównym modelu: tańszy model z pakietu Podstawowego gorzej ocenia źródła.
        $model = (string) Config::get('AI_MODEL');
        $messages = [['role' => 'user', 'content' => $user]];
        $text = '';
        $sources = [];
        $quotes = [];
        $usage = ['input_tokens' => 0, 'output_tokens' => 0];
        $searches = 0;
        $stop = '';
        // Długie wyszukiwanie API może wstrzymać (pause_turn): odsyłamy wtedy odpowiedź bez zmian i model kończy turę.
        for ($round = 0; $round < 4; $round++) {
            $r = self::post([
                'model' => $model,
                'max_tokens' => $maxTokens,
                'system' => $system,
                'messages' => $messages,
                'tools' => [[
                    'type' => self::SEARCH_TOOL, 'name' => 'web_search', 'max_uses' => max(1, min(10, $maxSearches)),
                    'user_location' => ['type' => 'approximate', 'country' => 'PL', 'timezone' => 'Europe/Warsaw'],
                ]],
            ], 240, 1);
            $j = json_decode($r['body'], true);
            if ($r['status'] !== 200 || !is_array($j)) {
                // Błąd w pierwszej rundzie: nic nie zostało zużyte, użycie wraca do przydziału. Błąd w dalszej rundzie:
                // wcześniejsze rundy kosztowały, więc użycie zostaje, a ich tokeny trafiają do licznika i dziennika.
                if ($round === 0) {
                    if ($month !== null) {
                        \App\Core\Plans::aiRelease($orgId, $kind, $month);
                    }
                } else {
                    self::recordSearch($orgId, $kind, $month, $model, $usage, $searches);
                }
                $msg = is_array($j) ? (string) ($j['error']['message'] ?? '') : '';
                if (stripos($msg, 'web search') !== false && stripos($msg, 'not enabled') !== false) {
                    return ['ok' => false, 'error' => 'Wyszukiwarka internetowa jest wyłączona na koncie dostawcy AI. Włącza ją administrator panelu w ustawieniach konta Anthropic.'];
                }
                return ['ok' => false, 'error' => self::failure($r, $j)];
            }
            foreach ((array) ($j['content'] ?? []) as $block) {
                $type = (string) ($block['type'] ?? '');
                if ($type === 'text') {
                    $text .= (string) ($block['text'] ?? '');
                    foreach ((array) ($block['citations'] ?? []) as $c) {
                        if (is_array($c) && !empty($c['url']) && !empty($c['cited_text'])) {
                            $quotes[(string) $c['url']] ??= (string) $c['cited_text'];
                        }
                    }
                } elseif ($type === 'web_search_tool_result' && array_is_list((array) ($block['content'] ?? []))) {
                    foreach ((array) $block['content'] as $res) {
                        if (is_array($res) && ($res['type'] ?? '') === 'web_search_result' && !empty($res['url'])) {
                            $sources[(string) $res['url']] = ['title' => (string) ($res['title'] ?? ''), 'age' => (string) ($res['page_age'] ?? '')];
                        }
                    }
                }
            }
            $u = (array) ($j['usage'] ?? []);
            $usage['input_tokens'] += (int) ($u['input_tokens'] ?? 0) + (int) ($u['cache_read_input_tokens'] ?? 0) + (int) ($u['cache_creation_input_tokens'] ?? 0);
            $usage['output_tokens'] += (int) ($u['output_tokens'] ?? 0);
            $searches += (int) ($u['server_tool_use']['web_search_requests'] ?? 0);
            $stop = (string) ($j['stop_reason'] ?? '');
            if ($stop !== 'pause_turn') {
                break;
            }
            $messages[] = ['role' => 'assistant', 'content' => $j['content']];
        }
        self::recordSearch($orgId, $kind, $month, $model, $usage, $searches);
        if ($stop === 'max_tokens') {
            return ['ok' => false, 'error' => 'Odpowiedź modelu była za długa i została ucięta. Zawęź opis tego, czego szukasz.'];
        }
        if ($stop === 'pause_turn') {
            return ['ok' => false, 'error' => 'Wyszukiwanie trwało zbyt długo i zostało przerwane. Spróbuj ponownie z węższym opisem.'];
        }
        $clean = static fn (string $t): string => str_replace(["\u{2013}", "\u{2014}"], '-', $t);
        return ['ok' => true, 'text' => $clean($text), 'sources' => $sources, 'quotes' => array_map($clean, $quotes), 'searches' => $searches, 'usage' => $usage];
    }

    /** Kody, po których warto spróbować jeszcze raz: limit zapytań, przeciążenie (529) i chwilowe błędy serwera. */
    private const RETRY_STATUS = [429, 500, 502, 503, 504, 529];

    /** Najdłuższe czekanie przed ponowieniem, nawet gdy API prosi o dłuższe (nagłówek retry-after). */
    private const RETRY_MAX_WAIT = 10;

    /** Ile razy ponowiono zapytanie w bieżącym procesie (do testów i dziennika). */
    public static int $retried = 0;

    /**
     * Zapytanie do Messages API z ponowieniem przy przeciążeniu i chwilowym błędzie.
     *
     * Nie ponawiamy po przekroczeniu limitu czasu: model mógł już przygotować odpowiedź, a drugie czekanie podwoiłoby czas.
     * Użycie z pakietu liczymy dopiero po udanej odpowiedzi, więc ponowienie nie zużywa przydziału.
     *
     * @return array{status: int, headers: array, body: string, error?: string}
     */
    private static function post(array $payload, int $timeout, int $retries): array
    {
        $headers = ['x-api-key' => (string) Config::get('ANTHROPIC_API_KEY'), 'anthropic-version' => '2023-06-01'];
        for ($attempt = 0; ; $attempt++) {
            $r = Http::postJson(self::URL, $payload, $headers, $timeout);
            $retryable = in_array($r['status'], self::RETRY_STATUS, true) || ($r['status'] === 0 && !self::timedOut($r));
            if (!$retryable || $attempt >= $retries) {
                return $r;
            }
            $wait = self::retryWait($r, $attempt);
            self::$retried++;
            error_log('[ai] odpowiedź ' . $r['status'] . ($r['status'] === 0 ? ' (' . ($r['error'] ?? '') . ')' : '') . ', ponowienie ' . ($attempt + 1) . ' za ' . $wait . ' s');
            // W testach odpowiedzi są zapisane, więc nie czekamy naprawdę.
            if ((string) Config::get('HTTP_FIXTURES') === '' && $wait > 0) {
                sleep($wait);
            }
        }
    }

    /** Sekundy przed ponowieniem: z nagłówka retry-after (najwyżej RETRY_MAX_WAIT), inaczej 2 s, potem 5 s. */
    public static function retryWait(array $r, int $attempt): int
    {
        $h = $r['headers']['retry-after'] ?? null;
        $h = is_array($h) ? ($h[0] ?? null) : $h;
        if (is_string($h) && ctype_digit(trim($h))) {
            return max(1, min(self::RETRY_MAX_WAIT, (int) trim($h)));
        }
        return $attempt === 0 ? 2 : 5;
    }

    private static function timedOut(array $r): bool
    {
        return stripos((string) ($r['error'] ?? ''), 'timed out') !== false || stripos((string) ($r['error'] ?? ''), 'timeout') !== false;
    }

    /** Komunikat dla użytkownika po nieudanym zapytaniu (już po ponowieniach). */
    private static function failure(array $r, mixed $j): string
    {
        if (in_array($r['status'], [429, 529], true)) {
            return 'Model AI jest teraz przeciążony. Spróbuj ponownie za kilka minut.';
        }
        if ($r['status'] === 0 && self::timedOut($r)) {
            return 'Model AI nie odpowiedział w wyznaczonym czasie. Spróbuj ponownie.';
        }
        $msg = is_array($j) ? (string) ($j['error']['message'] ?? '') : (string) ($r['error'] ?? '');
        return 'Model AI nie odpowiedział poprawnie' . ($msg !== '' ? ': ' . $msg : '.');
    }

    /** Wyciąga obiekt JSON z odpowiedzi modelu (także gdy jest w bloku ```json). */
    public static function json(string $text): ?array
    {
        // Najpierw cała odpowiedź, potem każdy blok kodu osobno (model bywa, że dopisze drugi blok z przykładem),
        // na końcu tekst od pierwszej „{” do ostatniej „}”. Zachłanne „\{.*\}” sklejało dwa bloki w jeden nieprawidłowy JSON.
        $candidates = [trim($text)];
        if (preg_match_all('/```(?:json)?\s*(.*?)```/s', $text, $m)) {
            array_push($candidates, ...array_map('trim', $m[1]));
        }
        $a = strpos($text, '{');
        $b = strrpos($text, '}');
        if ($a !== false && $b !== false && $b > $a) {
            $candidates[] = substr($text, $a, $b - $a + 1);
        }
        foreach ($candidates as $c) {
            $j = json_decode($c, true);
            if (is_array($j)) {
                return $j;
            }
        }
        return null;
    }
}
