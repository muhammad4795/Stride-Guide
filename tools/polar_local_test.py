"""Isolated AccessLink smoke test. Loopback only; secrets/data kept in memory.
Run: python tools/polar_local_test.py
No project database, dotenv, web application or ML code is imported.
"""
import base64
import html
import json
import secrets
import time
import urllib.error
import urllib.parse
import urllib.request
from http.cookies import SimpleCookie
from http.server import BaseHTTPRequestHandler, HTTPServer

ORIGIN = 'http://127.0.0.1:8086'
CALLBACK = ORIGIN + '/polar/callback'
API = 'https://www.polaraccesslink.com'
SESSIONS = {}


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def request_api(url, method='GET', body=None, headers=None):
    """Fixed callers only; verify TLS, never redirect credentials or log bodies."""
    req = urllib.request.Request(url, data=body, method=method,
                                 headers={'Accept': 'application/json', **(headers or {})})
    try:
        with urllib.request.build_opener(NoRedirect).open(req, timeout=25) as response:
            raw = response.read(2_000_001)
            if len(raw) > 2_000_000:
                raise ValueError('Response too large')
            return response.status, json.loads(raw) if raw else None
    except urllib.error.HTTPError as error:
        return error.code, None


def summary(records):
    return [{key: row.get(key) for key in
             ('id', 'sport', 'detailed_sport_info', 'start_time', 'duration', 'heart_rate', 'distance')}
            for row in records if isinstance(row, dict)]


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass  # Callback URLs contain one-use codes: never log requests.

    def reply(self, status, body='', location=None):
        self.send_response(status)
        for key, value in {
            'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store',
            # no-referrer on a form page makes browser POST Origin null.
            # Keep callback codes private, but preserve form Origin on the home page.
            'Referrer-Policy': 'same-origin' if self.path == '/' else 'no-referrer',
            'X-Content-Type-Options': 'nosniff',
            'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; form-action 'self' https://flow.polar.com; frame-ancestors 'none'; base-uri 'none'",
        }.items():
            self.send_header(key, value)
        if getattr(self, 'new_cookie', None):
            self.send_header('Set-Cookie', f'polar_test={self.new_cookie}; HttpOnly; SameSite=Lax; Path=/; Max-Age=3600')
        if location:
            self.send_header('Location', location)
        self.end_headers()
        self.wfile.write(body.encode('utf-8'))

    def prepare(self):
        self.new_cookie = None
        if self.headers.get('Host') != '127.0.0.1:8086':
            self.reply(403, 'Use the exact loopback address.'); return False
        now = time.time()
        for sid in list(SESSIONS):
            if now - SESSIONS[sid]['created'] > 3600:
                del SESSIONS[sid]
        cookie = SimpleCookie()
        try:
            cookie.load(self.headers.get('Cookie', ''))
        except Exception:
            self.reply(400, 'Invalid cookie.'); return False
        sid = cookie.get('polar_test')
        sid = sid.value if sid else None
        if sid not in SESSIONS:
            if len(SESSIONS) >= 100:
                self.reply(503, 'Restart the test server.'); return False
            sid = secrets.token_urlsafe(32)
            SESSIONS[sid] = {'created': now, 'csrf': secrets.token_urlsafe(32)}
            self.new_cookie = sid
        self.session = SESSIONS[sid]
        return True

    def form(self, action, label, extra=''):
        return (f'<form method="post" action="{action}"><input type="hidden" name="csrf" '
                f'value="{self.session["csrf"]}">{extra}<button>{label}</button></form>')

    def do_GET(self):
        if not self.prepare(): return
        path = urllib.parse.urlsplit(self.path).path
        if path == '/polar/callback':
            query = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
            pending = self.session.pop('pending', None)
            state = query.get('state', [])
            if (not pending or len(state) != 1 or time.time() - pending['time'] > 600
                    or not secrets.compare_digest(state[0], pending['state'])):
                self.session['message'] = 'Authorisation state invalid or expired. Start again.'
            elif 'error' in query or len(query.get('code', [])) != 1:
                self.session['message'] = 'Polar authorisation was declined or incomplete. Start again.'
            else:
                try:
                    basic = base64.b64encode((pending['id'] + ':' + pending['secret']).encode()).decode()
                    code, result = request_api('https://polarremote.com/v2/oauth2/token', 'POST',
                        urllib.parse.urlencode({'grant_type': 'authorization_code',
                            'code': query['code'][0], 'redirect_uri': CALLBACK}).encode(),
                        {'Authorization': 'Basic ' + basic, 'Content-Type': 'application/x-www-form-urlencoded'})
                    if code != 200 or not isinstance(result, dict) or not result.get('access_token') or not str(result.get('x_user_id', '')).isdigit():
                        raise ValueError('Token exchange failed')
                    self.session['token'] = result['access_token']
                    self.session['uid'] = str(result['x_user_id'])
                    self.session['message'] = 'Authorisation succeeded. Next: register your account with this API client.'
                except Exception:
                    self.session['message'] = 'Token exchange failed. Do not reload the callback; start authorisation again. Check credentials, redirect URL and network/TLS.'
            self.reply(303, location='/'); return
        if path != '/':
            self.reply(404, 'Not found'); return
        e = html.escape
        body = '<h1>Polar connection test</h1><p>Private laptop test. No database writes or predictions.</p>'
        body += '<p>Register this exact redirect URL in Polar Admin:</p><pre>' + CALLBACK + '</pre>'
        body += '<p>Use this laptop browser throughout. Secrets and results stay in server memory for up to one hour; stopping the server clears them. No request logging.</p>'
        body += '<p><strong>' + e(self.session.get('message', 'Ready to connect.')) + '</strong></p>'
        if 'token' not in self.session:
            body += self.form('/connect', 'Connect with Polar',
                '<label>Client ID<input name="client_id" required maxlength="200" autocomplete="off"></label>'
                '<label>Client Secret<input name="client_secret" type="password" required maxlength="200" autocomplete="off"></label>'
                '<p>Your credentials go only to this local test and Polar. Enter your Polar login only on flow.polar.com.</p>')
        elif not self.session.get('registered'):
            body += '<p>This registers your Polar account with your API client, not with the project database.</p>'
            body += self.form('/register', 'Register my Polar account for this test')
        else:
            body += '<p>Now record and sync a NEW short activity. Earlier workouts may not be available: this endpoint covers uploads after API user registration within the last 30 days.</p>'
            body += self.form('/exercises', 'Check available workouts')
            if 'results' in self.session:
                body += '<pre>' + e(json.dumps(self.session['results'], indent=2)) + '</pre>'
        body += self.form('/clear', 'Forget local test session')
        body += '<p>Forgetting local data does not revoke Polar authorisation. Manage that separately in your Polar account if required.</p>'
        self.reply(200, '<!doctype html><meta charset="utf-8"><title>Polar local test</title><style>body{font:17px system-ui;max-width:760px;margin:40px auto;padding:20px;background:#f5f7fa;color:#162333}label{display:block;margin:18px 0}input{display:block;padding:10px;width:90%}button{padding:12px;margin:10px 0;cursor:pointer}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:white;padding:14px}</style>' + body)

    def do_POST(self):
        if not self.prepare(): return
        if self.headers.get('Origin') != ORIGIN:
            self.reply(403, 'Origin rejected'); return
        try:
            size = int(self.headers.get('Content-Length', '0'))
            if not 0 < size <= 4096 or self.headers.get('Content-Type', '').split(';')[0] != 'application/x-www-form-urlencoded':
                raise ValueError()
            data = urllib.parse.parse_qs(self.rfile.read(size).decode(), strict_parsing=True)
            if any(len(v) != 1 for v in data.values()): raise ValueError()
            data = {k: v[0] for k, v in data.items()}
        except Exception:
            self.reply(400, 'Invalid form'); return
        if not secrets.compare_digest(data.get('csrf', ''), self.session['csrf']):
            self.reply(403, 'Invalid form token'); return
        path = self.path
        try:
            if path == '/connect':
                cid, secret = data.get('client_id', '').strip(), data.get('client_secret', '').strip()
                if not cid or not secret or len(cid) > 200 or len(secret) > 200 or ':' in cid:
                    raise ValueError()
                csrf, created = self.session['csrf'], self.session['created']
                self.session.clear(); self.session.update(csrf=csrf, created=created)
                state = secrets.token_urlsafe(32)
                self.session['pending'] = {'id': cid, 'secret': secret, 'state': state, 'time': time.time()}
                url = 'https://flow.polar.com/oauth2/authorization?' + urllib.parse.urlencode({
                    'response_type': 'code', 'client_id': cid, 'redirect_uri': CALLBACK,
                    'scope': 'accesslink.read_all', 'state': state})
                self.reply(303, location=url); return
            elif path == '/clear':
                self.session.clear(); self.session.update(created=time.time(), csrf=secrets.token_urlsafe(32))
            elif path in ('/register', '/exercises') and 'token' in self.session:
                headers = {'Authorization': 'Bearer ' + self.session['token']}
                if path == '/register':
                    code, result = request_api(API + '/v3/users', 'POST',
                        ('<register><member-id>fyp-local-' + self.session['uid'] + '</member-id></register>').encode(),
                        {**headers, 'Content-Type': 'application/xml'})
                    if code == 409:
                        code, result = request_api(API + '/v3/users/' + self.session['uid'], headers=headers)
                    if code == 200 and isinstance(result, dict) and str(result.get('polar-user-id')) == self.session['uid']:
                        self.session['registered'] = True
                        self.session['message'] = 'API user registration confirmed. Record and sync a new activity, then check below.'
                    else:
                        self.session['message'] = f'Registration not confirmed (HTTP {code}). Check Polar consents; no exercise retrieval attempted.'
                elif self.session.get('registered'):
                    code, result = request_api(API + '/v3/exercises', headers=headers)
                    if code == 200 and isinstance(result, list):
                        self.session['results'] = summary(result)
                        self.session['message'] = f'API check succeeded: {len(result)} available workout(s).' if result else 'API check succeeded, but no workouts available yet. Sync a new activity after registration and try later.'
                    elif code == 204:
                        self.session['results'] = []
                        self.session['message'] = 'No workouts available yet. Sync a new activity after registration and try later.'
                    else:
                        self.session.pop('results', None)
                        self.session['message'] = f'Workout retrieval failed (HTTP {code}). 401: reconnect; 403: check consents; 429: wait before retrying.'
            else:
                self.reply(404, 'Not found'); return
        except Exception:
            self.session['message'] = 'Request could not complete. Check inputs/network/TLS and try again. No sensitive error details are displayed.'
        self.reply(303, location='/')


if __name__ == '__main__':
    print('Polar isolated test ready at ' + ORIGIN, flush=True)
    try:
        HTTPServer(('127.0.0.1', 8086), Handler).serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        SESSIONS.clear()
