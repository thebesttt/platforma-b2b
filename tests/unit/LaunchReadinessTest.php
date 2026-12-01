<?php

use App\Core\Brand;
use App\Core\Db;
use App\Core\Kv;
use App\Modules\Notify\FirstSteps;
use App\Modules\Notify\SourceHealth;
use App\Modules\Seo\Sites;
use App\Modules\Seo\Stats;

/** Wynik zadania dziennego, w którym wszystko działa. */
function lr_daily(array $over = []): array
{
    return array_replace_recursive([
        'import' => ['bzp' => 1240, 'ted' => 85, 'matches' => 12, 'errors' => []],
        'results' => ['rows' => 310, 'details' => 40, 'details_tried' => 40, 'alerts' => 0, 'errors' => []],
        'plans' => ['plans' => 6, 'items' => 24, 'errors' => []],
        'watchlist' => ['checked' => 12, 'changes' => 1, 'failed' => 0],
        'seo' => ['google' => 2, 'cloudflare' => 0, 'maps' => 3, 'errors' => 0],
        'digest' => ['orgs' => 1, 'sent' => 1],
    ], $over);
}

return [
    'Stan źródeł: reguły dla każdego źródła, dzień roboczy, święto, limit wykazu VAT' => function () {
        $st = static fn (array $out, string $k, string $day = '2026-12-02'): string => SourceHealth::evaluate($out, $day)[$k]['status'];
        $all = SourceHealth::evaluate(lr_daily(), '2026-12-02');
        eq(['ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok'], [$all['bzp']['status'], $all['ted']['status'], $all['bzp_results']['status'], $all['plans']['status'], $all['vat']['status'], $all['google']['status'], $all['tasks']['status']]);
        eq(num_pl(1240) . ' ogłoszeń', $all['bzp']['value']);
        // BZP: zero po dniu roboczym to awaria; po niedzieli i po Bożym Narodzeniu nie.
        eq('bad', $st(lr_daily(['import' => ['bzp' => 0]]), 'bzp'));
        eq('ok', $st(lr_daily(['import' => ['bzp' => 0]]), 'bzp', '2026-12-07'), 'poniedziałek');
        eq('ok', $st(lr_daily(['import' => ['bzp' => 0]]), 'bzp', '2026-12-26'), 'po Bożym Narodzeniu');
        eq('bad', $st(lr_daily(['import' => ['errors' => ['BZP: serwer nie odpowiada (HTTP 503).']]]), 'bzp'));
        eq('warn', $st(lr_daily(['import' => ['ted' => 0]]), 'ted'));
        // Treść ogłoszeń o wyniku: przypadek z 1.12.2026 (0 z 40), połowa i za mało prób, żeby wyrokować.
        $r = SourceHealth::evaluate(lr_daily(['results' => ['details' => 0, 'details_tried' => 40]]), '2026-12-02')['bzp_results'];
        eq(['bad', '0 z 40 treści'], [$r['status'], $r['value']]);
        contains('BZP nie zwraca treści ogłoszeń o wyniku', $r['detail']);
        eq('warn', $st(lr_daily(['results' => ['details' => 15, 'details_tried' => 40]]), 'bzp_results'));
        eq('ok', $st(lr_daily(['results' => ['details' => 0, 'details_tried' => 3]]), 'bzp_results'));
        // Obserwowane firmy i limit wykazu VAT.
        eq('bad', $st(lr_daily(['watchlist' => ['checked' => 0, 'failed' => 5]]), 'vat'));
        eq('warn', $st(lr_daily(['watchlist' => ['checked' => 8, 'failed' => 2]]), 'vat'));
        eq('off', $st(lr_daily(['watchlist' => ['checked' => 0, 'failed' => 0]]), 'vat'));
        Kv::set('wl:blocked:2026-12-02', 1, 86400);
        eq('warn', $st(lr_daily(), 'vat'));
        Kv::forget('wl:blocked:2026-12-02');
        // Google, zadania z wyjątkiem.
        eq('bad', $st(lr_daily(['seo' => ['google' => 0, 'errors' => 2]]), 'google'));
        eq('warn', $st(lr_daily(['seo' => ['google' => 3, 'errors' => 1]]), 'google'));
        $t = SourceHealth::evaluate(lr_daily(['monitors' => ['error' => 'SQLSTATE[HY000]']]), '2026-12-02')['tasks'];
        eq('warn', $t['status']);
        contains('monitory (SQLSTATE[HY000])', $t['detail']);
        // Bez kluczy poczty alarm nie ma jak dojść: stan „nie działa” od razu widać w administracji.
        with_config(['RESEND_API_KEY' => '', 'MAIL_FROM' => '', 'APP_ENV' => 'production'], function () {
            eq('bad', SourceHealth::evaluate(lr_daily(), '2026-12-02')['mail']['status']);
        });
    },

    'Stan źródeł: e-mail do administratorów tylko przy zmianie stanu, historia na ekranie administracji' => function () {
        $db = Db::get();
        [$orgId, $uid] = make_org('admin@example.com', 'Operator panelu');
        with_config(['ADMIN_EMAILS' => 'admin@example.com, drugi@example.com', 'RESEND_API_KEY' => 're_test', 'MAIL_FROM' => 'Panel <panel@perfectdata.pl>', 'APP_URL' => 'https://panel.example'], function () use ($db, $uid) {
            $mails = static fn (): array => $db->all("SELECT recipient, subject, body FROM outbox WHERE kind = 'health' ORDER BY id");
            SourceHealth::record(lr_daily(), '2026-12-02');
            eq(0, count($mails()), 'wszystko działa: bez e-maila');
            $res = SourceHealth::record(lr_daily(['results' => ['details' => 0, 'details_tried' => 40]]), '2026-12-02');
            eq(2, $res['alerted']);
            $m = $mails();
            eq(['admin@example.com', 'drugi@example.com'], array_column($m, 'recipient'));
            eq('Panel: 1 źródło danych nie działa', $m[0]['subject']);
            contains('Wyniki przetargów: treść ogłoszeń z BZP: BZP nie zwraca treści', $m[0]['body']);
            contains('https://panel.example/administracja#zrodla', $m[0]['body']);
            SourceHealth::record(lr_daily(['results' => ['details' => 0, 'details_tried' => 40]]), '2026-12-03');
            eq(2, count($mails()), 'trwająca awaria nie wysyła codziennie');
            SourceHealth::record(lr_daily(), '2026-12-04');
            $m = $mails();
            eq(4, count($m));
            eq('Panel: źródła danych znów działają', $m[3]['subject']);
            // Ekran administracji: stan, ostatni dobry dzień i historia przebiegów.
            login_as($uid);
            $page = http('GET', '/administracja')->body;
            contains('Stan źródeł danych', $page);
            contains('Wyniki przetargów: treść ogłoszeń z BZP', $page);
            contains('<span class="chip low">' . num_pl(1240) . ' ogłoszeń</span>', $page);
            contains('<span class="chip high">0 z 40 treści</span>', $page);
            contains('Ostatnie przebiegi (4)', $page);
        });
        // Zadanie dzienne zapisuje stan samo.
        $before = (int) $db->val('SELECT COUNT(*) FROM health_runs');
        App\Http\CronController::daily();
        eq($before + 1, (int) $db->val('SELECT COUNT(*) FROM health_runs'));
        ok(isset(json_in($db->val('SELECT checks_json FROM health_runs ORDER BY id DESC LIMIT 1'))['bzp']), 'stan BZP z prawdziwego przebiegu');
    },

    'Pierwsze kroki: odhaczane z danych, tylko z włączonych modułów, znikają po wykonaniu albo ukryciu' => function () {
        [$orgId, $uid] = make_org();
        $db = Db::get();
        login_as($uid);
        $org = static fn (): array => $db->one('SELECT * FROM organizations WHERE id = ?', [$orgId]);
        $keys = static fn (): array => array_column(FirstSteps::steps($org()), 'done', 'key');
        eq(['profile' => false, 'widget' => false, 'site' => false, 'google' => false, 'brand' => false, 'monitor' => false, 'team' => false], $keys());
        $page = http('GET', '/pulpit')->body;
        contains('Pierwsze kroki: 0 z 7', $page);
        contains('href="/profile/nowy"', $page);
        // Każdy krok odhacza się sam, gdy panel widzi dane.
        $db->insert('tender_profiles', ['org_id' => $orgId, 'name' => 'Drogi', 'sources' => 'bzp', 'active' => 1, 'created_at' => now_utc()]);
        $db->insert('inbound_widgets', ['org_id' => $orgId, 'public_id' => 'w-kroki', 'name' => 'Formularz', 'rules_json' => '{}', 'origins' => 'https://firma.example', 'created_at' => now_utc()]);
        $siteId = Sites::add($orgId, 'firma.example')['id'];
        contains('href="/audyt/widocznosc/' . $siteId . '/dane"', http('GET', '/pulpit')->body);
        Stats::putDaily(Sites::find($orgId, $siteId), 'gsc', 'date', [['day' => gmdate('Y-m-d', time() - 5 * 86400), 'clicks' => 3, 'impressions' => 40, 'position' => 9.0]]);
        Brand::save($orgId, ['report' => ['logo' => 'data:image/png;base64,iVBORw0KGgo=']]);
        $db->insert('monitors', ['org_id' => $orgId, 'sentence' => 'x', 'kind' => 'inbound_silence', 'params_json' => '{"days":5}', 'created_at' => now_utc()]);
        contains('Pierwsze kroki: 6 z 7', http('GET', '/pulpit')->body);
        $db->insert('users', ['org_id' => $orgId, 'email' => 'anna@example.com', 'name' => 'Anna', 'password_hash' => 'x', 'role' => 'member', 'created_at' => now_utc()]);
        ok(!str_contains(http('GET', '/pulpit')->body, 'Pierwsze kroki'), 'wszystko zrobione: listy nie ma');
        // Firma z samymi przetargami widzi tylko swoje kroki. Ukrycie listy działa dla całej firmy, nie dla innych.
        [$org2, $uid2] = make_org('druga@example.com', 'Druga Firma');
        Brand::save($org2, ['modules' => ['przetargi']]);
        eq(['profile', 'monitor', 'team'], array_column(FirstSteps::steps($db->one('SELECT * FROM organizations WHERE id = ?', [$org2])), 'key'));
        login_as($uid2);
        contains('Pierwsze kroki: 0 z 3', http('GET', '/pulpit')->body);
        http('POST', '/pulpit/pierwsze-kroki/ukryj');
        ok(!str_contains(http('GET', '/pulpit')->body, 'id="pierwsze-kroki"'), 'ukryta');
        [$org3, $uid3] = make_org('trzecia@example.com', 'Trzecia Firma');
        login_as($uid3);
        contains('id="pierwsze-kroki"', http('GET', '/pulpit')->body);
    },
];
