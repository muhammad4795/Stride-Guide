"""Private direction classifier. No PHP execution, history, rules or fallback."""
import hashlib, hmac, io, json, math, os, platform, re, secrets, sys, types
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from importlib.metadata import version
from pathlib import Path

BASE = Path(__file__).resolve().parent
ADDRESS = ('127.0.0.1', 8765)
KEY = BASE / '.venv' / 'worker.key'
IDS = dict(schema=1, model_id='flags_rf_v1', policy='experimental-heuristic-v0.4')
FEATURES = ['hours_sleep', 'stress_level', 'intensity']
CLASSES = ['Increase', 'Maintain', 'Reduce']
os.environ.update(OPENBLAS_NUM_THREADS='1', OMP_NUM_THREADS='1')


def verified(path, digest):
    data = path.read_bytes()
    if hashlib.sha256(data).hexdigest() != digest:
        raise ValueError('integrity')
    return data


def secret():
    value = KEY.read_text(encoding='ascii').strip()
    if not re.fullmatch('[0-9a-f]{64}', value):
        raise ValueError('key')
    return 'Bearer ' + value


def validate_bundle(bundle, manifest):
    from sklearn.ensemble import RandomForestClassifier
    from sklearn.preprocessing import OneHotEncoder
    from h1_h7_flag_features import ExactPolicyFlags
    if (bundle['features'] != FEATURES or bundle['policy_sha256'] != manifest['policy_sha256']
            or bundle['status'] != 'RESEARCH_ONLY_NOT_INTEGRATED'):
        raise ValueError('bundle')
    pipeline = bundle['model']
    flags = pipeline['exact_flags']
    inner = pipeline['classifier']
    encoder = inner['preprocess'].named_transformers_['intensity']
    forest = inner['model']
    if not (isinstance(flags, ExactPolicyFlags) and not flags.include_context
            and list(flags.feature_names_in_) == FEATURES
            and isinstance(encoder, OneHotEncoder)
            and list(encoder.categories_[0]) == ['High','Low','Medium']
            and isinstance(forest, RandomForestClassifier)
            and list(forest.classes_) == CLASSES and forest.n_features_in_ == 6
            and len(forest.estimators_) == 200 and forest.max_depth == 6
            and forest.min_samples_leaf == 10 and forest.random_state == 42):
        raise ValueError('pipeline')
    return pipeline


def load():
    manifest = json.loads(verified(BASE/'manifest.json',
        'ef01001c4ecbb6217ea5d8068f199aaa6a45155f474bbf6d993094e80ebccbbe'))
    if (any(manifest[k] != v for k,v in IDS.items()) or manifest['features'] != FEATURES
            or manifest['classes'] != CLASSES or platform.python_version() != manifest['python']):
        raise ValueError('version')
    for line in verified(BASE/'requirements.txt',
            '1209e945a8a29bcaab11860fec7fb7097e555a90b04b56f39221cc7a944d7d36').decode().splitlines():
        name, expected = line.split('==')
        if version(name) != expected:
            raise ValueError('dependencies')
    verified(BASE.parents[2]/'web/src/Services/HeuristicRulesV04.php', manifest['policy_sha256'])
    blob = verified(BASE/'flags_rf.joblib', manifest['bundle_sha256'])
    source = verified(BASE/'h1_h7_flag_features.py', manifest['transformer_sha256'])
    # Execute only the pinned source bytes, never a cached or shadowing module.
    module = types.ModuleType('h1_h7_flag_features')
    sys.modules[module.__name__] = module
    exec(compile(source, 'h1_h7_flag_features.py', 'exec'), module.__dict__)
    import joblib
    model = validate_bundle(joblib.load(io.BytesIO(blob)), manifest)
    for sleep,stress,intensity,expected in [(6.99,5,'Medium','Reduce'),(7,5,'Medium','Maintain'),
                                          (7,3,'Low','Increase'),(7,8,'High','Reduce')]:
        if predict(model,dict(hours_sleep=sleep,stress_level=stress,intensity=intensity)) != expected:
            raise ValueError('startup prediction')
    return model


