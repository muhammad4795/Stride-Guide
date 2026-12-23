"""Authorised H1-H7 rule imitation, isolated from the application. No clinical target."""
import os
os.environ['OMP_NUM_THREADS']='1'
os.environ['OPENBLAS_NUM_THREADS']='1'
from pathlib import Path
import sys, json, hashlib, subprocess, shutil, platform, time, itertools, argparse
ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tmp/h1_h7_research_deps'))
import numpy as np
import pandas as pd
import sklearn, scipy, joblib
from sklearn.compose import ColumnTransformer
from sklearn.preprocessing import OneHotEncoder
from sklearn.pipeline import Pipeline
from sklearn.ensemble import RandomForestClassifier
from sklearn.tree import DecisionTreeClassifier
from sklearn.dummy import DummyClassifier
from sklearn.metrics import accuracy_score, f1_score, classification_report, confusion_matrix
from threadpoolctl import threadpool_limits

VERSION='h1_h7_imitation_v1'
CLASSES=['Increase','Maintain','Reduce']
F3=['hours_sleep','stress_level','intensity']
F5=F3+['duration_minutes','avg_heart_rate']
CONFIGS={'tree':[{'max_depth':3,'min_samples_leaf':1},{'max_depth':6,'min_samples_leaf':1}],
         'rf':[{'n_estimators':200,'max_depth':6,'min_samples_leaf':10},
               {'n_estimators':200,'max_depth':12,'min_samples_leaf':5}]}
DIRECTION={'H1':'Reduce','H2':'Reduce','H3':'Reduce','H4':'Reduce','H5':'Increase','H6':'Maintain','H7':'Maintain'}
def sha(p): return hashlib.sha256(Path(p).read_bytes()).hexdigest()
def write(p,x): Path(p).write_text(json.dumps(x,indent=2,default=lambda z:z.item() if isinstance(z,np.generic) else str(z)),encoding='utf-8')
def direct(x):
    s,t=x.hours_sleep.lt(7),x.stress_level.ge(8)
    return np.select([s&t&x.intensity.eq('Low'),s&t,(s^t)&x.intensity.ne('High'),s^t,x.intensity.eq('Low')&x.stress_level.le(3),x.intensity.eq('Low')],['H1','H2','H3','H4','H5','H6'],default='H7')
def direct_predict(x): return np.array([DIRECTION[r] for r in direct(x)])
def php_labels(d):
    code="require 'web/src/Services/HeuristicRulesV04.php'; $o=[]; foreach(json_decode(stream_get_contents(STDIN),true) as $r){$v=HeuristicRulesV04::evaluate($r[0],$r[1],$r[2]*60,$r[3],$r[4]);$o[]=[$v['rule'],$v['direction'],$v['changes']['duration'],$v['changes']['intensity']];} echo json_encode($o);"
    cols=['hours_sleep','stress_level','duration_minutes','intensity','avg_heart_rate']
    v=subprocess.run([shutil.which('php'),'-r',code],input=json.dumps(d[cols].values.tolist()),text=True,capture_output=True,cwd=ROOT,check=True)
    result=pd.DataFrame(json.loads(v.stdout),columns=['rule','target','duration_change','intensity_change'],index=d.index)
    assert np.array_equal(result.rule.to_numpy(),direct(d))
    return result
def metrics(y,p,ids=None):
    y,p=np.asarray(y),np.asarray(p); c=confusion_matrix(y,p,labels=CLASSES)
    z={'rows':len(y),'accuracy':accuracy_score(y,p),'macro_f1':f1_score(y,p,labels=CLASSES,average='macro',zero_division=0),'per_class':classification_report(y,p,labels=CLASSES,output_dict=True,zero_division=0),'class_order':CLASSES,'confusion_counts':c.tolist(),'confusion_row_normalized':np.divide(c,c.sum(axis=1,keepdims=True),out=np.zeros_like(c,dtype=float),where=c.sum(axis=1,keepdims=True)!=0).tolist(),'errors':int((y!=p).sum()),'increase_when_rule_reduce':int(((y=='Reduce')&(p=='Increase')).sum())}
    if ids is not None: z['participant_mean_error']=float(pd.DataFrame({'id':np.asarray(ids),'error':y!=p}).groupby('id').error.mean().mean())
    return z
def diagnostics(d,p):
    p=np.asarray(p)
    masks={r:d.rule.eq(r) for r in DIRECTION}
    masks.update(sleep_near_7=d.hours_sleep.between(6.9,7.1),stress_3_4=d.stress_level.isin([3,4]),stress_7_8=d.stress_level.isin([7,8]))
    return {k:{'rows':int(m.sum()),'errors':int((d.loc[m,'target'].to_numpy()!=p[m]).sum()),'increase_when_rule_reduce':int(((d.loc[m,'target'].to_numpy()=='Reduce')&(p[m]=='Increase')).sum())} for k,m in masks.items()}
