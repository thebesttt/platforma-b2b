<?php

use App\Core\Db;
use App\Core\ErrorLog;
use App\Core\Http;
use App\Core\Plans;
use App\Modules\Ai\Claude;
use App\Modules\Inbound\Inbound;
use App\Modules\Notify\SourceHealth;

/** Zapytanie do AI z podanym scenariuszem z fixture'ów; zwraca wynik i liczbę wywołań API. */
function rs_ai(int $org, string $scenario, string $kind = 'ops'): array
{
    $GLOBALS['fx_ai'] = [];
    $res = Claude::as($org, $kind, static fn () => Claude::complete('Test ponowienia: ' . $scenario, 'Pytanie testowe', 200));
    return [$res, (int) ($GLOBALS['fx_ai'][$scenario] ?? 0)];
}

return [
    'AI: ponowienie po przeciążeniu i zerwanym połączeniu, bez ponowienia po limicie czasu i złym kluczu' => function () {
        fresh_db();
        [$org] = make_org();
        Claude::$retried = 0;
        // Przeciążenie raz: druga próba się udaje, użycie z pakietu liczone raz.
        [$res, $calls] = rs_ai($org, 'przeciazenie-raz');
        ok($res['ok'], (string) ($res['error'] ?? ''));
        contains('po ponowieniu', $res['text']);
        eq([2, 1, 1], [$calls, Claude::$retried, Plans::usage($org)['ai_ops']]);
        // Ciągłe przeciążenie: trzy próby w panelu, dwie w czacie na stronie, czytelny komunikat, przydział nietknięty.
        [$res, $calls] = rs_ai($org, 'zawsze-przeciazenie');
        eq([false, 3], [$res['ok'], $calls]);
        eq('Model AI jest teraz przeciążony. Spróbuj ponownie za kilka minut.', $res['error']);
        [$res, $calls] = rs_ai($org, 'zawsze-przeciazenie', 'chat');
        eq([false, 2], [$res['ok'], $calls]);
        // Zerwane połączenie: ponawiamy. Limit czasu: nie, bo drugie czekanie podwoiłoby czas odpowiedzi.
        [$res, $calls] = rs_ai($org, 'zerwane');
        eq([true, 2], [$res['ok'], $calls]);
        [$res, $calls] = rs_ai($org, 'limit-czasu');
        eq([false, 1], [$res['ok'], $calls]);
        eq('Model AI nie odpowiedział w wyznaczonym czasie. Spróbuj ponownie.', $res['error']);
        // Zły klucz: błąd po stronie konfiguracji, ponowienie nic nie da.
        [$res, $calls] = rs_ai($org, 'zly-klucz');
        eq([false, 1], [$res['ok'], $calls]);
        contains('invalid x-api-key', $res['error']);
        eq(2, Plans::usage($org)['ai_ops'], 'liczą się tylko udane odpowiedzi');
        eq(0, Plans::usage($org)['ai_chat']);
        // Czekanie: z nagłówka retry-after (najwyżej 10 s), bez niego 2 s, potem 5 s.
        eq([3, 10, 2, 5, 2], [
            Claude::retryWait(['headers' => ['retry-after' => ['3']]], 0),
            Claude::retryWait(['headers' => ['retry-after' => '120']], 0),
            Claude::retryWait(['headers' => []], 0),
            Claude::retryWait(['headers' => []], 1),
            Claude::retryWait(['headers' => ['retry-after' => ['Wed, 21 Oct 2026 07:28:00 GMT']]], 0),
        ]);
    },

    'Widżet: ponowne wysłanie tego samego zapytania nie tworzy drugiego zgłoszenia' => function () {
        fresh_db();
        [$org, , $w] = make_widget();
        $j = widget_start($w);
        $in = ['token' => $j['token'], 'name' => 'Anna Nowak', 'email' => 'anna@firma.example', 'consent' => true];
        $first = widget_post('/w/' . $w['public_id'] . '/lead', $in);
        eq(200, $first->status, $first->body);
        // Druga próba (np. po limicie czasu w przeglądarce): 409, widżet pokazuje wtedy podziękowanie.
        $again = widget_post('/w/' . $w['public_id'] . '/lead', $in);
        eq(409, $again->status);
        contains('już wysłane', $again->body);
        // Dwa równoczesne wysłania: oba przeczytały rozmowę przed zapisem, zapisuje się tylko jedno.
        $j2 = widget_start($w);
        $conv = Inbound::conversation($w, $j2['token']);
        $a = Inbound::lead($w, $conv, $in + ['token' => $j2['token']], 'https://panel.example');
        $b = Inbound::lead($w, $conv, $in + ['token' => $j2['token']], 'https://panel.example');
        eq([true, false, 409], [$a['ok'], $b['ok'], $b['code'] ?? null]);
        eq(2, (int) Db::get()->val('SELECT COUNT(*) FROM inbound_leads WHERE org_id = ?', [$org]));
    },

    'Dziennik błędów: zapis z maskowaniem, ten sam błąd jako jeden wiersz, ekran administracji' => function () {
        $db = fresh_db();
        // Maskowanie: e-mail, NIP, telefon, token w treści i w adresie.
        eq('Brak firmy [e-mail], NIP [liczba], tel. [liczba], klucz [token]',
            ErrorLog::mask('Brak firmy jan.kowalski@firma.example, NIP 525-224-84-81, tel. 600 100 200, klucz sk_live_0123456789abcdefABCDEF'));
        eq('/m/…', ErrorLog::maskPath('/m/0123456789abcdef0123456789abcdef01234567?x=1'));
        eq('/klienci/123', ErrorLog::maskPath('/klienci/123'));
        // Błąd na prawdziwej stronie: brakująca tabela daje wyjątek bazy, użytkownik widzi spokojny komunikat.
        [$org, $uid] = make_org('admin@example.com');
        with_config(['ADMIN_EMAILS' => 'admin@example.com'], function () use ($db, $uid) {
            login_as($uid);
            $db->pdo()->exec('DROP TABLE monitors');
            $res = http('GET', '/monitory');
            eq(500, $res->status);
            contains('<title>Błąd', $res->body);
            http('GET', '/monitory');
            $rows = $db->all('SELECT * FROM app_errors');
            eq(1, count($rows), 'ten sam błąd w tej samej godzinie to jeden wiersz');
            eq([2, 'GET', '/monitory'], [(int) $rows[0]['hits'], $rows[0]['method'], $rows[0]['path']]);
            eq('PDOException', $rows[0]['kind']);
            ok(str_starts_with((string) $rows[0]['place'], 'src/'), 'miejsce względem katalogu aplikacji: ' . $rows[0]['place']);
            // Ten sam błąd z innym numerem w treści trafia do tego samego wiersza.
            ErrorLog::note('cron', 'Zadanie: firma 1234567890 nie odpowiada', 'zadanie dzienne: watchlist');
            ErrorLog::note('cron', 'Zadanie: firma 9876543210 nie odpowiada', 'zadanie dzienne: watchlist');
            eq(2, (int) $db->val("SELECT hits FROM app_errors WHERE kind = 'cron'"));
            // Podsumowanie doby do stanu źródeł i ekran administracji.
            $sum = ErrorLog::summary();
            eq([4, 2, 2], [$sum['events'], $sum['kinds'], $sum['top']['hits']]);
            $page = http('GET', '/administracja');
            eq(200, $page->status);
            contains('Błędy aplikacji', $page->body);
            contains('PDOException', $page->body);
            contains('Zadanie: firma [liczba] nie odpowiada', $page->body);
            ok(!str_contains($page->body, '1234567890'), 'numer firmy zamaskowany');
        });
        // Stare wpisy znikają po 30 dniach, a pusty dziennik ma komunikat.
        $db->run('UPDATE app_errors SET last_at = ?', [gmdate('Y-m-d H:i:s', time() - 31 * 86400)]);
        eq(2, ErrorLog::prune());
        with_config(['ADMIN_EMAILS' => 'admin@example.com'], function () use ($uid) {
            login_as($uid);
            contains('Brak błędów w ostatnich 30 dniach', http('GET', '/administracja')->body);
        });
        // Zapis bez tabeli (np. baza nie działa) nie przerywa niczego.
        $db->pdo()->exec('DROP TABLE app_errors');
        ErrorLog::note('test', 'bez tabeli', 'test');
        ok(true);
    },

    'Stan źródeł: błędy aplikacji z ostatniej doby' => function () {
        fresh_db();
        $st = static fn (array $a): array => SourceHealth::evaluate(['app_errors' => $a], '2026-12-08')['app'];
        eq(['ok', 'bez błędów'], array_values(array_slice($st(['events' => 0, 'kinds' => 0, 'top' => null]), 0, 2)));
        $warn = $st(['events' => 3, 'kinds' => 1, 'top' => ['message' => 'Brak tabeli monitors', 'place' => 'src/Http/MonitorController.php:40', 'hits' => 3]]);
        eq(['warn', '3 błędy'], [$warn['status'], $warn['value']]);
        contains('Najczęstszy: Brak tabeli monitors (src/Http/MonitorController.php:40), 3 razy.', $warn['detail']);
        eq('bad', $st(['events' => SourceHealth::APP_ERRORS_BAD, 'kinds' => 4, 'top' => ['message' => 'x', 'place' => null, 'hits' => 7]])['status']);
        eq('warn', $st(['error' => 'no such table: app_errors'])['status']);
        ok(!isset(SourceHealth::evaluate([], '2026-12-08')['app']), 'bez danych o błędach pozycji nie ma');
    },
];
