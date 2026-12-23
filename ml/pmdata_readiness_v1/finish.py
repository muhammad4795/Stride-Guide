"""Recompute all summaries from saved predictions, no model fitting."""
from pathlib import Path
import pandas as pd,numpy as np,json,hashlib
B=Path(__file__).resolve().parent
O=B/'verified'
S=B.parents[1]/'docs/pmdata_hybrid_2026-12-15'
protocol=json.loads((O/'protocol.json').read_text())
assert all(hashlib.sha256((S/f).read_bytes()).hexdigest()==h for f,h in protocol['source_hashes'].items())
res=pd.read_csv(O/'predictions.csv')
fit=pd.read_csv(O/'fits.csv')
assert (O/'predictions.csv').read_bytes()==(B/'results/predictions.csv').read_bytes()
x=res[res.scenario=='primary']
for mode,q in x.groupby('mode'):
    p=q.pivot(index=['id','date'],columns='model',values='ae')
    assert p.shape==(186 if mode=='LOPO' else 32,12) and not p.isna().any().any()
    assert (q.fold==q.id).all() if mode=='LOPO' else (q.date>='2020-03-01').all()
    print(mode,p.groupby(level=0).mean()[['RF_history','RF_raw','Personal7','Previous']].round(3))
    for ref in ['RF_raw','Personal7','Previous']:
        diff=p.RF_history-p[ref]
        leave=[diff.drop(person,level=0).mean() for person in diff.index.levels[0]]
        print(ref,diff.mean(),min(leave),max(leave))
print(x[(x.id=='p01')&(x.date=='2019-11-26')][['model','prediction']])
print(x[x.model=='RF_history'].nlargest(3,'ae'))
print(json.loads((O/'protocol.json').read_text())['versions'])
