<?php
/** Krótkie funkcje używane w widokach i kodzie. */

declare(strict_types=1);

use App\Core\Config;
use App\Core\Csrf;

function e(mixed $value): string
{
    if (is_array($value) || is_object($value)) {
        $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
    }
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Dowolna wartość (np. pole z odpowiedzi modelu AI) jako tekst jednej linii logicznej. */
function to_text(mixed $v): string
{
    if (is_string($v)) {
        return trim($v);
    }
    if (is_scalar($v)) {
        return (string) $v;
    }
    if (is_array($v)) {
        return trim(implode('; ', array_map('to_text', $v)));
    }
    return '';
}

function url(string $path = '/', array $query = []): string
{
    $q = $query ? '?' . http_build_query($query) : '';
    return $path . $q;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Csrf::token()) . '">';
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function config(string $key, mixed $default = null): mixed
{
    return Config::get($key, $default);
}

/** Data i godzina w strefie Europe/Warsaw z zapisu UTC. */
function local_dt(?string $utc, string $format = 'd.m.Y H:i'): string
{
    if (!$utc) {
        return '';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Europe/Warsaw'))->format($format);
    } catch (Throwable) {
        return '';
    }
}

function local_date(?string $utc): string
{
    return local_dt($utc, 'd.m.Y');
}

/** Liczba dni od teraz do daty (ujemna = w przeszłości). */
function days_until(?string $utc): ?int
{
    if (!$utc) {
        return null;
    }
    $d = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp() - time();
    return (int) floor($d / 86400);
}

function money_pl(float|int|string|null $value, string $currency = 'zł'): string
{
    if ($value === null || $value === '') {
        return '';
    }
    // Twarda spacja: kwota nie rozdziela się między wiersze.
    return number_format((float) $value, 2, ',', "\u{00A0}") . "\u{00A0}" . $currency;
}

function short_money(float|int|string|null $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $v = (float) $value;
    if ($v >= 1_000_000) {
        return str_replace('.', ',', rtrim(rtrim(number_format($v / 1_000_000, 1, '.', ''), '0'), '.')) . ' mln zł';
    }
    if ($v >= 1_000) {
        return number_format($v / 1000, 0, ',', ' ') . ' tys. zł';
    }
    return number_format($v, 0, ',', ' ') . ' zł';
}

/** Odmiana liczebników: plural(5, 'przetarg', 'przetargi', 'przetargów'). */
function plural(int $n, string $one, string $few, string $many): string
{
    $n = abs($n);
    if ($n === 1) {
        return $one;
    }
    $mod10 = $n % 10;
    $mod100 = $n % 100;
    if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
        return $few;
    }
    return $many;
}

/** Tekst do wyszukiwania: małe litery, bez polskich znaków i interpunkcji. */
function search_text(string $s): string
{
    $s = mb_strtolower($s);
    $s = strtr($s, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z']);
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s) ?? '';
    return trim($s);
}

function truncate(string $s, int $len): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return mb_strlen($s) > $len ? rtrim(mb_substr($s, 0, $len - 1)) . '…' : $s;
}

