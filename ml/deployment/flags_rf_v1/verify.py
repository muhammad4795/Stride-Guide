"""Run against the local worker. Default is a short exhibition smoke check."""
import csv,hashlib,http.client,json,statistics,sys,time
from pathlib import Path
BASE=Path(__file__).resolve().parent
SOURCE=BASE.parents[1]/'results/h1_h7_flags_v1'
IDS={'schema':1,'model_id':'flags_rf_v1','policy':'experimental-heuristic-v0.4'}
def check(ok):
    if not ok:
        raise RuntimeError('Unexpected response or fixture')
def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()
def call(conn,body=None):
    raw=None if body is None else json.dumps(body).encode()
    start=time.perf_counter()
    conn.request('GET' if raw is None else 'POST','/health' if raw is None else '/v1/direction',
                 raw,headers={'Authorization':token,'Content-Type':'application/json'})
    resp=conn.getresponse()
    data=resp.read(1025)
    elapsed=(time.perf_counter()-start)*1000
    check(resp.status==200 and len(data)<=1024 and resp.getheader('Cache-Control')=='no-store')
    return json.loads(data),elapsed

def verify(full):
    global token
    token='Bearer '+(BASE/'.venv/worker.key').read_text().strip()
    conn=http.client.HTTPConnection('127.0.0.1',8765,timeout=1)
    check(call(conn)[0]==dict(IDS,status='ready'))
    for s,t,i,y in [(6.99,5,'Medium','Reduce'),(7.0,5,'Medium','Maintain'),(7,3,'Low','Increase'),
                    (7,4,'Low','Maintain'),(7,7,'High','Maintain'),(7,8,'High','Reduce')]:
        check(call(conn,dict(IDS,hours_sleep=s,stress_level=t,intensity=i))[0]==dict(IDS,direction=y))
    print('PASS health and six smoke checks',flush=True)
    if not full:
        conn.close()
        return
    hashes=json.loads((SOURCE/'output_hashes.json').read_text(encoding='utf-8-sig'))
    report={'contract':IDS,'worker':sha(BASE/'worker.py'),'model':sha(BASE/'flags_rf.joblib'),'suites':{}}
    check(report['model']==hashes['flags_rf.joblib'])
    for name,n in [('all_18_states',18),('previous_boundary_predictions',810),
                   ('extended_boundary_predictions',2700),('test_predictions',13236)]:
        f=SOURCE/(name+'.csv')
        check(sha(f)==hashes[f.name])
        times=[];wrong=0;reverse=0;states=set()
        with f.open(encoding='utf-8-sig',newline='') as stream:
            for r in csv.DictReader(stream):
                s,t,i=float(r['hours_sleep']),int(r['stress_level']),r['intensity']
                states.add((s,t,i))
                out,ms=call(conn,dict(IDS,hours_sleep=s,stress_level=t,intensity=i))
                times.append(ms)
                wrong+=out!=dict(IDS,direction=r['target'])
                reverse+=out.get('direction')=='Increase' and r['target']=='Reduce'
                if len(times)%3000==0:print(name,len(times),flush=True)
        check(len(times)==n and not wrong)
        if n==2700:
            check(all((s,t,i) in states for s in [6.99,7.] for t in [3,4,7,8] for i in ['Low','Medium','High']))
        if n==18:check(len(states)==18)
        report['suites'][name]=dict(rows=n,mismatches=wrong,increase_instead_of_reduce=reverse,
             median_ms=statistics.median(times),p95_ms=statistics.quantiles(times,n=100)[94] if n>=100 else None,max_ms=max(times),
             fixture_sha256=hashes[f.name])
        print('PASS',name,n,flush=True)
    conn.close()
    check(all(sha(SOURCE/k)==v for k,v in hashes.items()))
    report['verified_research_files']=len(hashes)
    (BASE/'verification.json').write_text(json.dumps(report,indent=2))
if __name__=='__main__':
    try:verify('--full' in sys.argv)
    except Exception as exc:sys.exit('Verification failed: '+type(exc).__name__+'. Check worker, environment and fixtures.')

