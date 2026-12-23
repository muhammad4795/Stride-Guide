"""Offline tests: fake credentials/Polar responses only; no external requests."""
import http.client
import json
import threading
import unittest
from unittest.mock import patch
from urllib.parse import urlencode, urlsplit, parse_qs
import polar_local_test as app


class TestLocalPolar(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = app.HTTPServer(('127.0.0.1', 0), app.Handler)
        cls.thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        cls.thread.start()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown(); cls.server.server_close(); cls.thread.join()

    def request(self, method='GET', path='/', body=None, host='127.0.0.1:8086', origin=app.ORIGIN):
        connection = http.client.HTTPConnection('127.0.0.1', self.server.server_port)
        headers = {'Host': host}
        if getattr(self, 'cookie', None): headers['Cookie'] = self.cookie
        if method == 'POST':
            headers.update({'Origin': origin, 'Content-Type': 'application/x-www-form-urlencoded'})
            body = urlencode(body or {})
        connection.request(method, path, body, headers)
        response = connection.getresponse()
        status, headers, text = response.status, dict(response.getheaders()), response.read().decode()
        connection.close()
        return status, headers, text

    def setUp(self):
        app.SESSIONS.clear(); self.cookie = None
        status, headers, _ = self.request()
        self.assertEqual(status, 200)
        self.cookie = headers['Set-Cookie'].split(';')[0]
        self.session = next(iter(app.SESSIONS.values()))

    def post(self, path, **fields):
        return self.request('POST', path, {'csrf': self.session['csrf'], **fields})

    def connect(self):
        status, headers, text = self.post('/connect', client_id='fake-id', client_secret='fake-secret')
        self.assertEqual(status, 303)
        self.assertNotIn('fake-secret', str(headers) + text)
        return parse_qs(urlsplit(headers['Location']).query)['state'][0]

    def test_guards(self):
        self.assertEqual(self.request(host='evil.test')[0], 403)
        self.assertEqual(self.request('POST', '/connect', {'csrf': 'bad'})[0], 403)
        self.assertEqual(self.request('POST', '/clear', {'csrf': self.session['csrf']}, origin='https://evil.test')[0], 403)
        self.assertEqual(self.request(path='/.env')[0], 404)
        self.assertIn('no-store', self.request()[1]['Cache-Control'])
        self.assertEqual(self.request()[1]['Referrer-Policy'], 'same-origin')
        self.assertIn("form-action 'self' https://flow.polar.com;", self.request()[1]['Content-Security-Policy'])
        self.assertEqual(self.request(path='/polar/callback?code=fake')[1]['Referrer-Policy'], 'no-referrer')
        self.assertEqual(self.request('POST', '/clear', {'csrf': self.session['csrf']}, origin='null')[0], 403)

    def test_wrong_state_never_exchanges(self):
        self.connect()
        with patch.object(app, 'request_api') as remote:
            self.request(path='/polar/callback?state=bad&code=fake')
            remote.assert_not_called()
        self.assertNotIn('pending', self.session)

    def test_oauth_register_fetch_clear(self):
        state = self.connect()
        with patch.object(app, 'request_api', return_value=(200, {'access_token': 'fake-token', 'x_user_id': 123})) as remote:
            self.assertEqual(self.request(path='/polar/callback?' + urlencode({'state': state, 'code': 'fake-code'}))[0], 303)
            self.assertEqual(remote.call_count, 1)
            self.request(path='/polar/callback?' + urlencode({'state': state, 'code': 'fake-code'}))
            self.assertEqual(remote.call_count, 1)  # never replay a one-use code
        with patch.object(app, 'request_api', return_value=(200, {'polar-user-id': 123})):
            self.post('/register')
        self.assertTrue(self.session['registered'])
        with patch.object(app, 'request_api', return_value=(200, [{'duration': 'PT5M', 'heart_rate': {'average': 90}, 'route': 'PRIVATE'}])):
            self.post('/exercises')
        rendered = self.request()[2]
        self.assertIn('PT5M', rendered)
        for secret in ('fake-token', 'fake-secret', 'PRIVATE'):
            self.assertNotIn(secret, rendered)
        self.post('/clear')
        self.assertNotIn('token', self.session)

    def test_conflict_requires_verification(self):
        self.session.update(token='fake', uid='123')
        with patch.object(app, 'request_api', side_effect=[(409, None), (204, None)]): self.post('/register')
        self.assertFalse(self.session.get('registered', False))

    def test_remote_failure_and_empty(self):
        self.session.update(token='fake', uid='123', registered=True)
        with patch.object(app, 'request_api', return_value=(200, [])): self.post('/exercises')
        self.assertEqual(self.session['results'], [])
        with patch.object(app, 'request_api', return_value=(401, None)): self.post('/exercises')
        self.assertNotIn('results', self.session)
        self.assertIn('401', self.session['message'])


if __name__ == '__main__': unittest.main()
