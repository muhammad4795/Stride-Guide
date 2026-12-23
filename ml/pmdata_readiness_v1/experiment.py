"""Offline PMData readiness study. Run from any directory in this checkout."""
import os,sys,json,hashlib,ast,platform
from pathlib import Path
os.environ['OPENBLAS_NUM_THREADS']='1'
os.environ['OMP_NUM_THREADS']='1'
B=Path(__file__).resolve().parent
ROOT=B.parents[1]
sys.path.insert(0,str(ROOT/'tmp/h1_h7_research_deps'))
import numpy as np,pandas as pd,sklearn,scipy
from sklearn.ensemble import RandomForestRegressor
from sklearn.linear_model import Ridge
from sklearn.impute import SimpleImputer
from sklearn.preprocessing import StandardScaler
from sklearn.pipeline import make_pipeline
from sklearn.tree import DecisionTreeRegressor
S=ROOT/'docs/pmdata_hybrid_2026-12-15'
O=B/'verified'
O.mkdir(exist_ok=True)
assert not any(O.iterdir()), 'Use a fresh results directory'
def sha(f):return hashlib.sha256(f.read_bytes()).hexdigest()
def write(name,data):(O/name).write_text(json.dumps(data,indent=2))
def hashes():return {p.relative_to(S).as_posix():sha(p) for p in S.rglob('*') if p.is_file()}
before=hashes()
assert all(before['source/'+f]==h for f,h in json.loads((S/'source_hashes.json').read_text()).items())
raw='minutes rpe sleep stress prior_fatigue previous'.split()
runs='days_since logged_run_count logged_minutes'.split()
full=raw+'sleep_delta stress_delta readiness_mean history mean_run_rpe'.split()+runs
features={'Median':[],'Previous':['previous'],'Personal7':['readiness_mean'],'Ridge':full,'Tree':full,
          'RF_raw':raw,'RF_history':full,'RF_no_current':[c for c in full if c!='previous'],
          'RF_no_readiness':[c for c in full if c not in ('previous','readiness_mean')],
          'RF_practical':['minutes','sleep']+runs,'RF_minimal':['minutes','sleep','previous']+runs,
          'Ridge_readiness':['previous','readiness_mean']}
rf=dict(n_estimators=150,max_depth=4,min_samples_leaf=5,max_features=1.0,random_state=42,n_jobs=1)
tree=dict(max_depth=3,min_samples_leaf=5,random_state=42)
write('protocol.json',dict(features=features,rf=rf,tree=tree,ridge_alpha=10,preprocessing='training median + missing indicators then standardize',tuning='none',versions=[platform.python_version(),pd.__version__,np.__version__,sklearn.__version__,scipy.__version__],source_hashes=before,script=sha(Path(__file__))))
d=pd.read_csv(S/'join_audit.csv')
d=d[d.pure&d.single&d.paired&d.pre_noon].copy()
assert len(d)==229
one=pd.Timedelta(days=1)
for person,g in d.groupby('id'):
    folder=S/'source'/person/'pmsys'
    w=pd.read_csv(folder/'wellness.csv')
    s=pd.read_csv(folder/'srpe.csv')
    for a,c in [(w,'effective_time_frame'),(s,'end_date_time')]:
        a['t']=pd.to_datetime(a[c],utc=True,format='mixed')
        a.sort_values('t',inplace=True)
        a['day']=a.t.dt.normalize()
    w1=w.drop_duplicates('day',keep='last')
    w1=w1[w1.stress.between(1,5)&w1.fatigue.between(1,5)&w1.sleep_duration_h.between(1,24)&w1.readiness.between(0,10)]
    rr=s[s.activity_names.map(lambda v:set(ast.literal_eval(v.strip()))-{'individual','team'}=={'running'})&s.duration_min.gt(0)&s.perceived_exertion.between(1,10)]
    for i,row in g.iterrows():
        t=pd.Timestamp(row.date,tz='UTC')
        c=w1[w1.day==t].iloc[-1]
        y=w[w.day==t+one].iloc[0]
        r=rr[rr.day==t].iloc[0]
        assert c.t<t+one and r.t<t+one<=y.t<t+1.5*one and y.readiness==row.ready
        h=w1[(w1.day<t)&(w1.day>=t-7*one)]
        old=rr[rr.day<t]
        week=old[old.day>=t-7*one]
        f=dict(minutes=r.duration_min,rpe=r.perceived_exertion,sleep=c.sleep_duration_h,stress=c.stress,prior_fatigue=c.fatigue,previous=c.readiness,
               history=len(h),logged_run_count=len(week),logged_minutes=week.duration_min.sum(min_count=1),mean_run_rpe=week.perceived_exertion.mean(),
               days_since=(t-old.day.max()).days if len(old) else np.nan,readiness_mean=h.readiness.mean(),sleep_delta=c.sleep_duration_h-h.sleep_duration_h.mean(),stress_delta=c.stress-h.stress.mean())
        for k,v in f.items():
            if len(h)>=5 or k not in ['sleep_delta','stress_delta','readiness_mean']:assert np.isclose(v,row[k],equal_nan=True)
            d.at[i,k]=v
        d.at[i,'target_time']=y.t.isoformat()
        d.at[i,'condition_time']=c.t.isoformat()
        d.at[i,'run_end']=r.t.isoformat()
        d.at[i,'load2']=old[old.day>=t-2*one].duration_min.sum(min_count=1)
