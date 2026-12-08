<?php
use App\Core\Plans;

/** @var array $firms */
?>
<header class="page-head">
  <p class="crumbs"><a href="/ustawienia">Ustawienia</a> / Administracja platformy</p>
  <h1>Firmy, zaproszenia i pakiety</h1>
  <p class="muted small">Widzisz liczby o firmach, nie ich dane. W tym miesiącu wszystkie firmy zużyły <?= num_pl($totals['calls']) ?> <?= plural((int) $totals['calls'], 'użycie', 'użycia', 'użyć') ?> AI (<?= num_pl($totals['tokens']) ?> tokenów).</p>
</header>

<?php $hl = $health['latest']; $chip = ['ok' => 'low', 'warn' => 'mid', 'bad' => 'high', 'off' => 'neutral']; ?>
<section class="card flush" id="zrodla" aria-labelledby="ad-src">
  <div class="card-head"><h2 id="ad-src">Stan źródeł danych</h2><?php if ($health['at']): ?><span class="small muted">po zadaniu dziennym <?= e(local_dt((string) $health['at'])) ?></span><?php endif ?></div>
  <?php if (!$hl): ?>
    <p class="muted small" style="padding:0 20px 18px">Stan pojawi się po pierwszym zadaniu dziennym (GitHub Actions, codziennie rano). Gdy źródło przestanie działać, administratorzy z ADMIN_EMAILS dostaną e-mail.</p>
  <?php else: ?>
  <ul class="list-plain" style="padding:0 20px 8px">
    <?php foreach (App\Modules\Notify\SourceHealth::NAMES as $k => $name): if (!isset($hl[$k])) continue; $c = $hl[$k]; ?>
      <li>
        <span class="chip <?= $chip[$c['status']] ?? 'neutral' ?>"><?= e(App\Modules\Notify\SourceHealth::STATES[$c['status']] ?? $c['status']) ?></span>
        <b style="margin-left:6px"><?= e($name) ?></b> <span class="small muted"><?= e((string) $c['value']) ?></span>
        <div class="small" style="margin-top:4px"><?= e((string) $c['detail']) ?><?php if ($c['status'] !== 'ok' && $c['status'] !== 'off'): ?> <span class="muted">Ostatnio działało: <?= $health['lastOk'][$k] ? e(local_dt((string) $health['lastOk'][$k], 'd.m.Y')) : 'brak w historii' ?>.</span><?php endif ?></div>
      </li>
    <?php endforeach ?>
  </ul>
  <details style="padding:0 20px 18px">
    <summary class="small">Ostatnie przebiegi (<?= count($health['history']) ?>)</summary>
    <div class="table-wrap" style="margin-top:8px"><table>
      <thead><tr><th scope="col">Przebieg</th><th scope="col">BZP</th><th scope="col">TED</th><th scope="col">Treść wyników</th><th scope="col">Firmy</th><th scope="col">Google</th></tr></thead>
      <tbody><?php foreach ($health['history'] as $h): $hc = $h['checks']; ?>
        <tr><td class="small"><?= e(local_dt($h['at'], 'd.m H:i')) ?></td>
          <?php foreach (['bzp', 'ted', 'bzp_results', 'vat', 'google'] as $k): ?><td class="small"><?php if (isset($hc[$k])): ?><span class="chip <?= $chip[$hc[$k]['status']] ?? 'neutral' ?>"><?= e((string) $hc[$k]['value']) ?></span><?php else: ?>-<?php endif ?></td><?php endforeach ?></tr>
      <?php endforeach ?></tbody>
    </table></div>
  </details>
  <?php endif ?>
</section>

<section class="card flush" id="bledy" aria-labelledby="ad-err">
  <div class="card-head"><h2 id="ad-err">Błędy aplikacji</h2><span class="small muted">ostatnie <?= App\Core\ErrorLog::KEEP_DAYS ?> dni</span></div>
  <?php if (!$errors): ?>
    <p class="empty small" style="margin:0 20px 18px">Brak błędów w ostatnich <?= App\Core\ErrorLog::KEEP_DAYS ?> dniach. Gdy strona, widżet albo zadanie dzienne zakończy się błędem, pojawi się tutaj.</p>
  <?php else: ?>
  <ul class="list-plain" style="padding:0 20px 8px">
    <?php foreach ($errors as $er): ?>
      <li>
        <span class="chip <?= $er['last_at'] >= gmdate('Y-m-d H:i:s', time() - 86400) ? 'mid' : 'neutral' ?>"><?= num_pl((int) $er['hits']) ?> <?= plural((int) $er['hits'], 'raz', 'razy', 'razy') ?></span>
        <b style="margin-left:6px"><?= e((string) $er['kind']) ?></b> <span class="small muted">ostatnio <?= e(local_dt((string) $er['last_at'])) ?><?= $er['first_at'] !== $er['last_at'] ? ', pierwszy raz ' . e(local_dt((string) $er['first_at'])) : '' ?></span>
        <div class="small" style="margin-top:4px;overflow-wrap:anywhere"><?= e((string) $er['message']) ?></div>
        <div class="small muted" style="overflow-wrap:anywhere"><?= e(trim(($er['method'] ? $er['method'] . ' ' : '') . (string) $er['path'])) ?><?= $er['path'] && $er['place'] ? ', ' : '' ?><?= e((string) $er['place']) ?></div>
      </li>
    <?php endforeach ?>
  </ul>
  <p class="small muted" style="padding:0 20px 18px">Adresy e-mail, numery i tokeny są zamaskowane. Pełny opis błędu jest w logach usługi w Render.</p>
  <?php endif ?>
