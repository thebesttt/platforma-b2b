<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Config;
use App\Core\Db;
use App\Core\Kv;
use App\Core\Request;
use App\Core\Response;
use App\Modules\Companies\Companies;
use App\Modules\Companies\Uokik;
use App\Modules\Content\ContentAudit;
use App\Modules\Inbound\Inbound;
use App\Modules\Notify\Digest;
use App\Modules\Tenders\Importer;
use App\Modules\Tenders\Results;

/**
 * Zadania cykliczne uruchamiane z zewnątrz (GitHub Actions co rano, cron hostingu):
 *   POST /cron/run?task=daily  z nagłówkiem „X-Cron-Token: <CRON_TOKEN>” (albo „Authorization: Bearer …”).
 *   task=app: tylko zadania z kluczami aplikacji, gdy import wykonało już GitHub Actions z adresem bazy.
 * Token w adresie nie działa: adresy zapytań trafiają do logów hostingu i proxy.
 */
final class CronController
{
    public function run(Request $r): Response
    {
        $token = (string) Config::get('CRON_TOKEN');
        $sent = self::sentToken($r);
        if ($token === '' || !hash_equals($token, $sent)) {
            return Response::json(['ok' => false, 'error' => 'unauthorized'], 401);
        }
        @set_time_limit(900);
        ignore_user_abort(true);
        $task = $r->str('task', 'daily');
        $result = match ($task) {
            'import' => Importer::run(),
            'plans' => \App\Modules\Tenders\PlanImporter::run(),
            'uokik' => Uokik::sync(),
            'watchlist' => Companies::refreshWatched(),
            self::DATA => self::daily(self::DATA),
            self::APP => self::daily(self::APP),
            default => self::daily(),
        };
        // Błędy importu zwracamy kodem 500, żeby zadanie w GitHub Actions było widoczne jako nieudane. Część „aplikacja”
        // ich nie powtarza: zgłosił je już krok importu.
        $errors = match (true) {
            in_array($task, ['import', 'plans'], true) => $result['errors'] ?? [],
            $task === self::APP => [],
            default => $result['import']['errors'] ?? [],
        };
        return Response::json(['ok' => !$errors, 'task' => $task, 'result' => $result], $errors ? 500 : 200);
    }

