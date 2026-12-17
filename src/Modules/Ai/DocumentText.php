<?php

declare(strict_types=1);

namespace App\Modules\Ai;

/** Tekst z dokumentów SWZ: PDF (pdftotext), DOCX (XML w archiwum ZIP), TXT. */
final class DocumentText
{
    public const ALLOWED = [
        'application/pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'text/plain' => 'txt',
        'application/zip' => 'docx', // niektóre przeglądarki tak oznaczają .docx
    ];

    /** Najdłuższy tekst jednego dokumentu, jaki zapisujemy (ok. 700 stron). */
    public const MAX_CHARS = 1500000;

    /**
     * Limit word/document.xml po rozpakowaniu - ochrona przed „bombą ZIP”. Czytamy najwyżej tyle bajtów, nie ufając
     * rozmiarowi zapisanemu w archiwum. 20 MB XML to kilkaset stron tekstu, a jego obróbka mieści się w pamięci procesu.
     */
    public const MAX_DOCX_XML_BYTES = 20 * 1024 * 1024;

    /** Najwięcej bajtów tekstu z jednego PDF (1,5 mln znaków polskiego tekstu to ok. 3 MB w UTF-8). */
    public const MAX_PDF_TEXT_BYTES = 8 * 1024 * 1024;

    /** Limit czasu pdftotext dla jednego pliku i łącznie dla wszystkich plików jednego zapytania (sekundy). */
    public const PDF_TIMEOUT = 30;
    public const PDF_BUDGET = 90;

    /**
     * Czas zużyty przez pdftotext w bieżącym żądaniu: paczka 12 plików nie zablokuje procesu serwera na kilkanaście minut.
     * Proces Apache obsługuje kolejne żądania, więc licznik zerujemy, gdy zaczyna się nowe (inny czas startu żądania).
     */
    private static float $pdfSpent = 0.0;
    private static ?float $pdfRequest = null;

    /**
     * Rodzaj pliku z pierwszych bajtów treści, a nie z nazwy czy typu podanego przez przeglądarkę: PDF ma znacznik „%PDF-”
     * (dopuszczamy śmieci przed nim, jak czytniki PDF), DOCX to archiwum ZIP, a tekst przyjmujemy tylko z rozszerzeniem .txt.
     * Do pdftotext i ZipArchive trafiają więc wyłącznie pliki, które naprawdę są w tym formacie.
     */
    public static function kind(string $path, string $mime, string $filename): ?string
    {
        $head = (string) @file_get_contents($path, false, null, 0, 1024);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return match (true) {
            str_contains($head, '%PDF-') => 'pdf',
            str_starts_with($head, "PK\x03\x04") && ($ext === 'docx' || (self::ALLOWED[$mime] ?? '') === 'docx') => 'docx',
            $ext === 'txt' => 'txt',
            default => null,
        };
    }

    public static function extract(string $path, string $mime, string $filename): string
    {
        $kind = self::kind($path, $mime, $filename);
        if ($kind === 'pdf') {
            $t = self::pdf($path);
        } elseif ($kind === 'docx') {
            $t = self::docx($path);
        } elseif ($kind === 'txt') {
            $t = (string) file_get_contents($path);
            // Pliki .txt ze starszych systemów bywają w Windows-1250 (mbstring tego kodowania nie zna, stąd własna tabela).
            $t = mb_check_encoding($t, 'UTF-8') ? $t : legacy_to_utf8($t);
        } else {
            return '';
        }
        // PostgreSQL nie przyjmuje znaku NUL w tekście; usuwamy też błędne sekwencje UTF-8.
        $t = str_replace("\0", '', mb_scrub($t, 'UTF-8'));
        return mb_strlen($t) > self::MAX_CHARS ? mb_substr($t, 0, self::MAX_CHARS) . "\n[…dokument skrócony…]" : $t;
    }

    public static function pdf(string $path): string
    {
        $bin = trim((string) @shell_exec('command -v pdftotext 2>/dev/null'));
        $request = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
        if (self::$pdfRequest !== $request) {
            self::$pdfRequest = $request;
            self::$pdfSpent = 0.0;
        }
        $left = self::PDF_BUDGET - self::$pdfSpent;
        $real = realpath($path);
        if ($bin === '' || $left < 1 || $real === false) {
            return '';
        }
        $out = tempnam(sys_get_temp_dir(), 'pdf');
        if ($out === false) {
            return '';
        }
        // „timeout” przerywa konwersję uszkodzonego lub złośliwego pliku. Ścieżka bezwzględna (od „/”) nie da się
        // odczytać jako opcja programu, nawet gdy nazwa pliku zaczyna się od minusa.
        $limit = (int) max(1, min(self::PDF_TIMEOUT, floor($left)));
        $timeout = trim((string) @shell_exec('command -v timeout 2>/dev/null')) !== '' ? 'timeout ' . $limit . ' ' : '';
        $cmd = $timeout . escapeshellcmd($bin) . ' -layout -enc UTF-8 ' . escapeshellarg($real) . ' ' . escapeshellarg($out) . ' 2>/dev/null';
        $started = microtime(true);
        @shell_exec($cmd);
        self::$pdfSpent += microtime(true) - $started;
        // Wynik czytamy z limitem bajtów: „bomba PDF” potrafi dać setki megabajtów tekstu.
        $t = '';
        if (is_file($out) && ($h = @fopen($out, 'rb'))) {
            $t = (string) fread($h, self::MAX_PDF_TEXT_BYTES);
            fclose($h);
        }
        @unlink($out);
        // Numery stron jako znaczniki (pdftotext rozdziela strony znakiem \f).
        $pages = explode("\f", $t);
        $res = '';
        foreach ($pages as $i => $p) {
            if (trim($p) !== '') {
                $res .= "\n[strona " . ($i + 1) . "]\n" . rtrim($p) . "\n";
            }
        }
        return trim($res);
    }

    public static function docx(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return '';
        }
        $stat = $zip->statName('word/document.xml');
        if ($stat === false || (int) $stat['size'] > self::MAX_DOCX_XML_BYTES) {
            $zip->close();
            return '';
        }
        // Długość podajemy wprost: rozmiar w nagłówku archiwum może kłamać, a getFromName bez niej rozpakowałby całość.
        $xml = (string) $zip->getFromName('word/document.xml', self::MAX_DOCX_XML_BYTES + 1);
        $zip->close();
        if ($xml === '' || strlen($xml) > self::MAX_DOCX_XML_BYTES) {
            return '';
        }
        // Akapity, wiersze tabel i łamania (także stron) to nowe linie, komórki tabel i tabulatory to tabulator:
        // inaczej wyrazy z sąsiednich komórek SWZ sklejały się w jeden.
        $xml = preg_replace(['#</w:p>#', '#</w:tr>#', '#<w:br\b[^>]*/>#', '#<w:cr\b[^>]*/>#'], "\n", $xml) ?? '';
        // Tylko znak tabulacji w tekście (<w:tab/>), nie definicje pozycji tabulatorów (<w:tab w:val=… w:pos=…/>).
        $xml = preg_replace(['#<w:tab\s*/>#', '#</w:tc>#'], "\t", $xml) ?? '';
        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        unset($xml);
        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');
    }
}
