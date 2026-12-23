from pathlib import Path
import pandas as pd,numpy as np,json,hashlib
B=Path(__file__).resolve().parent
O=B/'results'
conf=json.loads((O/'protocol.json').read_text())
assert all(hashlib.sha256((B.parents[1]/f).read_bytes()).hexdigest()==h for f,h in conf['hashes'].items())
p=pd.read_csv(O/'predictions.csv')
f=pd.read_csv(O/'fits.csv')
v=pd.read_csv(B.parent/'pmdata_readiness_v1/verified/predictions.csv')
idx=['mode','id','date']
for k,old in [('Weekly','Personal7'),('Previous','Previous'),('Direct_v1','RF_history')]:
    a=p[p.model==k].set_index(idx).sort_index()
    b=v[(v.scenario=='primary')&(v.model==old)].set_index(idx).sort_index()
    assert a.index.equals(b.index) and np.allclose(a.prediction,b.prediction,atol=1e-12,rtol=0)
assert np.allclose(p.prediction,p.baseline+p.correction) and np.allclose(p.error,p.correction-p.residual)
assert p.groupby(idx).size().eq(9).all() and len(p)==1962
def score(g):
    den=((g.actual-g.actual.mean())**2).sum()
    r=(g.residual**2).sum()
    by=g.groupby('id').ae.mean()
    return dict(n=len(g),people=len(by),mae=g.ae.mean(),rmse=np.sqrt((g.error**2).mean()),r2=1-(g.error**2).sum()/den if den else None,
        skill_vs_zero=1-(g.error**2).sum()/r if r else None,person_mae=by.mean(),person_sd=by.std(),bias=g.error.mean(),median=g.ae.median(),p90=g.ae.quantile(.9),worst=g.ae.max(),outside=int((~g.prediction.between(0,10)).sum()))
for file,fields in [('scores',['mode','model']),('participants',['mode','model','id']),('errors_by_score',['mode','model','actual'])]:
    rows=[dict(**dict(zip(fields,k)),**score(g)) for k,g in p.groupby(fields)]
    z=pd.DataFrame(rows)
    if file=='scores':
        z=z.merge(f.groupby(fields).train_mae.mean().reset_index())
        print(z.drop(columns=['people','n','median','outside','worst']).round(3).to_string(index=False))
    z.to_csv(O/(file+'.csv'),index=False)
rng=np.random.default_rng(42)
paired=[]
for mode,g in p.groupby('mode'):
    x=g.pivot(index=['id','date'],columns='model',values='ae')
    assert not x.isna().any().any()
    for ref in ['Weekly','Previous','Direct_v1','Direct_matched']:
        for m in conf['models']:
            if m==ref:continue
            diff=x[m]-x[ref]
            gr=diff.groupby(level=0).agg(['sum','size','mean'])
            draw=rng.integers(0,len(gr),(10000,len(gr)))
            vals=gr['sum'].values[draw].sum(axis=1)/gr['size'].values[draw].sum(axis=1)
            omit=(diff.sum()-gr['sum'])/(len(diff)-gr['size'])
            paired.append(dict(mode=mode,model=m,reference=ref,delta=diff.mean(),equal_person=gr['mean'].mean(),wins=(gr['mean']<0).sum(),ties=(gr['mean']==0).sum(),people=len(gr),omit_min=omit.min(),omit_max=omit.max(),low=np.quantile(vals,.025),high=np.quantile(vals,.975)))
z=pd.DataFrame(paired)
z.to_csv(O/'paired.csv',index=False)
print(z[z.model=='Residual_RF'].round(4).to_string(index=False))
x=p[p.model=='Residual_RF']
print(x.groupby('mode').apply(lambda g:g.nlargest(1,'ae'),include_groups=False).to_string())
print(x.iloc[0],p.prediction.min(),p.prediction.max())
print(pd.read_csv(O/'cohort.csv').iloc[0].tail(6))
