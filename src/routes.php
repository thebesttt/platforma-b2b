<?php
/** Wszystkie adresy aplikacji. 'auth' => true wymaga zalogowania. POST zawsze sprawdza token CSRF (brak tokenu = odpowiedź 403). */

declare(strict_types=1);

use App\Core\Router;
use App\Http\AdminController;
use App\Http\AuditController;
use App\Http\AuthController;
use App\Http\CampaignController;
use App\Http\CompanyController;
use App\Http\ConsentController;
use App\Http\ContentController;
use App\Http\CronController;
use App\Http\DashboardController;
use App\Http\GrantCallController;
use App\Http\InboundController;
use App\Http\LibraryController;
use App\Http\MonitorController;
use App\Http\OfferController;
use App\Http\OutreachController;
use App\Http\PlanController;
use App\Http\ProspectController;
use App\Http\ReportController;
use App\Http\RfqController;
use App\Http\SeoController;
use App\Http\SettingsController;
use App\Http\TenderController;
use App\Http\WidgetController;

return static function (Router $r): void {
    $a = ['auth' => true];

    // Strony publiczne i konto
    $r->get('/', [AuthController::class, 'home']);
    $r->get('/logowanie', [AuthController::class, 'loginForm']);
    $r->post('/logowanie', [AuthController::class, 'login']);
    $r->get('/logowanie/kod', [AuthController::class, 'codeForm']);
    $r->post('/logowanie/kod', [AuthController::class, 'code']);
    $r->get('/rejestracja', [AuthController::class, 'registerForm']);
    $r->post('/rejestracja', [AuthController::class, 'register']);
    $r->post('/wyloguj', [AuthController::class, 'logout']);
    $r->get('/haslo', [AuthController::class, 'forgotForm']);
    $r->post('/haslo', [AuthController::class, 'forgot']);
    $r->get('/haslo/{token}', [AuthController::class, 'resetForm']);
    $r->post('/haslo/{token}', [AuthController::class, 'reset']);

    // Raport audytu treści dla klienta: link z losowym tokenem, bez logowania
    $r->get('/r/{token}', [ContentController::class, 'publicReport']);

    // Wypisanie z wiadomości: link w stopce e-maila. Bez logowania, bez sesji, bez tokenu CSRF (odbiorca nie ma konta).
    // Strona zgody na ofertę: adres jest wydrukowany w liście wysłanym pocztą. Bez logowania, sesji i plików cookie.
    $r->get('/z/{code}', [ConsentController::class, 'page']);
    $r->post('/z/{code}', [ConsentController::class, 'page'], ['csrf' => false]);
    // Raport z audytu strony dla firmy z listy potencjalnych klientów: link z losowym tokenem, bez logowania i plików cookie.
    $r->get('/raport/{token}', [ConsentController::class, 'report']);
    // Raport miesięczny dla klienta agencji: link z losowym tokenem, bez logowania i plików cookie.
    $r->get('/m/{token}', [ReportController::class, 'publicReport']);
    $r->get('/wypisz/{token}', [OutreachController::class, 'unsubForm']);
    $r->post('/wypisz/{token}', [OutreachController::class, 'unsubForm'], ['csrf' => false]);

    // Zadania cykliczne (wywołuje GitHub Actions lub cron hostingu z tokenem)
    // Tylko POST z tokenem w nagłówku: GET zostawiałby token w logach proxy i hostingu, a zadanie zmienia dane.
    $r->post('/cron/run', [CronController::class, 'run'], ['csrf' => false]);

    // Widżet zapytań na stronie firmy: bez logowania, bez sesji i bez tokenu CSRF. Chroni go lista dozwolonych stron i limity.
    $r->get('/w/{file}', [WidgetController::class, 'script']);
    $r->post('/w/{id}/start', [WidgetController::class, 'start'], ['csrf' => false]);
    $r->post('/w/{id}/answer', [WidgetController::class, 'answer'], ['csrf' => false]);
    $r->post('/w/{id}/ask', [WidgetController::class, 'ask'], ['csrf' => false]);
    $r->post('/w/{id}/lead', [WidgetController::class, 'lead'], ['csrf' => false]);

    $r->get('/pulpit', [DashboardController::class, 'index'], $a);
    $r->post('/pulpit/pierwsze-kroki/ukryj', [DashboardController::class, 'hideFirstSteps'], $a);
    // Monitory opisane jednym zdaniem i powiadomienia z nich
    $r->get('/monitory', [MonitorController::class, 'index'], $a);
    $r->post('/monitory', [MonitorController::class, 'save'], $a);
    $r->post('/monitory/rozpoznaj', [MonitorController::class, 'parse'], $a);
    $r->post('/monitory/anuluj', [MonitorController::class, 'cancel'], $a);
    $r->post('/monitory/przeczytane', [MonitorController::class, 'read'], $a);
    $r->post('/monitory/{id}/sprawdz', [MonitorController::class, 'check'], $a);
    $r->post('/monitory/{id}/wlacz', [MonitorController::class, 'toggle'], $a);
    $r->post('/monitory/{id}/usun', [MonitorController::class, 'delete'], $a);

    // Zapytania ze strony
    $r->get('/zapytania', [InboundController::class, 'index'], $a);
    $r->get('/zapytania/ustawienia', [InboundController::class, 'settings'], $a);
    $r->post('/zapytania/ustawienia', [InboundController::class, 'saveSettings'], $a);
    $r->get('/zapytania/podglad', [InboundController::class, 'preview'], $a);
    $r->get('/zapytania/wyniki', [InboundController::class, 'results'], $a);
    $r->get('/zapytania/wiedza', [InboundController::class, 'knowledge'], $a);
    $r->post('/zapytania/wiedza', [InboundController::class, 'knowledgeAdd'], $a);
    $r->post('/zapytania/wiedza/{id}/usun', [InboundController::class, 'knowledgeDelete'], $a);
    $r->get('/zapytania/{id}', [InboundController::class, 'show'], $a);
    $r->post('/zapytania/{id}/status', [InboundController::class, 'status'], $a);
    $r->post('/zapytania/{id}/usun', [InboundController::class, 'delete'], $a);

    // Przetargi
    $r->get('/przetargi', [TenderController::class, 'index'], $a);
    $r->get('/przetargi/szukaj', [TenderController::class, 'search'], $a);
    $r->get('/przetargi/wyniki', [TenderController::class, 'results'], $a);
    $r->get('/przetargi/plany', [PlanController::class, 'index'], $a);
    $r->post('/przetargi/plany/{id}/status', [PlanController::class, 'status'], $a);
    $r->get('/przetargi/{id}', [TenderController::class, 'show'], $a);
    $r->post('/przetargi/{id}/status', [TenderController::class, 'status'], $a);
    $r->post('/przetargi/{id}/do-ofert', [TenderController::class, 'toOffers'], $a);
    $r->post('/przetargi/{id}/dokumenty', [TenderController::class, 'upload'], $a);
    $r->post('/przetargi/{id}/dokumenty/{doc}/usun', [TenderController::class, 'deleteDocument'], $a);
    $r->post('/przetargi/{id}/analiza', [TenderController::class, 'analyze'], $a);
    $r->post('/przetargi/{id}/pytanie', [TenderController::class, 'ask'], $a);
    $r->get('/przetargi/{id}/kalendarz', [TenderController::class, 'calendar'], $a);
    $r->get('/profile', [TenderController::class, 'profiles'], $a);
    $r->get('/profile/nowy', [TenderController::class, 'profileForm'], $a);
    $r->post('/profile', [TenderController::class, 'profileSave'], $a);
    $r->get('/profile/{id}', [TenderController::class, 'profileForm'], $a);
    $r->post('/profile/{id}', [TenderController::class, 'profileSave'], $a);
    $r->post('/profile/{id}/usun', [TenderController::class, 'profileDelete'], $a);

    // Oferty, wnioski i biblioteka firmy
    $r->get('/oferty', [OfferController::class, 'index'], $a);
    $r->post('/oferty', [OfferController::class, 'create'], $a);
    $r->get('/oferty/nabory', [GrantCallController::class, 'index'], $a);
    $r->post('/oferty/nabory', [GrantCallController::class, 'save'], $a);
    $r->post('/oferty/nabory/szukaj', [GrantCallController::class, 'search'], $a);
    $r->post('/oferty/nabory/znalezione/{id}', [GrantCallController::class, 'found'], $a);
    $r->post('/oferty/nabory/{id}', [GrantCallController::class, 'save'], $a);
    $r->post('/oferty/nabory/{id}/stan', [GrantCallController::class, 'state'], $a);
    $r->get('/oferty/{id}', [OfferController::class, 'show'], $a);
    $r->post('/oferty/{id}', [OfferController::class, 'update'], $a);
    $r->post('/oferty/{id}/sekcje/{key}', [OfferController::class, 'saveSection'], $a);
    $r->post('/oferty/{id}/sekcje/{key}/ai', [OfferController::class, 'aiSection'], $a);
    $r->post('/oferty/{id}/sekcje/{key}/osoba', [OfferController::class, 'assign'], $a);
    $r->post('/oferty/{id}/warunki', [OfferController::class, 'eligibility'], $a);
    $r->post('/oferty/{id}/napisz', [OfferController::class, 'writeAll'], $a);
    $r->post('/oferty/{id}/lista', [OfferController::class, 'checkAdd'], $a);
    $r->post('/oferty/{id}/lista/{item}', [OfferController::class, 'checkUpdate'], $a);
    $r->post('/oferty/{id}/dokumenty', [OfferController::class, 'upload'], $a);
    $r->get('/oferty/{id}/docx', [OfferController::class, 'docx'], $a);
    $r->post('/oferty/{id}/usun', [OfferController::class, 'delete'], $a);
    $r->get('/biblioteka', [LibraryController::class, 'index'], $a);
    $r->post('/biblioteka', [LibraryController::class, 'save'], $a);
    $r->get('/biblioteka/{id}', [LibraryController::class, 'edit'], $a);
    $r->post('/biblioteka/{id}', [LibraryController::class, 'save'], $a);
    $r->post('/biblioteka/{id}/usun', [LibraryController::class, 'delete'], $a);

    // Kontrahenci i należności
    $r->get('/kontrahenci', [CompanyController::class, 'index'], $a);
    $r->get('/kontrahenci/sprawdz', [CompanyController::class, 'check'], $a);
    $r->post('/kontrahenci/alerty', [CompanyController::class, 'readAlerts'], $a);
    $r->get('/kontrahenci/{nip}', [CompanyController::class, 'show'], $a);
    $r->post('/kontrahenci/{nip}/odswiez', [CompanyController::class, 'refresh'], $a);
    $r->post('/kontrahenci/{nip}/obserwuj', [CompanyController::class, 'watch'], $a);
    $r->post('/kontrahenci/{nip}/naleznosci', [CompanyController::class, 'addReceivable'], $a);
    $r->post('/kontrahenci/{nip}/biala-lista', [CompanyController::class, 'vatCheck'], $a);
    $r->get('/kontrahenci/{nip}/biala-lista.csv', [CompanyController::class, 'vatCsv'], $a);
    $r->post('/kontrahenci/{nip}/sprawdzenia', [CompanyController::class, 'saveCheck'], $a);
    $r->post('/kontrahenci/{nip}/sprawdzenia/{id}/usun', [CompanyController::class, 'deleteCheck'], $a);
    $r->post('/naleznosci/{id}', [CompanyController::class, 'updateReceivable'], $a);
    $r->get('/naleznosci/{id}/wezwanie', [CompanyController::class, 'demand'], $a);

    // Klienci i wiadomości
    $r->get('/klienci', [OutreachController::class, 'index'], $a);
    $r->get('/klienci/nowy', [OutreachController::class, 'contactForm'], $a);
    $r->get('/klienci/idealny-klient', [OutreachController::class, 'icp'], $a);
    $r->post('/klienci/idealny-klient', [OutreachController::class, 'icpSave'], $a);
    $r->get('/klienci/kampanie', [CampaignController::class, 'index'], $a);
    $r->post('/klienci/kampanie', [CampaignController::class, 'create'], $a);
    $r->get('/klienci/kampanie/{id}', [CampaignController::class, 'show'], $a);
    $r->post('/klienci/kampanie/{id}', [CampaignController::class, 'save'], $a);
    $r->post('/klienci/kampanie/{id}/odbiorcy', [CampaignController::class, 'recipients'], $a);
    $r->post('/klienci/kampanie/{id}/ai', [CampaignController::class, 'ai'], $a);
    $r->post('/klienci/kampanie/{id}/wersja/{rid}', [CampaignController::class, 'version'], $a);
    $r->post('/klienci/kampanie/{id}/potwierdz', [CampaignController::class, 'acknowledge'], $a);
    $r->post('/klienci/kampanie/{id}/wyslij', [CampaignController::class, 'send'], $a);
    $r->post('/klienci/kampanie/{id}/pobierz', [CampaignController::class, 'download'], $a);
    $r->post('/klienci/kampanie/{id}/usun', [CampaignController::class, 'delete'], $a);
    $r->get('/klienci/dotacje-ue', [ProspectController::class, 'eu'], $a);
    $r->post('/klienci/dotacje-ue/dodaj', [ProspectController::class, 'addFromEu'], $a);
    $r->get('/klienci/potencjalni', [ProspectController::class, 'index'], $a);
    $r->post('/klienci/potencjalni/kryteria', [ProspectController::class, 'saveCriteria'], $a);
    $r->get('/klienci/potencjalni/kod-qr.png', [ProspectController::class, 'card'], $a);
    $r->post('/klienci/potencjalni/kod-qr', [ProspectController::class, 'card'], $a);
    $r->get('/klienci/potencjalni/listy', [ProspectController::class, 'letters'], $a);
    $r->post('/klienci/potencjalni/listy', [ProspectController::class, 'letters'], $a);
    $r->post('/klienci/potencjalni/z-przetargow', [ProspectController::class, 'addFromResults'], $a);
    $r->post('/klienci/potencjalni/z-ceidg', [ProspectController::class, 'addFromCeidg'], $a);
    $r->post('/klienci/potencjalni/lista', [ProspectController::class, 'addList'], $a);
    $r->post('/klienci/potencjalni/krok', [ProspectController::class, 'step'], $a);
    $r->get('/klienci/potencjalni/{id}', [ProspectController::class, 'show'], $a);
    $r->post('/klienci/potencjalni/{id}', [ProspectController::class, 'save'], $a);
    $r->post('/klienci/potencjalni/{id}/stan', [ProspectController::class, 'state'], $a);
    $r->post('/klienci/potencjalni/{id}/strona', [ProspectController::class, 'checkSite'], $a);
    $r->post('/klienci/potencjalni/{id}/oferta', [ProspectController::class, 'pitch'], $a);
    $r->post('/klienci/potencjalni/{id}/zaproszenie', [ProspectController::class, 'invite'], $a);
    $r->post('/klienci/potencjalni/{id}/zgoda', [ProspectController::class, 'consent'], $a);
    $r->post('/klienci/potencjalni/{id}/audyt', [ProspectController::class, 'audit'], $a);
    $r->post('/klienci/potencjalni/{id}/kontakt', [ProspectController::class, 'contact'], $a);
    $r->get('/klienci/potencjalni/{id}/list', [ProspectController::class, 'letter'], $a);
    $r->post('/klienci/potencjalni/{id}/list', [ProspectController::class, 'letter'], $a);
    $r->get('/klienci/zapytania', [RfqController::class, 'index'], $a);
    $r->post('/klienci/zapytania', [RfqController::class, 'save'], $a);
    $r->post('/klienci/zapytania/{id}', [RfqController::class, 'save'], $a);
    $r->post('/klienci/zapytania/{id}/stan', [RfqController::class, 'state'], $a);
    $r->get('/klienci/przypomnienia', [OutreachController::class, 'sequences'], $a);
    $r->post('/klienci/przypomnienia/limit', [OutreachController::class, 'saveLimit'], $a);
    $r->post('/klienci/przypomnienia/{id}/zatrzymaj', [OutreachController::class, 'stopSequence'], $a);
    $r->post('/klienci', [OutreachController::class, 'contactSave'], $a);
    $r->get('/klienci/{id}', [OutreachController::class, 'contactForm'], $a);
    $r->post('/klienci/{id}', [OutreachController::class, 'contactSave'], $a);
    $r->post('/klienci/{id}/wypisz', [OutreachController::class, 'unsubscribe'], $a);
    $r->post('/klienci/{id}/odpowiedz', [OutreachController::class, 'replied'], $a);
    $r->get('/klienci/{id}/wiadomosc', [OutreachController::class, 'compose'], $a);
    $r->post('/klienci/{id}/wiadomosc', [OutreachController::class, 'saveMessage'], $a);
    $r->get('/wiadomosci/{id}', [OutreachController::class, 'message'], $a);
    $r->get('/wiadomosci/{id}/eml', [OutreachController::class, 'eml'], $a);
    $r->post('/wiadomosci/{id}/wyslana', [OutreachController::class, 'markSent'], $a);

    // Audyt strony, konkurencja i reklamy
    $r->get('/audyt', [AuditController::class, 'index'], $a);
    $r->post('/audyt', [AuditController::class, 'run'], $a);
    $r->get('/audyt/porownanie', [AuditController::class, 'compare'], $a);
    // Audyt treści pod wyszukiwarki i AI (trasy muszą być przed /audyt/{id})
    $r->get('/audyt/tresc', [ContentController::class, 'index'], $a);
    $r->post('/audyt/tresc', [ContentController::class, 'add'], $a);
    $r->get('/audyt/wytyczne', [ContentController::class, 'guidelines'], $a);
    $r->get('/audyt/tresc/mapa', [ContentController::class, 'sitemap'], $a);
    // Pobranie mapy witryny łączy się z obcą stroną, więc idzie formularzem POST z tokenem CSRF, nie linkiem.
    $r->post('/audyt/tresc/mapa/pobierz', [ContentController::class, 'sitemap'], $a);
    $r->post('/audyt/tresc/mapa', [ContentController::class, 'sitemapAdd'], $a);
    $r->post('/audyt/tresc/audyt/{id}/krok', [ContentController::class, 'step'], $a);
    $r->post('/audyt/tresc/audyt/{id}/dokoncz', [ContentController::class, 'finish'], $a);
    $r->get('/audyt/tresc/{id}', [ContentController::class, 'show'], $a);
    $r->post('/audyt/tresc/{id}/audyt', [ContentController::class, 'run'], $a);
    $r->get('/audyt/tresc/{id}/porownanie', [ContentController::class, 'compare'], $a);
    $r->post('/audyt/tresc/{id}/pytania', [ContentController::class, 'questions'], $a);
    $r->post('/audyt/tresc/{id}/link', [ContentController::class, 'share'], $a);
    $r->post('/audyt/tresc/{id}/usun', [ContentController::class, 'delete'], $a);
    // Widoczność: Search Console, odpowiedzi AI i konkurencja (trasy muszą być przed /audyt/{id})
    $r->get('/audyt/widocznosc', [SeoController::class, 'index'], $a);
    $r->post('/audyt/widocznosc', [SeoController::class, 'add'], $a);
    $r->get('/audyt/widocznosc/google/polacz', [SeoController::class, 'googleConnect'], $a);
    $r->get('/audyt/widocznosc/google/powrot', [SeoController::class, 'googleReturn'], $a);
    $r->post('/audyt/widocznosc/google/odlacz', [SeoController::class, 'googleDisconnect'], $a);
    $r->post('/audyt/widocznosc/cloudflare', [SeoController::class, 'cloudflareToken'], $a);
    $r->get('/audyt/widocznosc/{id}', [SeoController::class, 'google'], $a);
    $r->get('/audyt/widocznosc/{id}/ai', [SeoController::class, 'ai'], $a);
    $r->get('/audyt/widocznosc/{id}/konkurencja', [SeoController::class, 'rivals'], $a);
    $r->post('/audyt/widocznosc/{id}/konkurencja', [SeoController::class, 'saveRivals'], $a);
    $r->get('/audyt/widocznosc/{id}/dane', [SeoController::class, 'data'], $a);
    // Raporty miesięczne dla klienta: przygotowanie, notatki agencji, link
    $r->get('/audyt/widocznosc/{id}/raporty', [ReportController::class, 'index'], $a);
    $r->post('/audyt/widocznosc/{id}/raporty', [ReportController::class, 'create'], $a);
    $r->post('/audyt/widocznosc/{id}/raporty/wyglad', [ReportController::class, 'brand'], $a);
    $r->get('/audyt/widocznosc/{id}/raporty/{rid}', [ReportController::class, 'show'], $a);
    $r->post('/audyt/widocznosc/{id}/raporty/{rid}', [ReportController::class, 'update'], $a);
    $r->post('/audyt/widocznosc/{id}/raporty/{rid}/usun', [ReportController::class, 'delete'], $a);
    $r->post('/audyt/widocznosc/{id}/import', [SeoController::class, 'import'], $a);
    $r->post('/audyt/widocznosc/{id}/wklej', [SeoController::class, 'paste'], $a);
    $r->post('/audyt/widocznosc/{id}/ustawienia', [SeoController::class, 'settings'], $a);
    $r->post('/audyt/widocznosc/{id}/pobierz', [SeoController::class, 'sync'], $a);
    $r->post('/audyt/widocznosc/{id}/usun', [SeoController::class, 'delete'], $a);
    $r->get('/audyt/{id}', [AuditController::class, 'show'], $a);
    $r->get('/reklamy', [AuditController::class, 'ads'], $a);

    // Ustawienia
    // Administracja platformy: tylko adresy z ADMIN_EMAILS (dla innych 404)
    $r->get('/administracja', [AdminController::class, 'index'], $a);
    $r->post('/administracja/firmy/{id}', [AdminController::class, 'firm'], $a);
    $r->post('/administracja/zaproszenia', [AdminController::class, 'invite'], $a);
    $r->post('/administracja/zaproszenia/{id}/usun', [AdminController::class, 'revokeInvite'], $a);
    $r->post('/administracja/pakiety', [AdminController::class, 'limits'], $a);
    $r->post('/administracja/kody', [AdminController::class, 'resetTwoFactor'], $a);
    $r->get('/ustawienia', [SettingsController::class, 'index'], $a);
    $r->post('/ustawienia', [SettingsController::class, 'save'], $a);
    $r->post('/ustawienia/haslo', [SettingsController::class, 'password'], $a);
    $r->post('/ustawienia/zespol', [SettingsController::class, 'invite'], $a);
    $r->post('/ustawienia/zespol/{id}/usun', [SettingsController::class, 'removeMember'], $a);
    $r->post('/ustawienia/zespol/{id}/kody', [SettingsController::class, 'resetMemberTwoFactor'], $a);
    $r->post('/ustawienia/wyloguj-wszedzie', [SettingsController::class, 'logoutEverywhere'], $a);
    $r->get('/ustawienia/logowanie-dwuetapowe', [SettingsController::class, 'twoFactor'], $a);
    $r->post('/ustawienia/logowanie-dwuetapowe/start', [SettingsController::class, 'twoFactorStart'], $a);
    $r->post('/ustawienia/logowanie-dwuetapowe/wlacz', [SettingsController::class, 'twoFactorEnable'], $a);
    $r->post('/ustawienia/logowanie-dwuetapowe/wylacz', [SettingsController::class, 'twoFactorDisable'], $a);
    $r->get('/ustawienia/dane-firmy.zip', [SettingsController::class, 'export'], $a);
    $r->post('/ustawienia/usun-firme', [SettingsController::class, 'deleteOrg'], $a);
    $r->post('/ustawienia/test-ai', [SettingsController::class, 'testAi'], $a);
    $r->post('/ustawienia/test-ceidg', [SettingsController::class, 'testCeidg'], $a);
    $r->post('/ustawienia/test-google', [SettingsController::class, 'testGoogle'], $a);
    $r->post('/ustawienia/wyglad', [SettingsController::class, 'appearance'], $a);
    $r->post('/ustawienia/test-poczty', [SettingsController::class, 'testMail'], $a);
    $r->post('/ustawienia/przeglad', [SettingsController::class, 'digest'], $a);
    $r->get('/ustawienia/uokik', [SettingsController::class, 'uokik'], $a);
    $r->post('/ustawienia/uokik', [SettingsController::class, 'uokikUpload'], $a);
};