a=d[d.pre_session].copy()
main=a[a.history>=5]
assert len(main)==186 and main.id.nunique()==12
cols=['id','date','condition_time','run_end']+full+['load2','target_time','ready']
main[cols].to_csv(O/'eligible.csv',index=False)
d[cols+['pre_session']].to_csv(O/'sensitivity_rows.csv',index=False)
pred=[];fits=[]
def evaluate(data,scenario,models):
    for name in sorted(data.id.unique())+['March']:
        chrono=name=='March'
        tr=data[data.date<'2020-02-29'] if chrono else data[data.id!=name]
        te=data[data.date>='2020-03-01'] if chrono else data[data.id==name]
        if chrono:assert max(tr.target_time)<'2020-03-01'
        else:assert not set(tr.id)&set(te.id)
        if not len(te):continue
        for key in models:
            fs=features[key]
            if key in ('Previous','Personal7','Median'):
                def predict(x):return x[fs[0]].values if fs else np.full(len(x),tr.ready.median())
            else:
                m=Ridge(alpha=10) if key.startswith('Ridge') else DecisionTreeRegressor(**tree) if key=='Tree' else RandomForestRegressor(**rf)
                pipe=make_pipeline(SimpleImputer(strategy='median',add_indicator=True),StandardScaler(),m)
                pipe.fit(tr[fs],tr.ready)
                def predict(x):return pipe.predict(x[fs])
            trainerr=np.abs(predict(tr)-tr.ready)
            yhat=predict(te)
            mode='March' if chrono else 'LOPO'
            fits.append([scenario,mode,name,key,len(tr),len(te),trainerr.mean(),np.abs(yhat-te.ready).mean()])
            for r,v in zip(te.itertuples(),yhat):
                pred.append([scenario,mode,name,key,r.id,r.date,r.ready,v,v-r.ready,abs(v-r.ready)])
evaluate(main,'primary',list(features))
features['RF_2day']=full+['load2']
for label,data in [('min3',a[a.history>=3]),('all7',a[a.history==7]),('morning',d[d.history>=5]),('without_top3',main[~main.id.isin(['p07','p14','p06'])]),('two_day',main)]:
    evaluate(data,label,['Previous','Personal7','Ridge_readiness','RF_raw','RF_history'] if label!='two_day' else ['RF_2day'])
evaluate(a,'no_minimum',['Previous','RF_raw','RF_practical','RF_minimal'])
res=pd.DataFrame(pred,columns='scenario mode fold model id date actual prediction error ae'.split())
res.to_csv(O/'predictions.csv',index=False)
fit=pd.DataFrame(fits,columns='scenario mode fold model train_n test_n train_mae test_mae'.split())
fit.to_csv(O/'fits.csv',index=False)
def score(x):
    denom=((x.actual-x.actual.mean())**2).sum() if 'actual' in x else 0
    by=x.groupby('id').ae.mean() if 'id' in x else pd.Series([x.ae.mean()])
    return pd.Series(dict(n=len(x),people=len(by),mae=x.ae.mean(),rmse=np.sqrt((x.error**2).mean()),r2=1-(x.error**2).sum()/denom if denom else np.nan,bias=x.error.mean(),person_mae=by.mean(),person_sd=by.std(),min_person=by.min(),max_person=by.max(),p90=x.ae.quantile(.9),worst=x.ae.max()))
keys=['scenario','mode','model']
for label,k in [('scores',keys),('people',keys+['id']),('by_score',keys+['actual'])]:
    z=res.groupby(k).apply(score,include_groups=False).reset_index()
    if label=='scores':z=z.merge(fit.groupby(keys).train_mae.mean().reset_index())
    z.to_csv(O/(label+'.csv'),index=False)
write('extra.json',dict(RF_2day=features['RF_2day']))
assert before==hashes()
print('Verified original files and feature reconstruction',len(before),len(res))