</section>

<section class="card flush" id="firmy" aria-labelledby="ad-firms">
  <div class="card-head"><h2 id="ad-firms">Firmy</h2><span class="chip neutral"><?= count($firms) ?></span></div>
  <div class="table-wrap"><table>
    <thead><tr><th scope="col">Firma</th><th scope="col" class="n">Osoby</th><th scope="col" class="n">AI w miesiącu</th><th scope="col" class="n">Czat</th><th scope="col">Ostatnie logowanie</th><th scope="col">Pakiet i stan</th></tr></thead>
    <tbody>
    <?php foreach ($firms as $f): $blocked = ($f['status'] ?? 'active') === 'blocked'; ?>
      <tr>
        <td><b><?= e($f['name']) ?></b><?= $f['operator'] ? ' <span class="chip info">prowadzi panel</span>' : '' ?><?= $blocked ? ' <span class="chip high">zablokowana</span>' : '' ?><br><span class="xs muted"><?= $f['nip'] ? 'NIP ' . e($f['nip']) . ', ' : '' ?>od <?= e(local_dt((string) $f['created_at'], 'd.m.Y')) ?></span></td>
        <td class="n"><?= (int) $f['people'] ?></td>
        <td class="n"><?= num_pl($f['ops']) ?><?= $f['ops_limit'] !== null ? ' z ' . num_pl($f['ops_limit']) : '' ?></td>
        <td class="n"><?= num_pl($f['chat']) ?><?= $f['chat_limit'] !== null ? ' z ' . num_pl($f['chat_limit']) : '' ?></td>
        <td class="small muted nowrap"><?= $f['last_login'] ? e(local_dt((string) $f['last_login'], 'd.m.Y H:i')) : 'nigdy' ?></td>
        <td>
          <?php if ($f['operator']): ?><span class="small muted">bez limitów</span>
          <?php else: ?>
          <form method="post" action="/administracja/firmy/<?= (int) $f['id'] ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <?= csrf_field() ?>
            <label class="sr-only" for="pl-<?= (int) $f['id'] ?>">Pakiet firmy <?= e($f['name']) ?></label>
            <select id="pl-<?= (int) $f['id'] ?>" name="plan" style="min-height:36px;width:auto"><?php foreach (['basic', 'extended'] as $p): ?><option value="<?= $p ?>"<?= $f['plan_key'] === $p ? ' selected' : '' ?>><?= e(Plans::PLANS[$p]) ?></option><?php endforeach ?></select>
            <label class="sr-only" for="st-<?= (int) $f['id'] ?>">Stan firmy <?= e($f['name']) ?></label>
            <select id="st-<?= (int) $f['id'] ?>" name="status" style="min-height:36px;width:auto"><option value="active"<?= $blocked ? '' : ' selected' ?>>aktywna</option><option value="blocked"<?= $blocked ? ' selected' : '' ?>>zablokowana</option></select>
            <button class="btn ghost sm" type="submit">Zapisz</button>
          </form>
          <?php endif ?>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <p class="sec-note" style="padding-top:12px">Blokada kończy sesje osób z firmy przy najbliższym kliknięciu i wyłącza jej widżet na stronie. Dane zostają. Płatności panel nie obsługuje: pakiet zmieniasz tu po ustaleniach z firmą.</p>
</section>