    /**
     * Token z nagłówka X-Cron-Token albo z „Authorization: Bearer …”.
     * Apache z mod_php nie przekazuje nagłówka Authorization do \$_SERVER, stąd kilka źródeł.
     */
    private static function sentToken(Request $r): string
    {
        $custom = trim((string) ($r->server['HTTP_X_CRON_TOKEN'] ?? ''));
        if ($custom !== '') {
            return $custom;
        }
        $auth = (string) ($r->server['HTTP_AUTHORIZATION'] ?? $r->server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($auth === '' && function_exists('apache_request_headers')) {
            foreach ((array) apache_request_headers() as $k => $v) {
                if (strtolower((string) $k) === 'authorization') {
                    $auth = (string) $v;
                }
            }
        }
        return str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    }

    /** Część „dane”: import z rejestrów publicznych. Nie potrzebuje kluczy aplikacji, więc może działać w GitHub Actions. */
    public const DATA = 'data';

    /** Część „aplikacja”: zadania z kluczami aplikacji (poczta, AI, Google, zaszyfrowane tokeny firm). Działa w aplikacji. */
    public const APP = 'app';

    /** Wynik części „dane” do podsumowania w części „aplikacja” (stan źródeł), ważny przez dobę. */
    private const DATA_KEY = 'cron:data:last';

    /**
     * Codzienny zestaw: decyzje UOKiK (raz w tygodniu), import przetargów, odświeżenie obserwowanych firm, zapytania ze strony,
     * audyty treści, poranny przegląd e-mailem, sprzątanie.
     *
     * $part: „all” (wszystko w jednym przebiegu), DATA (sam import, np. w GitHub Actions z adresem bazy) albo APP
     * (reszta, w aplikacji, która ma klucze). Dwa przebiegi naraz się nie nakładają: drugi kończy się od razu.
     */
    public static function daily(string $part = 'all'): array
    {
        $part = in_array($part, [self::DATA, self::APP], true) ? $part : 'all';
        // Osobne blokady części: nieudany import (np. przerwany brakiem pamięci) nie zatrzyma porannego przeglądu.
        $owner = bin2hex(random_bytes(8));
        $locks = match ($part) {
            self::DATA => ['cron:daily:data'],
            self::APP => ['cron:daily:app'],
            default => ['cron:daily:data', 'cron:daily:app'],
        };
        $held = [];
        foreach ($locks as $lock) {
            if (!Kv::lock($lock, 3 * 3600, $owner)) {
                foreach ($held as $h) {
                    Kv::unlock($h, $owner);
                }
                return ['skipped' => 'Poprzedni przebieg zadań dziennych jeszcze trwa.'];
            }
            $held[] = $lock;
        }
        // Po błędzie krytycznym PHP blok finally się nie wykonuje, a funkcja zamykająca tak: blokada nie zostaje na 3 godziny.
        register_shutdown_function(static function () use ($held, $owner): void {
            foreach ($held as $h) {
                try {
                    Kv::unlock($h, $owner);
                } catch (\Throwable) {
                    // baza niedostępna: blokada wygaśnie sama
                }
            }
        });
        try {
            $out = $part === self::APP ? [] : self::dataTasks();
            if ($part === self::DATA) {
                Kv::set(self::DATA_KEY, ['at' => time(), 'out' => $out], 2 * 86400);
            } else {
                if ($part === self::APP) {
                    // Liczby z importu wykonanego wcześniej w GitHub Actions trafiają do stanu źródeł razem z resztą.
                    $data = Kv::get(self::DATA_KEY);
                    if (is_array($data) && (int) ($data['at'] ?? 0) > time() - 20 * 3600) {
                        $out = (array) ($data['out'] ?? []);
                    }
                }
                $out += self::appTasks($out);
            }
            if ($part !== self::APP) {
                self::cleanup();
            }
            return $out;
        } finally {
            foreach ($held as $h) {
                Kv::unlock($h, $owner);
            }
        }
    }

    /** Import z rejestrów publicznych: UOKiK, przetargi, wyniki, plany, dotacje UE, obserwowane firmy. */
    private static function dataTasks(): array
    {
        $out = [];
        $lastUokik = Kv::get('uokik:last_sync');
        $lastTry = Kv::get('uokik:last_try');
        if ((!$lastUokik || strtotime((string) $lastUokik . ' UTC') < time() - 6 * 86400)
            && (!$lastTry || strtotime((string) $lastTry . ' UTC') < time() - 6 * 86400)) {
            // Rejestr UOKiK bywa niedostępny z serwerów poza Polską - to ostrzeżenie, nie błąd całego zadania.
            Kv::set('uokik:last_try', now_utc());
            try {
                $out['uokik'] = Uokik::sync();
                if (($out['uokik']['saved'] ?? 0) > 0) {
                    Kv::set('uokik:last_sync', now_utc());
                }
            } catch (\Throwable $e) {
                $out['uokik'] = ['error' => $e->getMessage()];
            }
        }
        $out['import'] = Importer::run();
        // Wyniki przetargów: kto wygrał i za ile. Błąd tego kroku nie zatrzymuje reszty.
        try {
            // Z wiersza poleceń (GitHub Actions z dostępem do bazy) nie ma limitu czasu hostingu, więc doczytujemy więcej ogłoszeń.
            $cli = PHP_SAPI === 'cli';
            $out['results'] = Results::import(null, $cli ? 1500 : 400, $cli ? 900 : 240);
        } catch (\Throwable $e) {
            $out['results'] = ['error' => $e->getMessage()];
        }
        // Plany zamówień z BZP i zapowiedzi z TED. Pierwsze uruchomienie dociąga plany od początku roku w kilku porcjach.
        try {
            $out['plans'] = \App\Modules\Tenders\PlanImporter::run(null, PHP_SAPI === 'cli' ? 800 : 300, PHP_SAPI === 'cli' ? 120 : 40);
        } catch (\Throwable $e) {
            $out['plans'] = ['error' => $e->getMessage()];
        }
        // Firmy z dotacjami UE: plik z listą projektów ma ok. 150 MB, więc pobiera go tylko zadanie z wiersza poleceń
        // (GitHub Actions), i tylko wtedy, gdy na stronie funduszy pojawił się nowy miesiąc.
        if (PHP_SAPI === 'cli') {
            try {
                $out['eu_projects'] = \App\Modules\Outreach\EuProjects::sync();
            } catch (\Throwable $e) {
                $out['eu_projects'] = ['error' => $e->getMessage()];
            }
        }
        try {
            $out['watchlist'] = Companies::refreshWatched();
        } catch (\Throwable $e) {
            $out['watchlist'] = ['error' => $e->getMessage()];
        }
        self::logErrors($out);
        return $out;
    }

    /**
     * Zadania z kluczami aplikacji. $data: wynik importu z tego samego dnia (do stanu źródeł).
     * @return array<string, mixed>
     */
    private static function appTasks(array $data): array
    {
        $out = [];
        // Zapytania ze strony: sprawdzenie firmy i strony dla zapytań, których nikt jeszcze nie otworzył, oraz sprzątanie
        // rozmów bez zostawionego kontaktu (po 30 dniach).
        try {
            $out['inbound'] = ['enriched' => Inbound::enrichPending(), 'removed_conversations' => Inbound::cleanup()];
        } catch (\Throwable $e) {
            $out['inbound'] = ['error' => $e->getMessage()];
        }
        // Lista potencjalnych klientów: dane z rejestrów dla firm, które jeszcze ich nie mają (np. po wklejeniu długiej listy).
        try {
            $out['prospects'] = \App\Modules\Outreach\Prospects::enrichPending(null, 30);
        } catch (\Throwable $e) {
            $out['prospects'] = ['error' => $e->getMessage()];
        }
        // Audyty treści, które ktoś zaczął i nie dokończył (zamknięta karta przeglądarki).
        try {
            $out['content_audits'] = ['finished' => ContentAudit::runPending()];
        } catch (\Throwable $e) {
            $out['content_audits'] = ['error' => $e->getMessage()];
        }
        // Widoczność: Search Console, Analytics i Cloudflare dla połączonych witryn oraz mapy witryn konkurentów.
        try {
            $out['seo'] = \App\Modules\Seo\Sync::daily();
        } catch (\Throwable $e) {
            $out['seo'] = ['error' => $e->getMessage()];
        }
        // Nabory dotacji: cotygodniowe wyszukiwanie dla firm z większym przydziałem AI.
        try {
            $out['grants'] = \App\Modules\Offers\GrantFinder::daily();
        } catch (\Throwable $e) {
            $out['grants'] = ['error' => $e->getMessage()];
        }
        // Monitory opisane jednym zdaniem: po imporcie przetargów i odświeżeniu Widoczności, żeby sprawdzały dzisiejsze dane.
        try {
            $out['monitors'] = \App\Modules\Notify\Monitors::daily();
        } catch (\Throwable $e) {
            $out['monitors'] = ['error' => $e->getMessage()];
        }
        // Raporty miesięczne: szkic za poprzedni miesiąc, gdy Search Console ma już komplet dni (od 4. dnia miesiąca).
        try {
            $out['reports'] = \App\Modules\Seo\MonthlyReport::daily();
        } catch (\Throwable $e) {
            $out['reports'] = ['error' => $e->getMessage()];
        }
        // Poranny przegląd e-mailem: po imporcie, dopasowaniu i odświeżeniu kontrahentów, żeby obejmował dzisiejsze nowości.
        try {
            $out['digest'] = Digest::run();
        } catch (\Throwable $e) {
            $out['digest'] = ['error' => $e->getMessage()];
        }
        // Zadania zakończone wyjątkiem trafiają do dziennika błędów (Administracja), a podsumowanie doby do stanu źródeł.
        self::logErrors($out);
        try {
            $out['app_errors'] = \App\Core\ErrorLog::summary(24);
        } catch (\Throwable $e) {
            $out['app_errors'] = ['error' => $e->getMessage()];
        }
        // Stan źródeł danych: liczby z tego przebiegu (razem z importem), e-mail do administratorów, gdy źródło przestanie działać.
        try {
            $out['health'] = \App\Modules\Notify\SourceHealth::record($data + $out);
        } catch (\Throwable $e) {
            $out['health'] = ['error' => $e->getMessage()];
        }
        return $out;
    }

    /** Zadania zakończone wyjątkiem trafiają do dziennika błędów (Administracja). */
    private static function logErrors(array $out): void
    {
        foreach ($out as $task => $res) {
            // Rejestr UOKiK bywa niedostępny z serwerów poza Polską: to znane ograniczenie, nie błąd aplikacji.
            if ($task !== 'uokik' && is_array($res) && isset($res['error']) && is_string($res['error'])) {
                error_log('[cron] ' . $task . ': ' . $res['error']);
                \App\Core\ErrorLog::note('cron', $res['error'], 'zadanie dzienne: ' . $task, PHP_SAPI === 'cli' ? 'CLI' : 'POST', '/cron/run');
            }
        }
    }

    /** Sprzątanie: wygasłe sesje i liczniki, stary dziennik błędów, ogłoszenia po terminie i stare wyniki. */
    private static function cleanup(): void
    {
        $db = Db::get();
        $db->run('DELETE FROM sessions WHERE expires_at < ?', [time()]);
        $db->run('DELETE FROM kv WHERE expires_at IS NOT NULL AND expires_at < ?', [time()]);
        \App\Core\ErrorLog::prune();
        // Ogłoszenia 120 dni po terminie usuwamy, żeby baza nie rosła bez końca. Zostają te, z którymi ktoś pracował:
        // z ofertą, wgranymi dokumentami, analizą albo zapisane przez użytkownika.
        $db->run(
            "DELETE FROM tenders WHERE deadline_at < ?
                AND id NOT IN (SELECT tender_id FROM offers WHERE tender_id IS NOT NULL)
                AND id NOT IN (SELECT tender_id FROM tender_documents)
                AND id NOT IN (SELECT tender_id FROM tender_analyses)
                AND id NOT IN (SELECT tender_id FROM tender_matches WHERE status = 'saved')",
            [gmdate('Y-m-d H:i:s', time() - 120 * 86400)]
        );
        // Wyniki przetargów trzymamy 400 dni: tyle wystarcza na zestawienie zwycięzców z 12 miesięcy.
        $db->run('DELETE FROM tender_results WHERE published_at < ?', [gmdate('Y-m-d H:i:s', time() - Results::KEEP_DAYS * 86400)]);
    }
}
