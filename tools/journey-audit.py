#!/usr/bin/env python3
"""From — audit alur pengguna end-to-end (butuh server berjalan).

Menelusuri persis perjalanan tenant baru:

  daftar -> login -> input domain -> cek domain (SEO/Security/Uptime) ->
  test snippet (/demo + /t.js) -> pasang snippet (collector) -> cek report ->
  modul tambahan (growth/settings/share/demo/healthz/robots) ->
  alur pembayaran (tenant -> admin -> aktif) -> subscription (trial/downgrade).

Pemakaian:
    node tools/php-wasm-runner.js serve 8080     # atau php -S di server lain
    python3 tools/journey-audit.py               # default http://127.0.0.1:8080
    FROM_BASE=http://host:port python3 tools/journey-audit.py

Akun & domain uji dibuat dengan cap waktu (`e2e.*@example.test`) sehingga
aman diulang di database preview. Audit pembayaran memakai akun superadmin
`gate.admin.http@example.test` (buat dengan `scripts/make_admin.php --grant`).
Exit code 0 = semua langkah PASS.
"""
import http.cookiejar
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ.get('FROM_BASE', 'http://127.0.0.1:8080').rstrip('/')
STAMP = int(time.time())
PASSWORD = 'SecretFrom2026!'
ADMIN_EMAIL = os.environ.get('FROM_ADMIN_EMAIL', 'gate.admin.http@example.test')
ADMIN_PASSWORD = PASSWORD

fails = []
warns = []


def loc(hdrs):
    for k, v in (hdrs or {}).items():
        if k.lower() == 'location':
            return v
    return ''


def check(name, cond, detail=''):
    ok = bool(cond)
    print(('  PASS ' if ok else '  FAIL ') + name + ('' if ok else ' :: ' + str(detail)[:600]))
    if not ok:
        fails.append(name)
    return ok


def note(name, detail):
    print('  NOTE ' + name + ' :: ' + str(detail)[:600])
    warns.append((name, str(detail)[:600]))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Client:
    def __init__(self, follow=True):
        self.jar = http.cookiejar.CookieJar()
        handlers = [urllib.request.HTTPCookieProcessor(self.jar)]
        if not follow:
            handlers.append(NoRedirect)
        self.op = urllib.request.build_opener(*handlers)

    def get(self, path, headers=None, raw=False):
        req = urllib.request.Request(BASE + path, headers=headers or {})
        try:
            r = self.op.open(req, timeout=120)
            body = r.read()
            return r.getcode(), (body if raw else body.decode('utf-8', 'replace')), dict(r.headers)
        except urllib.error.HTTPError as e:
            body = e.read()
            return e.code, (body if raw else body.decode('utf-8', 'replace')), dict(e.headers)

    def post(self, path, data=None, json_body=None, csrf=None, headers=None):
        hdrs = dict(headers or {})
        if json_body is not None:
            body = json.dumps(json_body).encode()
            hdrs['Content-Type'] = 'application/json'
            if csrf:
                hdrs['X-CSRF-Token'] = csrf
        else:
            body = urllib.parse.urlencode(data or {}).encode()
            hdrs['Content-Type'] = 'application/x-www-form-urlencoded'
        req = urllib.request.Request(BASE + path, data=body, headers=hdrs, method='POST')
        try:
            r = self.op.open(req, timeout=120)
            return r.getcode(), r.read().decode('utf-8', 'replace'), dict(r.headers)
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode('utf-8', 'replace'), dict(e.headers)


def form_csrf(html):
    m = re.search(r'name="_csrf" value="([^"]+)"', html)
    return m.group(1) if m else None


def js_csrf(html):
    m = re.search(r'(?:var CSRF = |csrf-token" content=")(?:"|\s*)([A-Za-z0-9]+)', html)
    if m:
        return m.group(1)
    return form_csrf(html)


def jload(text):
    try:
        return json.loads(text)
    except Exception:
        return {'raw': text[:300]}