def estimator(family,cfg,cols):
    pre=ColumnTransformer([('numeric','passthrough',[c for c in cols if c!='intensity']),('intensity',OneHotEncoder(handle_unknown='error',sparse_output=False),['intensity'])],remainder='drop')
    if family=='rf': model=RandomForestClassifier(**cfg,random_state=42,n_jobs=1)
    elif family=='tree': model=DecisionTreeClassifier(**cfg,random_state=42)
    else: model=DummyClassifier(strategy='most_frequent')
    return Pipeline([('preprocess',pre),('model',model)])
def benchmark(fn,x):
    out={}
    for name,v in [('one_record',x.iloc[:1]),('test_batch',x)]:
        for _ in range(3): fn(v)
        runs=[]
        for _ in range(21):
            start=time.perf_counter_ns(); fn(v); runs.append((time.perf_counter_ns()-start)/1e6)
        out[name]={'rows':len(v),'repetitions':21,'median_ms':float(np.median(runs)),'p95_ms':float(np.percentile(runs,95)),'median_ms_per_record':float(np.median(runs)/len(v))}
    return out

def main(out):
    if out.exists(): raise RuntimeError('Use a new output directory; historical outputs must not be overwritten.')
    protected=[p for folder in ['dataset','ml/results','web','database'] for p in (ROOT/folder).rglob('*') if p.is_file()]
    before={str(p.relative_to(ROOT)):sha(p) for p in protected}
    prep=ROOT/'ml/results/original_preparation_v1'
    manifest=json.loads((prep/'manifest.json').read_text())
    source=ROOT/'dataset/health_fitness_dataset.csv'; policy=ROOT/'web/src/Services/HeuristicRulesV04.php'
    assert sha(source)==manifest['source_sha256']
    assert sha(policy)=='170bc86df0ff2117ec6e78d99b3db3d9a1427156284c90e5abd8bbabdd6d4ecc'
    for f,h in manifest['files'].items(): assert sha(prep/f)==h
    d=pd.read_csv(prep/'running_features.csv',dtype={'participant_id':str})[['source_row','participant_id','date',*F5,'split']]
    raw=pd.read_csv(source,dtype={'participant_id':str},keep_default_na=False)
    r=raw.loc[raw.activity_type.eq('Running'),['participant_id','date',*F5]].reset_index(drop=True)
    pd.testing.assert_frame_equal(d[['participant_id','date',*F5]].sort_values(['participant_id','date']).reset_index(drop=True),r.sort_values(['participant_id','date']).reset_index(drop=True),check_dtype=False)
    groups={s:set(d.loc[d.split.eq(s),'participant_id']) for s in ['train','validation','test']}
    assert not any(groups[a]&groups[b] for a,b in itertools.combinations(groups,2))
    assert set(manifest['pilot_train_only'])<=groups['train']
    assert not d.duplicated(['participant_id','date']).any()
    d=pd.concat([d,php_labels(d)],axis=1)
    out.mkdir(parents=True)
    write(out/'preservation_before.json',before)
    protocol={'version':VERSION,'status':'EXPERIMENT_ONLY_RULE_IMITATION','feature_sets':{'three':F3,'five':F5},'configs':CONFIGS,'seed':42,'selection':'max validation macro-F1, first/simpler on exact tie; refit train+validation; no test tuning','majority':'fit training only; no refit','target':'unchanged PHP H1-H7 direction; dimension explanation remains direct policy','source_sha256':sha(source),'policy_sha256':sha(policy),'script_sha256':sha(__file__),'plan_sha256':sha(ROOT/'docs/DATASET_COMPARISON_AND_RF_PLAN_FOR_01_2026-12-11.md'),'split_sha256':sha(prep/'participant_splits.csv'),'preprocessing':'train-fitted one-hot intensity; numeric passthrough; no scaling/imputation; unknown categories raise','versions':{'python':sys.version,'numpy':np.__version__,'pandas':pd.__version__,'scipy':scipy.__version__,'sklearn':sklearn.__version__,'joblib':joblib.__version__},'evaluation_limit':'synthetic source; uncertain measurement/timing; previously inspected and reused participant test partition; no independent recommendation truth','artificial_grid':{'sleep':[6.9,6.99,7,7.01,7.1],'stress':[1,3,4,7,8,10],'intensity':['Low','Medium','High'],'duration_minutes':[20,70,120],'avg_heart_rate':[83,130,201]},'timing':'warm resident models; 3 warmups +21 repeats; one thread; dataframe preprocessing included; loading/disk/PHP startup excluded; no deployed server latency claim','hardware':{'platform':platform.platform(),'processor':platform.processor(),'logical_cpu_count':os.cpu_count()}}
    write(out/'protocol.json',protocol)  # frozen before fitting
    d['label_origin']='project_generated_H1_H7'; d['policy_sha256']=sha(policy); d['source_sha256']=sha(source)
    d.to_csv(out/'generated_label_ledger.csv',index=False)
    tr,va,te=[d.loc[d.split.eq(s)].copy() for s in ['train','validation','test']]
    dev=d.loc[d.split.ne('test')]
    grid=protocol['artificial_grid']
    artificial=pd.DataFrame(itertools.product(*grid.values()),columns=grid.keys()).rename(columns={'sleep':'hours_sleep','stress':'stress_level'})
    artificial=pd.concat([artificial,php_labels(artificial)],axis=1)
    validation={}; selected={}; models={}
    for feature_name,cols in protocol['feature_sets'].items():
        for family,configs in CONFIGS.items():
            key=f'{feature_name}_{family}'; validation[key]=[]
            for cfg in configs:
                m=estimator(family,cfg,cols); start=time.perf_counter(); m.fit(tr[cols],tr.target)
                score=metrics(va.target,m.predict(va[cols]),va.participant_id)
                validation[key].append({'config':cfg,'fit_seconds':time.perf_counter()-start,'metrics':score})
                print(key,cfg,'validation macro-F1',score['macro_f1'],flush=True)
            best=max(range(len(configs)),key=lambda i:validation[key][i]['metrics']['macro_f1'])
            selected[key]={'config':configs[best],'candidate_index':best,'validation_metrics':validation[key][best]['metrics']}
        majority=estimator('majority',{},cols).fit(tr[cols],tr.target)
        models[f'{feature_name}_majority']=(cols,majority)
    write(out/'validation_selection.json',{'candidates':validation,'selected':selected})
    # Selection persisted before any test predictions.
    for key,s in selected.items():
        feature_name,family=key.split('_'); cols=protocol['feature_sets'][feature_name]
        m=estimator(family,s['config'],cols).fit(dev[cols],dev.target); models[key]=(cols,m)
    results={}; preds=te[['source_row','participant_id','date',*F5,'rule','target']].copy()
    boundary=artificial.copy(); serial={}; timing={}
    for key,(cols,m) in models.items():
        p=m.predict(te[cols]); b=m.predict(artificial[cols]); preds[key]=p; boundary[key]=b
        results[key]={'validation':metrics(va.target,m.predict(va[cols]),va.participant_id) if key.endswith('majority') else selected[key]['validation_metrics'],'test':metrics(te.target,p,te.participant_id),'test_diagnostics':diagnostics(te,p),'artificial':metrics(artificial.target,b),'artificial_diagnostics':diagnostics(artificial,b)}
        bundle={'status':'EXPERIMENT_ONLY_RULE_IMITATION_NOT_INTEGRATED','version':VERSION,'features':cols,'policy_sha256':sha(policy),'source_sha256':sha(source),'model':m}
        path=out/f'{key}.joblib'; joblib.dump(bundle,path,compress=0)
        assert np.array_equal(joblib.load(path)['model'].predict(te[cols]),p)
        fitted=m.named_steps['model']; nodes=sum(t.tree_.node_count for t in fitted.estimators_) if hasattr(fitted,'estimators_') else getattr(getattr(fitted,'tree_',None),'node_count',0)
        serial[key]={'joblib_bytes':path.stat().st_size,'tree_nodes':int(nodes)}
        timing[key]=benchmark(lambda x:m.predict(x[cols]),te)
    results['direct_rules']={'validation':metrics(va.target,direct_predict(va),va.participant_id),'test':metrics(te.target,direct_predict(te),te.participant_id),'test_diagnostics':diagnostics(te,direct_predict(te)),'artificial':metrics(artificial.target,direct_predict(artificial))}
    timing['direct_python_equivalent']=benchmark(direct_predict,te)
    serial['direct_rules']={'php_source_bytes':policy.stat().st_size,'note':'source bytes, not same artifact type as joblib; PHP latency not measured'}
    preds.to_csv(out/'test_predictions.csv',index=False); boundary.to_csv(out/'artificial_boundary_predictions.csv',index=False)
    errorcols=list(models)
    preds.loc[preds[errorcols].ne(preds.target,axis=0).any(axis=1)].to_csv(out/'test_errors.csv',index=False)
    boundary.loc[boundary[errorcols].ne(boundary.target,axis=0).any(axis=1)].to_csv(out/'artificial_errors.csv',index=False)
    coverage={s:{'rows':len(g),'participants':g.participant_id.nunique(),'classes':g.target.value_counts().to_dict(),'branches':g.rule.value_counts().to_dict()} for s,g in d.groupby('split')}
    write(out/'metrics.json',{'coverage':coverage,'results':results,'artifact_size':serial,'timing':timing,'artificial_count':len(artificial)})
    after={s:sha(ROOT/s) for s in before}
    changed=[s for s in before if before[s]!=after[s]]
    write(out/'preservation.json',{'unchanged':not changed,'files_checked':len(before),'before':before,'after':after,'changed':changed,'php_label_replay_matched':len(d),'php_artificial_matched':len(artificial),'source_join_verified':True,'participant_disjoint':True,'reload_predictions_matched':True})
    if changed: print('Preservation differences recorded for review:',changed,flush=True)
    write(out/'output_hashes.json',{p.name:sha(p) for p in out.iterdir() if p.is_file()})
    print('COMPLETED',out,flush=True)

if __name__=='__main__':
    ap=argparse.ArgumentParser(); ap.add_argument('--output',default=str(ROOT/'ml/results/h1_h7_imitation_v1')); args=ap.parse_args()
    with threadpool_limits(limits=1): main(Path(args.output))
