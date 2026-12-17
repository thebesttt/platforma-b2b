#!/usr/bin/env python3
"""Test obciążenia działającej aplikacji: zalogowani użytkownicy i odwiedzający widżet jednocześnie.

python3 tests/load_test.py http://localhost:10001 ci-kod [użytkownicy=5] [odwiedzający=20]

Zakłada konta z kodem zaproszenia, a potem naraz: każdy użytkownik otwiera 8 ekranów panelu, a każdy odwiedzający
przechodzi widżet od otwarcia do wysłania zapytania (podgląd z adresu panelu z tokenem podglądu ze strony „Podgląd”,
więc nie trzeba dopuszczać strony).
Każdy odwiedzający ma inny adres w X-Forwarded-For, tak jak prawdziwi ludzie za proxy Render, więc limity prób na adres
nie zaniżają wyniku. Kończy się błędem, gdy którekolwiek zapytanie nie przejdzie. Bez zewnętrznych bibliotek.
"""
import http.cookiejar
import json
import re
import sys
import time
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor

BASE = sys.argv[1].rstrip('/')
CODE = sys.argv[2]
USERS = int(sys.argv[3]) if len(sys.argv) > 3 else 5
VISITORS = int(sys.argv[4]) if len(sys.argv) > 4 else 20
PAGES = ['/pulpit', '/przetargi', '/zapytania', '/ustawienia', '/klienci', '/kontrahenci', '/audyt', '/monitory']
TIMEOUT = 120


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def opener(ip, follow=True):
    jar = http.cookiejar.CookieJar()
    handlers = [urllib.request.HTTPCookieProcessor(jar)] + ([] if follow else [NoRedirect()])
    o = urllib.request.build_opener(*handlers)
    o.addheaders = [('X-Forwarded-For', ip), ('User-Agent', 'load-test')]
    return o


def call(o, method, path, data=None, headers=None):
    body = None
    h = dict(headers or {})
    if isinstance(data, dict):
        body = urllib.parse.urlencode(data).encode()
        h.setdefault('Content-Type', 'application/x-www-form-urlencoded')
    elif isinstance(data, str):
        body = data.encode()
    req = urllib.request.Request(BASE + path, data=body, method=method, headers=h)
    start = time.monotonic()
    try:
        with o.open(req, timeout=TIMEOUT) as r:
            return r.status, r.read().decode('utf-8', 'replace'), time.monotonic() - start, r.geturl()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace'), time.monotonic() - start, path
    except Exception as e:  # zerwane połączenie, przekroczony czas
        return 0, str(e), time.monotonic() - start, path


def csrf(html):
    m = re.search(r'name="_csrf" value="([^"]+)"', html)
    return m.group(1) if m else ''


def register(i):
    o = opener('198.51.100.%d' % (i + 1))
    reg = '/rejestracja?kod=' + urllib.parse.quote(CODE)
    status, html, _, _ = call(o, 'GET', reg)
    assert status == 200, 'rejestracja (formularz): %s' % status
    status, html, _, url = call(o, 'POST', '/rejestracja', {
        '_csrf': csrf(html), 'kod': CODE, 'company': 'Obciążenie %d sp. z o.o.' % i,
        'email': 'obciazenie%d-%d@example.com' % (i, int(time.time())), 'password': 'haslo-testu-obciazenia', 'terms': '1',
    })
    assert status == 200 and url.rstrip('/').endswith('/pulpit'), 'rejestracja %d: %s %s' % (i, status, url)
    status, html, _, _ = call(o, 'GET', '/zapytania/podglad')
    m = re.search(r'/w/([a-f0-9]{16})\.js\?pv=([0-9]+\.[a-f0-9]{32})', html)
    assert status == 200 and m, 'podgląd widżetu %d: %s' % (i, status)
    return o, (m.group(1), m.group(2))


def visitor(n, widget):
    widget, pv = widget
    o = opener('203.0.113.%d' % (n % 250 + 1))
    hdr = {'Origin': BASE, 'Content-Type': 'text/plain;charset=UTF-8'}
    results = []
    status, body, t, _ = call(o, 'POST', '/w/%s/start' % widget, json.dumps({'page': BASE + '/oferta', 'pv': pv}), hdr)
    results.append(('widżet: start', status, t))
    if status != 200:
        return results
    token = json.loads(body)['token']
    time.sleep(2.5)  # szybciej niż w 2 s formularz wygląda na wysłany przez automat
    status, body, t, _ = call(o, 'POST', '/w/%s/lead' % widget, json.dumps({
        'token': token, 'name': 'Odwiedzający %d' % n, 'email': 'odwiedzajacy%d@example.com' % n, 'message': 'Test obciążenia', 'consent': True, 'pv': pv,
    }), hdr)
    try:
        saved = status == 200 and json.loads(body).get('ok') is True
    except ValueError:
        saved = False
    results.append(('widżet: zapytanie', 200 if saved else 'HTTP %s: %s' % (status, body[:120]), t))
    return results


def user_pages(o):
    rows = []
    for p in PAGES:
        status, html, t, url = call(o, 'GET', p)
        # Przekierowanie na logowanie albo strona błędu też liczy się jako porażka.
        ok = status == 200 and '/logowanie' not in url and 'Coś poszło nie tak' not in html
        rows.append(('panel: ' + p, 200 if ok else 'HTTP %s %s' % (status, url), t))
    return rows


def main():
    accounts = [register(i) for i in range(USERS)]
    print('konta: %d, widżet: %s' % (len(accounts), accounts[0][1][0]))
    jobs = []
    start = time.monotonic()
    with ThreadPoolExecutor(max_workers=USERS + VISITORS) as pool:
        for o, _ in accounts:
            jobs.append(pool.submit(user_pages, o))
        for n in range(VISITORS):
            jobs.append(pool.submit(visitor, n, accounts[n % USERS][1]))
        rows = [r for j in jobs for r in j.result()]
    took = time.monotonic() - start
    bad = [r for r in rows if r[1] != 200]
    times = sorted(r[2] for r in rows)
    p = lambda q: times[min(len(times) - 1, int(q * len(times)))]
    print('zapytań: %d w %.1f s, czas odpowiedzi: mediana %.2f s, 95%% %.2f s, najdłużej %.2f s' % (len(rows), took, p(0.5), p(0.95), times[-1]))
    for name in sorted({r[0] for r in rows}):
        sub = [r for r in rows if r[0] == name]
        print('  %-28s %3d zapytań, nieudane: %d' % (name, len(sub), sum(1 for r in sub if r[1] != 200)))
    if bad:
        for r in bad[:20]:
            print('BŁĄD: %s -> %s' % (r[0], r[1]), file=sys.stderr)
        sys.exit(1)
    print('Test obciążenia OK')


if __name__ == '__main__':
    main()