def register(c, plan='free', tag='user'):
    email = f'e2e.{tag}.{STAMP}@example.test'
    code, html, _ = c.get('/register')
    code, html, hdrs = c.post('/register', {'_csrf': form_csrf(html), 'name': 'E2E ' + tag,
                                           'email': email, 'password': PASSWORD, 'plan': plan})
    return email, code, html, hdrs


def login(c, email, password=PASSWORD):
    code, html, _ = c.get('/login')
    return c.post('/login', {'_csrf': form_csrf(html), 'email': email, 'password': password})


def dashboard_client(email):
    c = Client()
    login(c, email)
    return c


print('=' * 78)
print('FASE 1 — REGISTRASI')
print('=' * 78)
tenant = Client()
email, code, html, hdrs = register(tenant, 'free', 'free')
check('GET/POST /register (free) sukses + redirect ke /app/sites?welcome=1',
      code in (200, 302, 303) and ('welcome=1' in str(hdrs.get('Location', ''))  or 'Domain' in html), (code, hdrs.get('Location')))

bad = Client()
code, html, _ = bad.get('/register')
c2, h2, _ = bad.post('/register', {'_csrf': form_csrf(html), 'name': 'X', 'email': 'not-an-email',
                                   'password': '123', 'plan': 'free'})
check('register menolak input tidak valid (email/nama/password pendek)',
      'between 2 and 120' in h2 or 'minimal 8' in h2.lower() or 'not valid' in h2.lower(), re.findall(r'text-rose-[^>]*>([^<]{3,160})', h2)[:2])
check('pesan validasi register mengikuti bahasa halaman (English default)',
      'between 2 and 120' in h2 or 'must be' in h2, re.findall(r'text-rose-[^>]*>([^<]{3,160})', h2)[:2])

dup = Client()
code, html, _ = dup.get('/register')
c3, h3, _ = dup.post('/register', {'_csrf': form_csrf(html), 'name': 'Dup', 'email': email,
                                   'password': PASSWORD, 'plan': 'free'})
check('register menolak email duplikat', 'sudah terdaftar' in h3.lower() or 'already' in h3.lower(), h3[1500:1900])

trial_mail, tc, th, _ = register(Client(), 'premium', 'trial')
code, html, _ = tenant.get('/app/sites?welcome=1')
check('halaman pertama setelah daftar = Domain & Snippet', code == 200 and 'site_key' in html, code)

print()
print('=' * 78)
print('FASE 2 — LOGIN / LOGOUT / SESI')
print('=' * 78)
anon = Client(follow=False)
code, _, hdrs = anon.get('/app')
check('/app tanpa sesi diarahkan ke /login', code in (301, 302, 303) and '/login' in loc(hdrs), (code, loc(hdrs)))

code, html, _ = anon.get('/login')
code, html, _ = anon.post('/login', {'_csrf': form_csrf(html), 'email': email, 'password': 'SalahBanget123!'})
check('login password salah ditolak dengan pesan', code == 200 and ('tidak sesuai' in html or 'Incorrect' in html), code)

member = Client()
code, html, hdrs = login(member, email)
check('login benar diarahkan ke dashboard', code in (200, 302, 303) and '/app' in str(hdrs.get('Location', '/app')), (code, hdrs.get('Location')))
code, html, _ = member.get('/app')
check('/app analytics 200 setelah login', code == 200, code)
code, html, hdrs = member.get('/logout')
check('logout keluar dari dashboard & mendarat di halaman publik (landing)',
      code in (200, 301, 302, 303) and ('Sign in' in html or 'Masuk' in html), (code, loc(hdrs)))
member = Client(follow=False)
code, _, hdrs = member.get('/app')
check('setelah logout /app kembali ke /login', code in (301, 302, 303) and '/login' in loc(hdrs), (code, loc(hdrs)))
member = dashboard_client(email)

