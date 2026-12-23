"""Isolated, fixed-design forecast comparison. No live application dependencies."""
from pathlib import Path
import ast,hashlib,json,os,sys,platform
os.environ.update(OPENBLAS_NUM_THREADS='1',OMP_NUM_THREADS='1')
B=Path(__file__).resolve().parent
R=B.parents[1]
sys.path.insert(0,str(R/'tmp/h1_h7_research_deps'))
import numpy as np,pandas as pd,sklearn,scipy,joblib
from sklearn.ensemble import RandomForestRegressor
from sklearn.linear_model import Ridge
from sklearn.pipeline import make_pipeline
from sklearn.impute import SimpleImputer
from sklearn.preprocessing import StandardScaler
V=B.parent/'pmdata_readiness_v1'
S=R/'docs/pmdata_hybrid_2026-12-15'
O=B/'results'
def sha(f):return hashlib.sha256(f.read_bytes()).hexdigest()
def snapshot():return {f.relative_to(R).as_posix():sha(f) for root in [V,S] for f in root.rglob('*') if f.is_file()}
before=snapshot()
old=json.loads((V/'verified/protocol.json').read_text())
assert all(sha(S/f)==h for f,h in old['source_hashes'].items())
orig=old['features']['RF_history']
compact='readiness_mean current_delta trend variability sleep_delta stress_delta fatigue_delta minutes rpe logged_run_count logged_minutes load7 days_since'.split()
practical='readiness_mean trend variability sleep minutes logged_run_count logged_minutes days_since'.split()
models={'Weekly':[],'Previous':[],'Direct_v1':orig,'Residual_v1':orig,'Direct_matched':compact,
        'Residual_RF':compact,'Residual_Ridge':compact,'No_current':[x for x in compact if x!='current_delta'],'Practical':practical}
O.mkdir()
config=dict(primary='Residual_RF vs Weekly, Direct_v1 and Direct_matched',models=models,rf=old['rf'],alpha=10,
    target='first next morning readiness minus mean D-7..D-1; no clipping',selection='none',seed=42,
    splits='leave person out; separately train through Feb 28, purge Feb 29, test March',
    versions=[platform.python_version(),pd.__version__,np.__version__,sklearn.__version__,scipy.__version__,joblib.__version__],
    hashes=before,script=sha(Path(__file__)))
(O/'protocol.json').write_text(json.dumps(config,indent=2))
d=pd.read_csv(V/'verified/eligible.csv',float_precision='round_trip')
assert len(d)==186 and d.id.nunique()==12 and not d.duplicated(['id','date']).any()
day=pd.Timedelta(days=1)
for pid,g in d.groupby('id'):
    path=S/'source'/pid/'pmsys'
    w=pd.read_csv(path/'wellness.csv')
    s=pd.read_csv(path/'srpe.csv')
    for x,k in [(w,'effective_time_frame'),(s,'end_date_time')]:
        x['time']=pd.to_datetime(x[k],format='mixed',utc=True)
        x.sort_values('time',inplace=True)
        x['date']=x.time.dt.normalize()
    daily=w.drop_duplicates('date',keep='last')
    daily=daily[daily.stress.between(1,5)&daily.fatigue.between(1,5)&daily.sleep_duration_h.between(1,24)&daily.readiness.between(0,10)]
    runs=s[s.activity_names.map(lambda a:set(ast.literal_eval(a.strip()))-{'individual','team'}=={'running'})&s.duration_min.gt(0)&s.perceived_exertion.between(1,10)]
    for i,row in g.iterrows():
        t=pd.Timestamp(row.date,tz='UTC')
        h=daily[(daily.date>=t-7*day)&(daily.date<t)]
        c=daily[daily.date==t].iloc[0]
        y=w[w.date==t+day].iloc[0]
        prior=runs[runs.date<t]
        week=prior[prior.date>=t-7*day]
        r=runs[runs.date==t].iloc[0]
        assert len(h)==row.history>=5 and h.time.max()<t<=c.time<t+day<=y.time<t+1.5*day
        assert y.readiness==row.ready and r.time<t+day
        base=h.readiness.mean()
        check=[base,c.readiness,c.sleep_duration_h,c.stress,c.fatigue,c.sleep_duration_h-h.sleep_duration_h.mean(),c.stress-h.stress.mean(),len(week),week.duration_min.sum(min_count=1),week.perceived_exertion.mean(),(t-prior.date.max()).days if len(prior) else np.nan,r.duration_min,r.perceived_exertion]
        assert np.allclose(check,[row.readiness_mean,row.previous,row.sleep,row.stress,row.prior_fatigue,row.sleep_delta,row.stress_delta,row.logged_run_count,row.logged_minutes,row.mean_run_rpe,row.days_since,row.minutes,row.rpe],equal_nan=True)
        d.loc[i,['current_delta','trend','variability','fatigue_delta','load7','residual']]=[
            c.readiness-base,np.polyfit((h.date-t).dt.days,h.readiness,1)[0],h.readiness.std(),c.fatigue-h.fatigue.mean(),
            (week.duration_min*week.perceived_exertion).sum(min_count=1),y.readiness-base]
d.to_csv(O/'cohort.csv',index=False)
pred=[];fits=[]
for fold in sorted(d.id.unique())+['March']:
    chrono=fold=='March'
    mode='March' if chrono else 'LOPO'
    tr=d[d.date<'2020-02-29'] if chrono else d[d.id!=fold]
    te=d[d.date>='2020-03-01'] if chrono else d[d.id==fold]
    if chrono:assert len(tr)==153 and len(te)==32 and tr.target_time.max()<'2020-03-01'
    else:assert set(tr.id).isdisjoint(te.id)
    for key,fs in models.items():
        direct=key.startswith('Direct')
        if fs:
            model=Ridge(alpha=10) if key=='Residual_Ridge' else RandomForestRegressor(**old['rf'])
            pipe=make_pipeline(SimpleImputer(strategy='median',add_indicator=True),StandardScaler(),model)
            pipe.fit(tr[fs],tr.ready if direct else tr.residual)
        def predict(x):
            if key=='Weekly':return x.readiness_mean.to_numpy()
            if key=='Previous':return x.previous.to_numpy()
            return pipe.predict(x[fs])+(0 if direct else x.readiness_mean.to_numpy())
        yh=predict(te)
        fits.append([mode,fold,key,len(tr),len(te),np.abs(predict(tr)-tr.ready).mean(),np.abs(yh-te.ready).mean()])
        for a,v in zip(te.itertuples(),yh):
            pred.append([mode,fold,key,a.id,a.date,a.ready,a.readiness_mean,a.residual,v-a.readiness_mean,v,v-a.ready,abs(v-a.ready)])
pd.DataFrame(pred,columns='mode fold model id date actual baseline residual correction prediction error ae'.split()).to_csv(O/'predictions.csv',index=False)
pd.DataFrame(fits,columns='mode fold model train_n test_n train_mae test_mae'.split()).to_csv(O/'fits.csv',index=False)
assert before==snapshot()
print('Predictions',len(pred),'unchanged files',len(before))
