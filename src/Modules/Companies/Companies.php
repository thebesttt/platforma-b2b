<?php

declare(strict_types=1);

namespace App\Modules\Companies;

use App\Core\Db;
use App\Core\Nip;
use App\Core\Plans;

/** Karta firmy po NIP: pobranie z rejestrów, ocena ryzyka, obserwowanie i alerty o zmianach. */
final class Companies
{
    public const FRESH_FOR = 86400; // biała lista ma dzienny limit zapytań

    public static function byNip(string $nip): ?array
    {
        return Db::get()->one('SELECT * FROM companies WHERE nip = ?', [Nip::clean($nip)]);
    }

    public static function find(int $id): ?array
    {
        return Db::get()->one('SELECT * FROM companies WHERE id = ?', [$id]);
    }

    /**
     * Zwraca kartę firmy, odświeżając dane z rejestrów, jeśli są starsze niż doba (albo $force).
     * @return array{ok: bool, company?: array, error?: string, changes?: string[]}
     */
    public static function lookup(string $nip, bool $force = false, ?array $prefetchedWl = null): array
    {
        $nip = Nip::clean($nip);
        if (!Nip::valid($nip)) {
            return ['ok' => false, 'error' => 'Numer NIP jest nieprawidłowy - sprawdź cyfry.'];
        }
        $existing = self::byNip($nip);
        if ($existing && !$force && $existing['refreshed_at'] && strtotime($existing['refreshed_at'] . ' UTC') > time() - self::FRESH_FOR) {
            return ['ok' => true, 'company' => $existing, 'changes' => []];
        }

        // $prefetchedWl: wynik z zapytania zbiorczego (odświeżanie obserwowanych firm).
        $wl = $prefetchedWl ?? Registries::whiteList($nip);
        if (!$wl['ok']) {
            if ($existing) {
                return ['ok' => true, 'company' => $existing, 'changes' => [], 'error' => $wl['error'] . ' Pokazujemy dane z ' . local_dt($existing['refreshed_at']) . '.'];
            }
            return ['ok' => false, 'error' => $wl['error']];
        }
        $subject = $wl['subject'];
        if ($subject && !empty($wl['request']['id'])) {
            // Klucz zapytania z MF przy ostatnim pobraniu karty: widać go na karcie obok danych z wykazu.
            $subject['_request'] = $wl['request'];
        }
        $krsNo = $subject['krs'] ?? ($existing['krs'] ?? null);
        $krsSummary = [];
        $krsRaw = null;
        if ($krsNo) {
            $k = Registries::krs((string) $krsNo);
            if ($k['ok'] && $k['odpis']) {
                $krsRaw = $k['odpis'];
                $krsSummary = Registries::krsSummary($k['odpis']);
            } elseif ($existing && $existing['krs_json']) {
                $krsSummary = json_in($existing['krs_json']);
            }
        }
        $name = $subject['name'] ?? ($krsSummary['name'] ?? ($existing['name'] ?? null));
        if (!$subject && !$krsSummary && !$existing) {
            return ['ok' => false, 'error' => 'Tej firmy nie ma w wykazie podatników VAT, więc nie możemy pobrać jej danych. Dotyczy to m.in. firm zwolnionych z VAT i części jednostek publicznych.'];
        }
        $uokik = Uokik::forCompany($nip, (string) $name);
        $risk = Risk::assess($subject, $krsSummary, $uokik);

        $snapshot = [
            'vat' => $subject['statusVat'] ?? null,
            'accounts' => $subject['accountsHash'] ?? null,
            'name' => $name,
            'board' => $krsSummary['board'] ?? null,
            'dzial4' => !empty($krsSummary['dzial4']),
            'dzial6' => $krsSummary['dzial6_keys'] ?? [],
            'uokik' => array_column($uokik, 'signature'),
            'statement' => $krsSummary['last_statement_period_end'] ?? null,
        ];
        $hash = substr(hash('sha256', json_out($snapshot)), 0, 32);
        $changes = $existing ? self::diff(json_in($existing['signals_json'])['snapshot'] ?? [], $snapshot) : [];

        $row = [
            'nip' => $nip,
            'regon' => $subject['regon'] ?? ($existing['regon'] ?? null),
            'krs' => $krsNo ? str_pad((string) $krsNo, 10, '0', STR_PAD_LEFT) : null,
            'name' => $name,
            'search' => search_text((string) $name),
            'legal_form' => $krsSummary['legal_form'] ?? ($subject['pesel'] ?? null ? 'Jednoosobowa działalność gospodarcza' : ($existing['legal_form'] ?? null)),
            'vat_status' => $subject['statusVat'] ?? null,
            // Firma spoza wykazu VAT zachowuje adres, który już mamy (np. z CEIDG).
            'address' => $subject['workingAddress'] ?? ($subject['residenceAddress'] ?? ($krsSummary['address'] ?? ($existing['address'] ?? null))),
            'pkd' => isset($krsSummary['pkd'][0]) ? $krsSummary['pkd'][0] : null,
            'registered_at' => $krsSummary['registered_at'] ?? ($subject['registrationLegalDate'] ?? ($existing['registered_at'] ?? null)),
            'whitelist_json' => $subject ? json_out(array_diff_key($subject, ['pesel' => 1])) : null,
            'krs_json' => $krsSummary ? json_out($krsSummary) : null,
            'signals_json' => json_out(['risk' => $risk, 'uokik' => $uokik, 'snapshot' => $snapshot]),
            'risk_score' => $risk['score'],
            'snapshot_hash' => $hash,
            'refreshed_at' => now_utc(),
        ];
        $db = Db::get();
        if ($existing) {
            $db->update('companies', $row, 'id = ?', [(int) $existing['id']]);
            $id = (int) $existing['id'];
        } else {
            $row['created_at'] = now_utc();
            $id = $db->insert('companies', $row);
        }
        if ($changes) {
            self::alertWatchers($id, (string) $name, $changes, $risk);
        }
        unset($krsRaw);
        return ['ok' => true, 'company' => self::find($id), 'changes' => $changes];
    }