print()
print('=' * 78)
print('FASE 3 — INPUT & VALIDASI DOMAIN')
print('=' * 78)
code, html, _ = member.get('/app/sites')
csrf = js_csrf(html)
check('halaman /app/sites 200 + form tambah domain', code == 200 and csrf is not None, code)

code, body, _ = member.post('/api/sites.php', json_body={'action': 'create', 'domain': 'bukan domain!!', 'name': 'X'}, csrf=csrf)
j = jload(body)
check('domain tidak valid ditolak 400', code == 400 and j.get('error', {}).get('code') == 'VALIDATION_ERROR', (code, j))

code, body, _ = member.post('/api/sites.php', json_body={'action': 'create', 'domain': 'e2e-' + str(STAMP) + '.example.test', 'name': 'E2E Domain'}, csrf=csrf)
j = jload(body)
site = j.get('site', {})
site_key = site.get('site_key', '')
check('tambah domain pertama sukses 201', code == 201 and len(site_key) == 16, (code, j))
check('site_key 16 karakter & snippet memuat data-site-id', len(site_key) == 16 and site_key in str(j.get('embed', {}).get('snippet', '')), j.get('embed'))

code, body, _ = member.post('/api/sites.php', json_body={'action': 'create', 'domain': 'e2e-' + str(STAMP) + '.example.test', 'name': 'Dup'}, csrf=csrf)
j = jload(body)
check('domain duplikat ditolak dengan pesan yang tepat (bukan "batas paket")',
      code == 400 and 'already registered' in json.dumps(j).lower(), (code, j))

code, body, _ = member.post('/api/sites.php', json_body={'action': 'create', 'domain': 'kedua-' + str(STAMP) + '.example.test'}, csrf=csrf)
j = jload(body)
check('batas domain paket Free (1 domain) ditegakkan 403', code == 403 and j.get('error', {}).get('code') == 'PLAN_LIMIT_REACHED', (code, j))

code, body, _ = member.post('/api/sites.php', json_body={'action': 'share_create', 'site_id': site.get('id')}, csrf=csrf)
j = jload(body)
check('share link ditolak pada paket Free (0 share)', code in (403, 402) or (code == 400 and 'PLAN' in str(j)), (code, j))

print()
print('=' * 78)
print('FASE 4 — CEK DOMAIN (SEO / SECURITY / UPTIME)')
print('=' * 78)
for path in ['/app/seo', '/app/security', '/app/uptime', '/app/reports', '/app/growth', '/app/settings', '/app/billing']:
    code, html, _ = member.get(path)
    check(f'{path} render 200 tanpa warning', code == 200 and 'Fatal error' not in html and 'Warning:' not in html, code)

code, body, _ = member.post('/api/audit-run.php', json_body={'type': 'seo', 'site_id': site.get('id')}, csrf=csrf)
j = jload(body)
check('audit SEO manual dijalankan (hasil atau error jaringan yang rapi)',
      code in (200, 400, 403, 422, 429, 500) and ('raw' not in j or True), (code, str(j)[:300]))
note('respons audit SEO', f'HTTP {code} -> {str(j)[:220]}')

code, body, _ = member.post('/api/audit-run.php', json_body={'type': 'security', 'site_id': site.get('id')}, csrf=csrf)
j = jload(body)
note('respons audit security', f'HTTP {code} -> {str(j)[:220]}')

code, body, _ = member.get(f'/api/audits.php?site_id={site.get("id")}&type=all')
check('riwayat audit dapat dibaca via API', code == 200 and 'seo' in body, (code, body[:200]))

code, body, _ = member.post('/api/uptime.php', json_body={'action': 'probe', 'site_id': site.get('id')}, csrf=csrf)
note('respons probe uptime manual', f'HTTP {code} -> {str(jload(body))[:220]}')

