<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Core\Brand;
use App\Core\Db;

/**
 * „Pierwsze kroki” na pulpicie nowej firmy: kilka czynności, po których panel zaczyna pracować sam.
 * Panel odhacza je sam na podstawie danych (nie trzeba nic klikać), pokazuje tylko kroki z włączonych modułów
 * i znika, gdy wszystko jest zrobione albo gdy firma ukryje listę.
 */
final class FirstSteps
{
    /**
     * @return array<int, array{key: string, title: string, why: string, url: string, done: bool}>
     */
    public static function steps(array $org): array
    {
        $db = Db::get();
        $id = (int) $org['id'];
        $has = static fn (string $m): bool => Brand::has($org, $m);
        $site = $db->one('SELECT id FROM seo_sites WHERE org_id = ? ORDER BY id LIMIT 1', [$id]);
        $siteUrl = $site ? '/audyt/widocznosc/' . (int) $site['id'] : '/audyt/widocznosc';
        $steps = [];
        if ($has('przetargi')) {
            $steps[] = ['key' => 'profile', 'title' => 'Ustaw profil przetargowy', 'why' => 'Kody CPV albo słowa kluczowe i województwa. Od jutra panel codziennie dobierze ogłoszenia.', 'url' => '/profile/nowy',
                'done' => (bool) $db->val('SELECT 1 FROM tender_profiles WHERE org_id = ? LIMIT 1', [$id])];
        }
        if ($has('zapytania')) {
            $steps[] = ['key' => 'widget', 'title' => 'Wpisz stronę dla widżetu zapytań', 'why' => 'Adres strony, na której będzie formularz, i adres polityki prywatności. Potem jedna linia kodu do wklejenia.', 'url' => '/zapytania/ustawienia',
                'done' => (bool) $db->val("SELECT 1 FROM inbound_widgets WHERE org_id = ? AND origins IS NOT NULL AND origins <> '' LIMIT 1", [$id])];
        }
        if ($has('audyt')) {
            $steps[] = ['key' => 'site', 'title' => 'Dodaj witrynę w Widoczności', 'why' => 'Sam adres wystarczy, żeby panel śledził konkurencję i robił audyty.', 'url' => '/audyt/widocznosc',
                'done' => $site !== null];
            $steps[] = ['key' => 'google', 'title' => 'Podłącz dane z Google', 'why' => 'Paczka z przycisku „Eksportuj” w Search Console albo stałe połączenie. Bez tego nie ma wyników w Google ani raportu miesięcznego.', 'url' => $site ? $siteUrl . '/dane' : '/audyt/widocznosc',
                'done' => (bool) $db->val("SELECT 1 FROM seo_stats x JOIN seo_sites s ON s.id = x.site_id WHERE s.org_id = ? AND x.source = 'gsc' LIMIT 1", [$id])];
            $steps[] = ['key' => 'brand', 'title' => 'Dodaj logo do raportów dla klientów', 'why' => 'Logo, kolor i stopka trafią na każdy raport miesięczny.', 'url' => $site ? $siteUrl . '/raporty#wyglad' : '/audyt/widocznosc',
                'done' => !empty(Brand::settings($org)['report']['logo'])];
        }
        $steps[] = ['key' => 'monitor', 'title' => 'Opisz pierwszy monitor', 'why' => 'Jedno zdanie, np. „powiadom mnie, gdy kliknięcia z Google spadną o 30%”.', 'url' => '/monitory',
            'done' => (bool) $db->val('SELECT 1 FROM monitors WHERE org_id = ? LIMIT 1', [$id])];
        $steps[] = ['key' => 'team', 'title' => 'Zaproś osobę z zespołu', 'why' => 'Każdy ma własne konto, a powiadomienia trafiają do całego zespołu.', 'url' => '/ustawienia#zespol',
            'done' => (int) $db->val('SELECT COUNT(*) FROM users WHERE org_id = ?', [$id]) > 1];
        return $steps;
    }

    /** Lista do pokazania na pulpicie albo null, gdy wszystko zrobione lub firma ją ukryła. */
    public static function forDashboard(array $org): ?array
    {
        if (!empty(Brand::settings($org)['first_steps_hidden'])) {
            return null;
        }
        $steps = self::steps($org);
        $done = count(array_filter($steps, static fn (array $s): bool => $s['done']));
        return $done === count($steps) ? null : ['steps' => $steps, 'done' => $done, 'total' => count($steps)];
    }

    public static function hide(int $orgId): void
    {
        Brand::save($orgId, ['first_steps_hidden' => 1]);
    }
}