    /** @return string[] opisy zmian zrozumiałe dla użytkownika */
    public static function diff(array $old, array $new): array
    {
        if (!$old) {
            return [];
        }
        $out = [];
        if (($old['vat'] ?? null) !== ($new['vat'] ?? null)) {
            $out[] = 'Zmiana statusu VAT: ' . ($old['vat'] ?? 'brak') . ' → ' . ($new['vat'] ?? 'brak');
        }
        if (($old['accounts'] ?? null) !== ($new['accounts'] ?? null)) {
            $out[] = 'Zmiana rachunków bankowych na białej liście VAT - potwierdź numer konta przed przelewem';
        }
        // Starsze zapisy kart nie mają wszystkich pól, więc każde czytamy z „?? null”.
        if (($old['board'] ?? null) !== ($new['board'] ?? null) && ($old['board'] ?? null) !== null) {
            $out[] = 'Zmiana składu zarządu w KRS';
        }
        if (empty($old['dzial4']) && !empty($new['dzial4'])) {
            $out[] = 'Nowe wpisy o zaległościach lub wierzytelnościach w KRS (dział 4)';
        }
        if (($old['dzial6'] ?? []) !== ($new['dzial6'] ?? [])) {
            $out[] = 'Zmiana w dziale 6 KRS (likwidacja, upadłość, przekształcenia)';
        }
        $newDecisions = array_diff($new['uokik'] ?? [], $old['uokik'] ?? []);
        if ($newDecisions) {
            $out[] = 'Nowa decyzja UOKiK o opóźnianiu płatności: ' . implode(', ', $newDecisions);
        }
        if (($old['statement'] ?? null) !== ($new['statement'] ?? null) && !empty($new['statement'])) {
            $out[] = 'Nowe sprawozdanie finansowe w KRS';
        }
        if (($old['name'] ?? null) !== ($new['name'] ?? null) && !empty($old['name'])) {
            $out[] = 'Zmiana nazwy firmy';
        }
        return $out;
    }

    private static function alertWatchers(int $companyId, string $name, array $changes, array $risk): void
    {
        $db = Db::get();
        $level = $risk['level'] === 'high' ? 'high' : 'mid';
        foreach ($db->all('SELECT org_id FROM watchlist WHERE company_id = ?', [$companyId]) as $w) {
            foreach ($changes as $c) {
                $db->insert('alerts', [
                    'org_id' => $w['org_id'],
                    'company_id' => $companyId,
                    'level' => str_contains($c, 'UOKiK') || str_contains($c, 'dział 4') || str_contains($c, 'dziale 6') || str_contains($c, 'rachunków') ? 'high' : $level,
                    'title' => $name,
                    'detail' => $c,
                    'created_at' => now_utc(),
                ]);
            }
        }
    }

    /** Odświeża obserwowane firmy (zadanie codzienne). */
    public static function refreshWatched(int $limit = 80): array
    {
        // Najpierw firmy jeszcze nieodświeżane, potem najdawniej odświeżane. Samo „ORDER BY refreshed_at” w PostgreSQL
        // stawia puste daty na końcu, więc firmy dodane z CEIDG (bez daty) nigdy nie doczekałyby się kolejki.
        // Obserwowane tylko przez zablokowane firmy nie zużywają dziennego limitu wykazu VAT.
        $rows = Db::get()->all(
            'SELECT c.nip, c.refreshed_at FROM companies c
              WHERE EXISTS (SELECT 1 FROM watchlist w WHERE w.company_id = c.id AND ' . Plans::activeOrgs('w.org_id') . ')
              ORDER BY CASE WHEN c.refreshed_at IS NULL THEN 0 ELSE 1 END, c.refreshed_at, c.id LIMIT ' . (int) $limit
        );
        $done = 0;
        $changed = 0;
        $failed = 0;
        // Biała lista: jedno zapytanie na 30 firm zamiast 30 osobnych (API ma dzienny limit zapytań).
        $wl = Registries::whiteListMany(array_column($rows, 'nip'));
        foreach ($rows as $r) {
            $pre = $wl[$r['nip']] ?? null;
            if ($pre && !$pre['ok']) {
                $failed++;
                continue; // rejestr niedostępny - zostawiamy dotychczasowe dane, spróbujemy jutro
            }
            $res = self::lookup($r['nip'], true, $pre);
            $done++;
            $changed += count($res['changes'] ?? []);
            usleep(200000);
        }
        return ['checked' => $done, 'changes' => $changed, 'failed' => $failed];
    }

    public static function isWatched(int $orgId, int $companyId): bool
    {
        return (bool) Db::get()->val('SELECT 1 FROM watchlist WHERE org_id = ? AND company_id = ?', [$orgId, $companyId]);
    }
}