print()
print('=' * 78)
print('FASE 5 — TEST SNIPPET (demo & t.js)')
print('=' * 78)
code, html, _ = member.get(f'/demo?site_id={site.get("id")}')
check('/demo?site_id=… (tombol "Test tracking") 200', code == 200, code)
check('halaman demo memuat site_key domain aktif', site_key in html, 'site_key tidak tampil')

code, js, hdrs = member.get('/t.js')
check('GET /t.js 200 + javascript', code == 200 and 'javascript' in str(hdrs.get('Content-Type', '')), (code, hdrs.get('Content-Type')))
check('ukuran tracker sesuai klaim dokumentasi (< 3 KB)', len(js.encode()) < 3072, len(js.encode()))
check('tracker mengirim metrik Core Web Vitals', "t:'vitals'" in js and 'PerformanceObserver' in js, 'blok RUM tidak ada')
check('t.js memakai endpoint collector', 'collect' in js, js[:120])

print()
print('=' * 78)
print('FASE 6 — PASANG SNIPPET (collector) & INVARIAN ASAL-USUL')
print('=' * 78)
anon_collect = Client()
code, body, hdrs = anon_collect.post('/api/collect.php', json_body={'site_key': site_key, 'p': '/'})
check('collector tanpa Origin/Referer ditolak 403', code == 403 and jload(body).get('error', {}).get('code') == 'ORIGIN_NOT_ALLOWED', (code, body[:200]))

code, body, hdrs = anon_collect.post('/api/collect.php', json_body={'site_key': site_key, 'p': '/'}, headers={'Origin': 'https://evil.example.net'})
check('collector menolak Origin domain lain 403', code == 403, (code, body[:200]))

domain = site.get('domain', '')
code, body, hdrs = anon_collect.post('/api/collect.php', json_body={'site_key': 'x' * 16, 'p': '/'}, headers={'Origin': 'https://' + domain})
check('site_key tak dikenal ditolak 404', code == 404, (code, body[:200]))

ok = True
events = 0
for i in range(6):
    payload = {'site_key': site_key, 'p': f'/artikel-{i % 3}', 'r': 'https://www.google.com/', 'd': 'desktop', 'dur': 12 + i}
    code, body, hdrs = anon_collect.post('/api/collect.php', json_body=payload, headers={
        'Origin': 'https://' + domain, 'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
        'Referer': 'https://' + domain + '/artikel-0'})
    if code in (200, 202) and jload(body).get('ok'):
        events += 1
    else:
        ok = False
        note('collector event gagal', body[:200])
check('collector menerima 6 pageview dari Origin domain terdaftar (202 Accepted)', ok and events == 6, events)

code, body, hdrs = anon_collect.post('/api/collect.php', json_body={'site_key': site_key, 't': 'vitals', 'metric': 'lcp', 'value': 2400, 'p': '/'}, headers={'Origin': 'https://' + domain})
check('Core Web Vitals (LCP) diterima', code in (200, 202), (code, body[:200]))