function json_out(mixed $v): string
{
    // JSON_INVALID_UTF8_SUBSTITUTE: błędny znak w danych z zewnętrznego serwisu nie może przerwać zapisu.
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function json_in(?string $s): array
{
    if ($s === null || $s === '') {
        return [];
    }
    $v = json_decode($s, true);
    return is_array($v) ? $v : [];
}

/** Ścieżka bieżącej strony (bez parametrów). */
function current_path(): string
{
    return App\Core\App::$request?->path ?? '/';
}

/** Klasa „on” dla aktywnej pozycji menu. */
function nav_on(string $prefix): string
{
    $p = current_path();
    return ($p === $prefix || str_starts_with($p, rtrim($prefix, '/') . '/')) ? ' class="on" aria-current="page"' : '';
}

/** Chip z poziomem ryzyka płatniczego (0-100). */
function risk_chip(?int $score): string
{
    if ($score === null) {
        return '<span class="chip neutral">Nie sprawdzono</span>';
    }
    [$cls, $label] = match (true) {
        $score >= 70 => ['high', 'Wysokie'],
        $score >= 45 => ['mid', 'Podwyższone'],
        $score >= 20 => ['mid', 'Umiarkowane'],
        default => ['low', 'Niskie'],
    };
    return '<span class="chip ' . $cls . '">' . $label . ' · ' . $score . '/100</span>';
}

/** Kolor oceny dopasowania przetargu. */
function score_class(int $score): string
{
    return $score >= 85 ? 'low' : ($score >= 60 ? 'info' : 'neutral');
}

/** Tekst ze znacznikami ⟦źródło: …⟧ / ⟦sprawdź⟧ jako HTML z etykietami źródeł. */
function marked_html(string $text): string
{
    $out = [];
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        if (trim($line) === '') {
            continue;
        }
        $nosrc = str_contains($line, '⟦sprawdź⟧');
        $h = e($line);
        $h = preg_replace('/\s*⟦źródło:\s*([^⟧]*)⟧/u', ' <span class="src ok">$1</span>', $h) ?? $h;
        $h = str_replace('⟦sprawdź⟧', '<span class="chip high">Brak źródła - sprawdź lub usuń</span>', $h);
        $out[] = '<p' . ($nosrc ? ' class="nosrc"' : '') . '>' . $h . '</p>';
    }
    return implode("\n", $out);
}

/** Adres do atrybutu href: tylko http(s) i ścieżki lokalne, inaczej „#” (ochrona przed javascript: itp.). */
function safe_url(?string $url): string
{
    $url = trim((string) $url);
    if ($url !== '' && (preg_match('#^https?://#i', $url) || ($url[0] === '/' && !str_starts_with($url, '//')))) {
        return $url;
    }
    return '#';
}

/** Adres pliku statycznego z wersją z czasu modyfikacji - po wdrożeniu przeglądarka pobiera nowy plik. */
function asset(string $path): string
{
    $file = APP_ROOT . '/public' . $path;
    return $path . '?v=' . (is_file($file) ? substr((string) filemtime($file), -8) : APP_VERSION);
}

/**
 * Usuwa z początku i końca tekstu odstępy oraz cudzysłowy, także typograficzne.
 * Wbudowane trim() działa na bajtach: lista ze znakami „ ” ucinała pojedyncze bajty i psuła kodowanie UTF-8.
 */
function utrim(string $s): string
{
    $s = mb_scrub($s, 'UTF-8');
    return preg_replace('/^[\s\x{00A0}„”“"«»\x{2018}\x{2019}\x{201A}]+|[\s\x{00A0}„”“"«»\x{2018}\x{2019}\x{201A}]+$/u', '', $s) ?? trim($s);
}

/** Dzisiejsza data w czasie polskim (RRRR-MM-DD). */
function today_pl(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw')))->format('Y-m-d');
}

/** Ile dni zostało do daty kalendarzowej (0 = dziś, ujemna = po terminie). Null, gdy daty nie ma. */
function days_to_date(?string $ymd): ?int
{
    $ymd = substr((string) $ymd, 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return null;
    }
    return (int) round((strtotime($ymd . ' 00:00:00 UTC') - strtotime(today_pl() . ' 00:00:00 UTC')) / 86400);
}

/** Data z pola formularza (RRRR-MM-DD) albo null. */
function form_date(string $s): ?string
{
    $s = trim($s);
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $s : null;
}

/** Liczba z odstępem co trzy cyfry i przecinkiem dziesiętnym („12 345”, „7,1”). */
function num_pl(int|float|null $n, int $decimals = 0): string
{
    return $n === null ? '-' : number_format((float) $n, $decimals, ',', "\u{a0}");
}

