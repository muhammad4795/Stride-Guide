"""Cold TCP connections to a warm local worker. No user data."""
import http.client,json,time,statistics
from pathlib import Path
B=Path(__file__).resolve().parent
headers={'Content-Type':'application/json','Authorization':'Bearer '+(B/'.venv/worker.key').read_text().strip()}
ids=dict(schema=1,model_id='flags_rf_v1',policy='experimental-heuristic-v0.4')
cases=[(6.99,5,'Medium','Reduce'),(7,3,'Low','Increase'),(7,7,'High','Maintain')]
connect=[];total=[]
for i in range(60):
    s,t,x,y=cases[i%3]
    req=json.dumps(dict(ids,hours_sleep=s,stress_level=t,intensity=x))
    c=http.client.HTTPConnection('127.0.0.1',8765,timeout=.25)
    start=time.perf_counter()
    c.connect()
    connect.append(1000*(time.perf_counter()-start))
    c.sock.settimeout(1)
    c.request('POST','/v1/direction',req,headers)
    result=c.getresponse()
    body=json.loads(result.read(1025))
    total.append(1000*(time.perf_counter()-start))
    c.close()
    if result.status!=200 or body!=dict(ids,direction=y):raise RuntimeError('Invalid prediction')
def stats(x):
    return dict(median_ms=statistics.median(x),p95_ms=statistics.quantiles(x,n=100)[94],max_ms=max(x))
report=dict(requests=len(total),connect=stats(connect),total=stats(total),
            connect_over_250=sum(t>250 for t in connect),total_over_1000=sum(t>1000 for t in total))
(B/'latency.json').write_text(json.dumps(report,indent=2))
print(report)