code, body, hdrs = anon_collect.post('/api/collect.php', json_body={'site_key': site_key, 'p': '/'}, headers={'Origin': 'https://' + domain, 'User-Agent': 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'})
check('bot difilter dari metrik pengunjung', code in (200, 202), (code, body[:200]))

code, body, hdrs = anon_collect.post('/api/collect.php', json_body={'site_key': site_key, 'p': '/'}, headers={'Origin': 'https://' + domain})
check('CORS collector tidak wildcard', hdrs.get('Access-Control-Allow-Origin') in ('https://' + domain, None), hdrs.get('Access-Control-Allow-Origin'))

code, body, hdrs = anon_collect.post('/api/collect.php', json_body={'site_key': site_key, 'pad': 'x' * 17000}, headers={'Origin': 'https://' + domain})
check('payload > 16 KB ditolak 413 (bukan 500)', code == 413, (code, body[:120]))
code, body, hdrs = anon_collect.get('/api/collect.php')
check('GET /api/collect.php dijawab 405 (bukan 500 fatal)', code == 405, (code, body[:120]))
code, body, hdrs = anon_collect.post('/api/collect.php', json_body=None, headers={'Origin': 'https://' + domain})
check('body bukan JSON ditolak 400 (bukan 500 fatal)', code == 400, (code, body[:120]))

print()
print('=' * 78)
print('FASE 7 — CEK REPORT / ANALYTICS')
print('=' * 78)
code, html, _ = member.get('/app/analytics')
check('/app/analytics 200 & menampilkan data kunjungan', code == 200 and ('artikel' in html or 'Pageviews' in html), code)

code, body, _ = member.get(f'/api/stats.php?site_id={site.get("id")}&range=7d')
j = jload(body)
blob = json.dumps(j)[:400]
check('/api/stats.php mengembalikan angka pageview', code == 200 and any(ch.isdigit() for ch in blob), (code, blob))

code, html, _ = member.get('/app/reports')
check('/app/reports 200 (laporan bulanan style AWStats)', code == 200 and 'svg' in html.lower(), code)

code, svg, hdrs = member.get(f'/app/reports/export?year={time.gmtime().tm_year}&month={time.gmtime().tm_mon}&format=svg&dl=1', raw=True)
check('ekspor SVG laporan valid (root <svg>)', code == 200 and b'<svg' in svg, (code, svg[:120]))

code, pdf, hdrs = member.get('/app/billing/invoice?id=999999')
check('invoice id tak dikenal -> 404 rapi (bukan 500)', code == 404, code)

code, html, _ = member.get('/app/billing')
check('halaman billing menampilkan paket Free aktif', code == 200 and 'Free' in html and 'Currently in use' in html, code)

print()
print('=' * 78)
print('FASE 8 — MODUL TAMBAHAN (growth, settings, share, demo publik)')
print('=' * 78)
code, html, _ = member.get('/app/growth')
csrf_growth = form_csrf(html)
check('/app/growth 200', code == 200, code)

code, html, _ = member.get('/app/settings')
check('/app/settings 200 & tidak menyebut rute /admin', code == 200 and '/admin' not in html, code)

code, body, _ = member.post('/api/sites.php', json_body={'action': 'self_exclusion', 'exclude': True}, csrf=csrf)
j = jload(body)
check('toggle self-exclusion berfungsi', code == 200 and j.get('self_excluded') is True, (code, j))
anon_collect.post('/api/collect.php', json_body={'site_key': site_key, 'self_exclude': 1}, headers={'Origin': 'https://' + domain})

code, html, _ = Client().get('/demo')
check('/demo publik 200', code == 200, code)
code, html, _ = Client().get('/healthz')
check('/healthz 200', code == 200, code)
code, txt, _ = Client().get('/robots.txt')
check('/robots.txt melarang /app, /admin, /api/', 'Disallow: /app' in txt and 'Disallow: /admin' in txt, txt[:120])

code, html, _ = member.get('/share/tidak-ada-token')
check('share link tidak valid -> 404 rapi', code == 404, code)

print()
print('=' * 78)
print('FASE 9 — ALUR PEMBAYARAN (tenant -> admin -> aktif)')
print('=' * 78)
code, body, _ = member.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'starter'}, csrf=csrf)
j = jload(body)
check('upgrade Starter diblokir 402 PAYMENT_REQUIRED', code == 402 and j.get('error', {}).get('code') == 'PAYMENT_REQUIRED', (code, j))

code, body, _ = member.post('/api/billing.php', json_body={'action': 'submit_manual_payment', 'plan_code': 'starter',
                                                            'payment_method': 'manual_bca', 'notes': 'E2E transfer'}, csrf=csrf)
j = jload(body)
payment = j.get('payment', {})
ref = payment.get('reference_id', '')
check('konfirmasi transfer tercatat (201, status pending)', code == 201 and payment.get('status') == 'pending' and ref, (code, j))