<section class="card stack-sm" id="zaproszenia" aria-labelledby="ad-inv">
  <h2 id="ad-inv">Zaproś firmę</h2>
  <p class="small muted" style="margin:0">Panel tworzy jednorazowy link dla podanego adresu. Konto powstanie dla tego adresu i w wybranym pakiecie. Link działa <?= App\Core\Invites::DAYS ?> dni.</p>
  <?php if ($link): ?>
    <div class="notice low" role="status">Link do wysłania (pokazujemy go tylko teraz): <code class="copy wrap" title="Kliknij, żeby skopiować"><?= e($link) ?></code></div>
  <?php endif ?>
  <form method="post" action="/administracja/zaproszenia" class="form-grid">
    <?= csrf_field() ?>
    <div class="field"><label for="iv-email">E-mail osoby z firmy</label><input id="iv-email" name="email" type="email" required maxlength="160"></div>
    <div class="field"><label for="iv-co">Nazwa firmy (opcjonalnie)</label><input id="iv-co" name="company" type="text" maxlength="160"></div>
    <div class="field"><label for="iv-plan">Pakiet</label><select id="iv-plan" name="plan"><?php foreach (['basic', 'extended'] as $p): ?><option value="<?= $p ?>"><?= e(Plans::PLANS[$p]) ?></option><?php endforeach ?></select></div>
    <div class="field" style="justify-content:flex-end"><button class="btn" type="submit">Utwórz zaproszenie</button></div>
  </form>
  <?php if (!$mailOn): ?><p class="small muted" style="margin:0">Poczta z panelu nie jest skonfigurowana, więc link wysyłasz samodzielnie.</p><?php endif ?>
  <?php if ($invites): ?>
    <div class="table-wrap"><table>
      <thead><tr><th scope="col">Czeka na użycie</th><th scope="col">Pakiet</th><th scope="col">Ważne do</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($invites as $i): ?>
        <tr><td><?= e($i['email']) ?><?= $i['company'] ? '<br><span class="xs muted">' . e($i['company']) . '</span>' : '' ?></td><td class="small"><?= e(Plans::PLANS[$i['plan']] ?? $i['plan']) ?></td><td class="small muted nowrap"><?= e(local_dt((string) $i['expires_at'], 'd.m.Y')) ?></td>
          <td><form method="post" action="/administracja/zaproszenia/<?= (int) $i['id'] ?>/usun"><?= csrf_field() ?><button class="link-btn small" type="submit">Wycofaj</button></form></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
  <?php endif ?>
</section>

<section class="card stack-sm" id="pakiety" aria-labelledby="ad-pl">
  <h2 id="ad-pl">Limity pakietów</h2>
  <p class="small muted" style="margin:0">Po wyczerpaniu przydziału AI panel wraca do wersji bez AI i niczego nie blokuje. Funkcje bez AI nie mają limitu użyć.</p>
  <form method="post" action="/administracja/pakiety">
    <?= csrf_field() ?>
    <div class="table-wrap"><table>
      <thead><tr><th scope="col">Limit</th><?php foreach ($limits as $p => $_): ?><th scope="col"><?= e(Plans::PLANS[$p]) ?></th><?php endforeach ?></tr></thead>
      <tbody>
      <?php foreach (Plans::LIMITS as $key => [$label, $hint]): ?>
        <tr><td><b><?= e($label) ?></b><br><span class="xs muted"><?= e($hint) ?></span></td>
          <?php foreach ($limits as $p => $vals): ?><td><label class="sr-only" for="lm-<?= $p ?>-<?= $key ?>"><?= e($label . ', ' . Plans::PLANS[$p]) ?></label><input id="lm-<?= $p ?>-<?= $key ?>" name="limit[<?= $p ?>][<?= $key ?>]" type="text" inputmode="numeric" maxlength="7" value="<?= (int) $vals[$key] ?>" style="max-width:120px"></td><?php endforeach ?></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
    <div style="margin-top:12px"><button class="btn ghost" type="submit">Zapisz limity</button></div>
  </form>
  <p class="small muted" style="margin:0">Tańszy model AI dla pakietu Podstawowego ustawia zmienna <code>AI_MODEL_BASIC</code>. Pusta oznacza ten sam model w obu pakietach.</p>
</section>

<section class="card stack-sm" id="awaryjne" aria-labelledby="ad-em">
  <h2 id="ad-em">Awaryjnie: wyłącz logowanie dwuetapowe</h2>
  <p class="small muted" style="margin:0">Dla osoby, która straciła telefon i kody zapasowe, a w jej firmie nie ma kto tego zrobić. Najpierw potwierdź inną drogą, że prosi o to właściciel konta.</p>
  <form method="post" action="/administracja/kody" class="searchbar">
    <?= csrf_field() ?>
    <label class="sr-only" for="em-email">E-mail konta</label>
    <input id="em-email" name="email" type="email" required placeholder="adres e-mail konta">
    <button class="btn ghost" type="submit">Wyłącz</button>
  </form>
</section>