/** Ułamek jako procent („4,2%”). */
function pct_pl(?float $ratio, int $decimals = 1): string
{
    return $ratio === null ? '-' : number_format(100 * $ratio, $decimals, ',', "\u{a0}") . '%';
}

/**
 * Zmiana względem poprzedniego okresu jako znacznik HTML („+12%”, „-8%”). Znak plus albo minus niesie kierunek, kolor go tylko wzmacnia.
 * $lowerIsBetter: dla pozycji w wynikach spadek liczby to poprawa.
 */
function delta_html(int|float|null $now, int|float|null $was, bool $lowerIsBetter = false, bool $absolute = false): string
{
    if ($now === null || $was === null || (!$absolute && (float) $was == 0.0)) {
        return '';
    }
    $diff = (float) $now - (float) $was;
    $text = $absolute
        ? ($diff > 0 ? '+' : ($diff < 0 ? '-' : '')) . num_pl(abs($diff), 1)
        : ($diff > 0 ? '+' : ($diff < 0 ? '-' : '')) . num_pl(abs(100 * $diff / (float) $was), abs($diff / (float) $was) < 0.1 ? 1 : 0) . '%';
    $good = $lowerIsBetter ? $diff < 0 : $diff > 0;
    $class = abs($diff) < 1e-9 ? 'flat' : ($good ? 'up' : 'down');
    return '<span class="delta ' . $class . '">' . $text . '</span>';
}

/**
 * Komórka pliku CSV w cudzysłowie. Wartość, która zaczyna się od znaku formuły (także po spacjach) albo od tabulatora
 * czy powrotu karetki, dostaje apostrof: arkusz nie wykona jej jako formuły (OWASP: CSV Injection).
 */
function csv_cell(mixed $v): string
{
    $v = (string) $v;
    if (preg_match('/^(?:\s|\xC2\xA0)*[=+\-@]|^[\t\r]/', $v)) {
        $v = "'" . $v;
    }
    return '"' . str_replace('"', '""', $v) . '"';
}

/**
 * Tekst w starszym polskim kodowaniu (Windows-1250 albo ISO-8859-2) w UTF-8. mbstring nie zna Windows-1250
 * (mb_convert_encoding rzuca wtedy błąd), a iconv nie zawsze jest dostępny, więc Windows-1250 zamieniamy własną tabelą.
 */