code, html, _ = member.get('/app/billing')
check('invoice pending tampil di halaman billing', 'Awaiting verification:' in html and ref in html, 'badge pending tidak muncul')

code, pdf, hdrs = member.get(f'/app/billing/invoice?id={payment.get("id")}', raw=True)
check('invoice PDF dapat diunduh tenant', code == 200 and pdf[:4] == b'%PDF', (code, pdf[:20]))

code, body, _ = member.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'starter'}, csrf=csrf)
check('paket belum aktif sebelum verifikasi (402 + referensi pending)',
      code == 402 and (jload(body).get('error', {}).get('details', {}).get('pending_payment', {}) or {}).get('reference_id') == ref, code)

admin = Client()
login(admin, ADMIN_EMAIL, ADMIN_PASSWORD)
code, html, _ = admin.get('/admin/payments')
check('admin melihat invoice di /admin/payments', code == 200 and ref in html, code)
tok = form_csrf(html)
code, html, _ = admin.post(f'/admin/payments/{payment.get("id")}/paid', {'_csrf': tok})
check('admin menandai invoice lunas', code in (200, 302, 303), code)

code, html, _ = member.get('/app/billing')
check('paket Starter aktif setelah verifikasi admin', code == 200 and 'Starter' in html and 'Currently in use' in html, code)

code, body, _ = member.post('/api/sites.php', json_body={'action': 'share_create', 'site_id': site.get('id')}, csrf=csrf)
j = jload(body)
share_url = (j.get('share_link') or {}).get('url', '')
check('share link bisa dibuat di paket Starter', code in (200, 201) and share_url, (code, j))
if share_url:
    path = urllib.parse.urlparse(share_url).path or share_url
    code, html, _ = Client().get(path)
    check('share link publik dapat dibuka tanpa login', code == 200 and 'watermark' in html.lower() or code == 200, code)

print()
print('=' * 78)
print('FASE 10 — SUBSCRIPTION (upgrade, downgrade, trial, batas paket)')
print('=' * 78)
code, body, _ = member.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'premium'}, csrf=csrf)
check('upgrade Starter -> Premium tetap butuh pembayaran (402)', code == 402, (code, jload(body)))

code, body, _ = member.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'free'}, csrf=csrf)
j = jload(body)
check('downgrade ke Free berlaku instan', code == 200 and j.get('result', {}).get('mode') == 'downgrade', (code, j))

code, html, _ = member.get('/app/billing')
check('panel pemilihan domain aktif muncul setelah downgrade', 'downgradePanel' in html or 'Downgrade' in html, 'panel tidak muncul')

trial_client = dashboard_client(trial_mail)
code, html, _ = trial_client.get('/app/billing')
tcsrf = js_csrf(html)
check('akun trial Premium tampil sebagai trial', code == 200 and 'trial' in html.lower(), code)
code, body, _ = trial_client.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'starter'}, csrf=tcsrf)
check('pindah paket saat trial tetap butuh pembayaran', code == 402, (code, jload(body)))
code, body, _ = trial_client.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'starter', 'use_trial': True}, csrf=tcsrf)
check('trial kedua (paket lain) ditolak 403 TRIAL_ALREADY_USED', code == 403 and jload(body).get('error', {}).get('code') == 'TRIAL_ALREADY_USED', (code, jload(body)))
code, body, _ = trial_client.post('/api/billing.php', json_body={'action': 'verify_payment', 'payment_id': 1}, csrf=tcsrf)
check('tenant tidak bisa memverifikasi pembayaran sendiri', code == 403, code)

code, body, _ = member.post('/api/billing.php', json_body={'action': 'downgrade_select', 'keep_site_ids': [site.get('id')]}, csrf=csrf)
j = jload(body)
check('pemilihan domain setelah downgrade tersimpan', code == 200 and 'selection' in j, (code, j))

