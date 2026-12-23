"""Non-destructive failure injection and live HTTP rejection checks."""
import http.client,json,sys,shutil,tempfile,subprocess
from pathlib import Path
from unittest.mock import patch
B=Path(__file__).resolve().parent
sys.path.insert(0,str(B))
import worker as w

passed=[]
def require(ok,name):
    if not ok:raise RuntimeError(name)
    passed.append(name)

def reject(name,code=400,body=None,headers=None,path='/v1/direction',method='POST'):
    conn=http.client.HTTPConnection(*w.ADDRESS,timeout=2)
    h={'Content-Type':'application/json','Authorization':w.secret()}
    h.update(headers or {})
    if h['Authorization'] is None:del h['Authorization']
    payload=body if isinstance(body,bytes) else json.dumps(body).encode()
    conn.request(method,path,None if method=='GET' else payload,h)
    r=conn.getresponse()
    result=r.read()
    require(r.status==code and json.loads(result)=={'error':'rejected'} and
            not r.getheader('Access-Control-Allow-Origin'),name)
    conn.close()

valid=dict(w.IDS,hours_sleep=6.99,stress_level=5,intensity='Medium')
for key in valid:
    reject('missing '+key,body={k:v for k,v in valid.items() if k!=key})
for k,values in dict(hours_sleep=[True,None,-1,24.01,'7',float('nan'),float('inf'),[]],
                     stress_level=[False,0,11,4.0,4.5,'4',None],
                     intensity=['medium','Fast',' High',None,1,{}],
                     schema=[True,1.0,2,'1'],model_id=['flags_context_rf','flags_rf_v2'],
                     policy=['experimental-heuristic-v0.3']).items():
    for j,v in enumerate(values):reject(f'invalid {k} #{j+1}',body={**valid,k:v})
for k in ['duration_minutes','avg_heart_rate','user_id','direction','model_path']:
    reject('extra '+k,body={**valid,k:1})
reject('bad json',body=b'{')
reject('duplicate field',body=b'{"schema":1,'+json.dumps(valid).encode()[1:])
reject('non object',body=[valid])
reject('oversize',413,b'x'*1025)
reject('bad content type',415,valid,{'Content-Type':'text/plain'})
reject('missing auth',401,valid,{'Authorization':None})
reject('wrong auth',401,valid,{'Authorization':'Bearer wrong'})
reject('health requires auth',401,headers={'Authorization':None},method='GET',path='/health')
reject('browser origin',400,valid,{'Origin':'http://127.0.0.1:8085'})
reject('wrong host',400,valid,{'Host':'example.invalid'})
reject('unknown path',404,valid,path='/v1/direction?extra=1')

# Start copies against a temporary mirror. The worker must exit before binding or key creation.
with tempfile.TemporaryDirectory(dir=B) as folder:
    root=Path(folder)
    dest=root/'ml/deployment/flags_rf_v1'
    dest.mkdir(parents=True)
    (dest/'.venv').mkdir()
    policy=Path('web/src/Services/HeuristicRulesV04.php')
    (root/policy).parent.mkdir(parents=True)
    shutil.copyfile(B.parents[2]/policy,root/policy)
    for name in ['manifest.json','requirements.txt','worker.py','h1_h7_flag_features.py','flags_rf.joblib']:
        shutil.copyfile(B/name,dest/name)
    for name,f in [('missing bundle','flags_rf.joblib'),('corrupt bundle','flags_rf.joblib'),
                   ('incompatible manifest','manifest.json'),('changed flags','h1_h7_flag_features.py'),
                   ('changed policy',root/policy),('changed requirements','requirements.txt')]:
        target=dest/f
        data=target.read_bytes()
        if name=='missing bundle':target.unlink()
        elif name=='incompatible manifest':target.write_bytes(data.replace(b'flags_rf_v1',b'flags_rf_v2'))
        else:target.write_bytes(data+b'!')
        run=subprocess.run([sys.executable,'-I','-B',str(dest/'worker.py')],capture_output=True,timeout=30)
        require(run.returncode!=0 and b'RF unavailable' in run.stderr and not run.stdout and
                not (dest/'.venv/worker.key').exists(),name)
        target.write_bytes(data)

with patch.object(w.platform,'python_version',return_value='0.0.0'):
    try:w.load()
    except ValueError as e:require(str(e)=='version','wrong runtime')
    else:raise RuntimeError('runtime accepted')
model=w.load()
manifest=json.loads((B/'manifest.json').read_text())
bundle=dict(features=w.FEATURES,policy_sha256=manifest['policy_sha256'],model=model,status='RESEARCH_ONLY_NOT_INTEGRATED')
for k,v in [('features',['intensity']),('policy_sha256','wrong'),('status','unknown')]:
    try:w.validate_bundle({**bundle,k:v},manifest)
    except ValueError:passed.append('bundle '+k)
    else:raise RuntimeError('bad metadata accepted')
with patch.object(model['classifier']['model'],'classes_',['Invalid']):
    try:w.validate_bundle(bundle,manifest)
    except ValueError:passed.append('wrong fitted classes')
    else:raise RuntimeError('bad classes accepted')
with patch.object(model,'predict',return_value=['Unknown']):
    try:w.predict(model,valid)
    except ValueError:passed.append('invalid model output')
    else:raise RuntimeError('bad direction accepted')
(B/'failure_checks.json').write_text(json.dumps({'passed':len(passed),'checks':passed},indent=2))
print('PASS',len(passed),'negative checks')