def predict(model, req):
    import pandas as pd
    row = pd.DataFrame([[req[k] for k in FEATURES]], columns=FEATURES)
    result = model.predict(row)
    if len(result) != 1 or result[0] not in CLASSES:
        raise ValueError('output')
    return str(result[0])


def unique(items):
    obj = dict(items)
    if len(items) != len(obj):
        raise ValueError('duplicate')
    return obj


def parse(raw):
    req = json.loads(raw.decode('utf-8'), object_pairs_hook=unique)
    if (type(req) is not dict or set(req) != set(IDS).union(FEATURES)
            or type(req['schema']) is not int or any(req[k] != v for k,v in IDS.items())):
        raise ValueError('contract')
    sleep, stress, intensity = (req[k] for k in FEATURES)
    if not (type(sleep) in (int,float) and 0 <= sleep <= 24 and math.isfinite(sleep)
            and type(stress) is int and 1 <= stress <= 10
            and intensity in ('Low','Medium','High')):
        raise ValueError('domain')
    return req


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'
    timeout = 2
    disable_nagle_algorithm = True

    def log_message(self, *args):
        pass

    def reply(self, status, body=None):
        data = json.dumps(body or {'error':'unavailable' if status>=500 else 'rejected'},
                          separators=(',',':')).encode()
        self.send_response_only(status)
        self.send_header('Content-Type','application/json')
        self.send_header('Cache-Control','no-store')
        self.send_header('Content-Length',str(len(data)))
        if status != 200 or self.close_connection:
            self.close_connection = True
            self.send_header('Connection','close')
        self.end_headers()
        self.wfile.write(data)

    def send_error(self, code, *args, **kwargs):
        self.reply(code)

    def dispatch(self):
        h = self.headers
        if (h.get_all('Host') != ['127.0.0.1:8765'] or 'Origin' in h or 'Sec-Fetch-Site' in h
                or 'Transfer-Encoding' in h or 'Content-Encoding' in h):
            return self.reply(400)
        if (len(h.get_all('Authorization',[])) != 1 or
                not hmac.compare_digest(h['Authorization'].encode(), self.server.token.encode())):
            return self.reply(401)
        if self.command == 'GET' and self.path == '/health':
            if 'Content-Length' in h and h.get_all('Content-Length') != ['0']:
                return self.reply(400)
            return self.reply(200,dict(IDS,status='ready'))
        if self.command != 'POST' or self.path != '/v1/direction':
            return self.reply(404)
        if len(h.get_all('Content-Type',[])) != 1 or h.get_content_type() != 'application/json':
            return self.reply(415)
        if len(h.get_all('Content-Length',[])) != 1 or not re.fullmatch('[0-9]{1,5}',h['Content-Length']):
            return self.reply(400)
        size = int(h['Content-Length'])
        if size > 1024:
            return self.reply(413)
        try:
            req = parse(self.rfile.read(size))
        except (ValueError, RecursionError, OverflowError):
            return self.reply(400)
        try:
            direction = predict(self.server.model,req)
        except Exception:
            return self.reply(503)
        self.reply(200,dict(IDS,direction=direction))

    do_GET = do_POST = dispatch


class Server(ThreadingHTTPServer):
    allow_reuse_address = False

    def handle_error(self, request, client_address):
        # Never log request data, even on disconnect or timeout.
        pass


def main():
    model = load()
    if not KEY.exists():
        with KEY.open('x',encoding='ascii') as file:
            file.write(secrets.token_hex(32))
    token = secret()
    with Server(ADDRESS,Handler) as server:
        server.model,server.token = model,token
        print('READY flags_rf_v1 at 127.0.0.1:8765 | Ctrl+C to stop',flush=True)
        server.serve_forever(poll_interval=0.2)


if __name__ == '__main__':
    try:
        main()
    except KeyboardInterrupt:
        print('Stopped')
    except Exception:
        sys.exit('RF unavailable. Check candidate files, environment, key and port.')