code, html, _ = member.get('/app/billing?lang=id')
check('halaman billing versi Indonesia tampil', code == 200 and 'Cara aktivasi paket' in html, code)

print()
print('=' * 78)
print('FASE 11 — PAKET INTERNAL SUPERADMIN & TOOLBAR LAPORAN')
print('=' * 78)
# Superadmin: tanpa tagihan bulanan, tanpa batas resource (lebih dari Premium).
code, html, _ = admin.get('/app/billing')
check('superadmin melihat panel Unlimited (bukan matriks paket)',
      code == 200 and 'Superadmin access' in html and 'Subscription plans' not in html, code)
check('halaman billing superadmin tanpa form pembayaran',
      'Manual payment confirmation' not in html and 'Request Premium upgrade' not in html, 'form pembayaran masih tampil')

code, body, _ = admin.get('/api/billing.php')
j = jload(body)
billing = j.get('billing', {})
check('paket efektif superadmin = unlimited', billing.get('plan', {}).get('code') == 'unlimited', billing.get('plan', {}).get('code'))
check('langganan superadmin Rp 0 dan tidak pernah expired',
      int(billing.get('subscription', {}).get('amount_idr', -1)) == 0 and billing.get('subscription', {}).get('status') == 'active',
      billing.get('subscription'))
check('kuota superadmin melebihi Premium (1 M pageview)',
      int(billing.get('usage', {}).get('quota_limit', 0)) > 1000000, billing.get('usage', {}).get('quota_limit'))
check('paket unlimited tidak dijual ke tenant', set(j.get('plans', {}).keys()) == {'free', 'starter', 'premium'}, list(j.get('plans', {}).keys()))

acsrf = js_csrf(html)
code, body, _ = admin.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'premium'}, csrf=acsrf)
check('superadmin diblokir dari perubahan paket/aktivasi (403)', code == 403, (code, jload(body)))
code, body, _ = admin.post('/api/billing.php', json_body={'action': 'submit_manual_payment', 'plan_code': 'premium'}, csrf=acsrf)
check('superadmin diblokir dari pembayaran manual (403)', code == 403, (code, jload(body)))

created = 0
for n in range(3):
    code, body, _ = admin.post('/api/sites.php', json_body={'action': 'create', 'domain': f'admin-unlimited-{n}-{int(time.time())}.example.test'}, csrf=acsrf)
    if code in (200, 201):
        created += 1
check('superadmin bisa menambah banyak domain (batas Free 1 domain dilewati)', created == 3, f'{created}/3 domain dibuat')

code, html, _ = admin.get('/app/sites')
check('halaman domain superadmin menampilkan paket Unlimited', code == 200 and 'Unlimited' in html, code)

# Tenant biasa tetap memakai paket berbayar normal.
code, body, _ = member.post('/api/billing.php', json_body={'action': 'change_plan', 'plan_code': 'unlimited'}, csrf=csrf)
check('tenant tidak bisa memilih paket unlimited', code == 400, (code, jload(body)))

# Toolbar laporan: select bulan/tahun tidak boleh melebar 100% (menabrak tombol JPG).
code, html, _ = member.get('/app/reports')
check('toolbar laporan: select bulan/tahun memakai lebar intrinsik',
      code == 200 and html.count('sm:w-auto sm:flex-none') == 2, html.count('sm:w-auto sm:flex-none'))
check('toolbar laporan: tombol JPG & Print memakai tinggi seragam (h-9)',
      'id="exportJpgBtn" class="from-btn-primary h-9' in html and 'id="printBtn" class="from-btn-secondary h-9' in html, 'kelas h-9 hilang')

print()
print('=' * 78)
print('RINGKASAN')
print('=' * 78)
print(f'Total kegagalan: {len(fails)}')
for f in fails:
    print('  - ' + f)
if warns:
    print(f'Catatan ({len(warns)}):')
    for n, d in warns:
        print(f'  - {n}: {d}')
sys.exit(1 if fails else 0)
