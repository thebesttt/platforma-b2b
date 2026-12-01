<?php

use App\Modules\Tenders\BzpClient;
use App\Modules\Tenders\BzpNoticeParser;

return [
    'BZP: pusta treść z GetNoticeHtmlBodyById, treść ogłoszenia z GetNoticeQuery po numerze' => function () {
        $c = new BzpClient();
        $html = $c->noticeHtml('pusta-tresc-1', '2026/BZP 00999999/01');
        ok($html !== null, 'treść z zapytania po numerze');
        ok((bool) BzpNoticeParser::results($html), 'parser odczytuje wynik z tej treści');
        eq(null, $c->noticeHtml('pusta-tresc-1'), 'bez numeru nie ma skąd wziąć treści');
        // Zwykła ścieżka bez zmian: treść po identyfikatorze, bez drugiego zapytania.
        App\Core\Http::$log = [];
        ok($c->noticeHtml('08df43d2-7d1d-f757-0000-000000000000', '2026/BZP 00999999/01') !== null, 'treść po identyfikatorze');
        eq(1, count(App\Core\Http::$log));
    },
];