function legacy_to_utf8(string $s, string $from = 'Windows-1250'): string
{
    static $cp1250 = null;
    if (strcasecmp($from, 'Windows-1250') !== 0) {
        return in_array($from, mb_list_encodings(), true) ? (string) mb_convert_encoding($s, 'UTF-8', $from) : mb_scrub($s, 'UTF-8');
    }
    $cp1250 ??= [
        "\x80" => "\u{20AC}", "\x81" => '', "\x82" => "\u{201A}", "\x83" => '', "\x84" => "\u{201E}", "\x85" => "\u{2026}",
        "\x86" => "\u{2020}", "\x87" => "\u{2021}", "\x88" => '', "\x89" => "\u{2030}", "\x8A" => "\u{0160}", "\x8B" => "\u{2039}",
        "\x8C" => "\u{015A}", "\x8D" => "\u{0164}", "\x8E" => "\u{017D}", "\x8F" => "\u{0179}", "\x90" => '', "\x91" => "\u{2018}",
        "\x92" => "\u{2019}", "\x93" => "\u{201C}", "\x94" => "\u{201D}", "\x95" => "\u{2022}", "\x96" => "\u{2013}", "\x97" => "\u{2014}",
        "\x98" => '', "\x99" => "\u{2122}", "\x9A" => "\u{0161}", "\x9B" => "\u{203A}", "\x9C" => "\u{015B}", "\x9D" => "\u{0165}",
        "\x9E" => "\u{017E}", "\x9F" => "\u{017A}", "\xA0" => "\u{00A0}", "\xA1" => "\u{02C7}", "\xA2" => "\u{02D8}", "\xA3" => "\u{0141}",
        "\xA4" => "\u{00A4}", "\xA5" => "\u{0104}", "\xA6" => "\u{00A6}", "\xA7" => "\u{00A7}", "\xA8" => "\u{00A8}", "\xA9" => "\u{00A9}",
        "\xAA" => "\u{015E}", "\xAB" => "\u{00AB}", "\xAC" => "\u{00AC}", "\xAD" => "\u{00AD}", "\xAE" => "\u{00AE}", "\xAF" => "\u{017B}",
        "\xB0" => "\u{00B0}", "\xB1" => "\u{00B1}", "\xB2" => "\u{02DB}", "\xB3" => "\u{0142}", "\xB4" => "\u{00B4}", "\xB5" => "\u{00B5}",
        "\xB6" => "\u{00B6}", "\xB7" => "\u{00B7}", "\xB8" => "\u{00B8}", "\xB9" => "\u{0105}", "\xBA" => "\u{015F}", "\xBB" => "\u{00BB}",
        "\xBC" => "\u{013D}", "\xBD" => "\u{02DD}", "\xBE" => "\u{013E}", "\xBF" => "\u{017C}", "\xC0" => "\u{0154}", "\xC1" => "\u{00C1}",
        "\xC2" => "\u{00C2}", "\xC3" => "\u{0102}", "\xC4" => "\u{00C4}", "\xC5" => "\u{0139}", "\xC6" => "\u{0106}", "\xC7" => "\u{00C7}",
        "\xC8" => "\u{010C}", "\xC9" => "\u{00C9}", "\xCA" => "\u{0118}", "\xCB" => "\u{00CB}", "\xCC" => "\u{011A}", "\xCD" => "\u{00CD}",
        "\xCE" => "\u{00CE}", "\xCF" => "\u{010E}", "\xD0" => "\u{0110}", "\xD1" => "\u{0143}", "\xD2" => "\u{0147}", "\xD3" => "\u{00D3}",
        "\xD4" => "\u{00D4}", "\xD5" => "\u{0150}", "\xD6" => "\u{00D6}", "\xD7" => "\u{00D7}", "\xD8" => "\u{0158}", "\xD9" => "\u{016E}",
        "\xDA" => "\u{00DA}", "\xDB" => "\u{0170}", "\xDC" => "\u{00DC}", "\xDD" => "\u{00DD}", "\xDE" => "\u{0162}", "\xDF" => "\u{00DF}",
        "\xE0" => "\u{0155}", "\xE1" => "\u{00E1}", "\xE2" => "\u{00E2}", "\xE3" => "\u{0103}", "\xE4" => "\u{00E4}", "\xE5" => "\u{013A}",
        "\xE6" => "\u{0107}", "\xE7" => "\u{00E7}", "\xE8" => "\u{010D}", "\xE9" => "\u{00E9}", "\xEA" => "\u{0119}", "\xEB" => "\u{00EB}",
        "\xEC" => "\u{011B}", "\xED" => "\u{00ED}", "\xEE" => "\u{00EE}", "\xEF" => "\u{010F}", "\xF0" => "\u{0111}", "\xF1" => "\u{0144}",
        "\xF2" => "\u{0148}", "\xF3" => "\u{00F3}", "\xF4" => "\u{00F4}", "\xF5" => "\u{0151}", "\xF6" => "\u{00F6}", "\xF7" => "\u{00F7}",
        "\xF8" => "\u{0159}", "\xF9" => "\u{016F}", "\xFA" => "\u{00FA}", "\xFB" => "\u{0171}", "\xFC" => "\u{00FC}", "\xFD" => "\u{00FD}",
        "\xFE" => "\u{0163}", "\xFF" => "\u{02D9}",
    ];
    return strtr($s, $cp1250);
}
