"""Separately versioned follow-up. Frozen configs, no test tuning, no app changes."""
import h1_h7_imitation_experiment as base
from h1_h7_flag_features import ExactPolicyFlags
from pathlib import Path
import json,itertools,time
import numpy as np
import pandas as pd
import joblib
from sklearn.pipeline import Pipeline
from threadpoolctl import threadpool_limits

ROOT=base.ROOT; OLD=ROOT/'ml/results/h1_h7_imitation_v1_run2'
OUT=ROOT/'ml/results/h1_h7_flags_v1'
def pipeline(family,cfg,context):
    cols=['sleep_below_7','stress_at_least_8','stress_at_most_3','intensity']
    if context:cols+=['duration_minutes','avg_heart_rate']
    return Pipeline([('exact_flags',ExactPolicyFlags(context)),('classifier',base.estimator(family,cfg,cols))])
def run():
    if OUT.exists():raise RuntimeError('Fresh output directory required')
    protected=[p for name in ['dataset','ml/results','web','database'] for p in (ROOT/name).rglob('*') if p.is_file()]
    protected += [ROOT/'ml/h1_h7_imitation_experiment.py',ROOT/'ml/verify_h1_h7_imitation.py']
    before={str(p.relative_to(ROOT)):base.sha(p) for p in protected}
    oldprotocol=json.loads((OLD/'protocol.json').read_text())
    assert base.sha(ROOT/'dataset/health_fitness_dataset.csv')==oldprotocol['source_sha256']
    assert base.sha(ROOT/'web/src/Services/HeuristicRulesV04.php')==oldprotocol['policy_sha256']
    for name,h in json.loads((OLD/'output_hashes.json').read_text()).items():assert base.sha(OLD/name)==h
    d=pd.read_csv(OLD/'generated_label_ledger.csv',dtype={'participant_id':str})
    replay=base.php_labels(d)
    assert (replay.target==d.target).all() and (replay.rule==d.rule).all()
    groups={s:set(g.participant_id) for s,g in d.groupby('split')}
    assert all(not groups[a]&groups[b] for a,b in itertools.combinations(groups,2))
    OUT.mkdir();base.write(OUT/'preservation_before.json',before)
    protocol={'version':'h1_h7_flags_v1','status':'RESEARCH_ONLY_RULE_IMITATION','parent':str(OLD.relative_to(ROOT)),
      'source_sha256':oldprotocol['source_sha256'],'policy_sha256':oldprotocol['policy_sha256'],
      'split_sha256':oldprotocol['split_sha256'],'parent_ledger_sha256':base.sha(OLD/'generated_label_ledger.csv'),
      'runner_sha256':base.sha(__file__),'transformer_sha256':base.sha(ROOT/'ml/h1_h7_flag_features.py'),
      'helper_sha256':base.sha(ROOT/'ml/h1_h7_imitation_experiment.py'),
      'flags':['sleep < 7','stress >= 8','stress <= 3'],'raw_feature_sets':{'flags':base.F3,'flags_context':base.F5},
      'configs':base.CONFIGS,'seed':42,'selection':'validation macro-F1; first/simpler on exact tie; refit train+validation; majority train only',
      'preprocessing':'deterministic exact flags before float32; training-fitted one-hot intensity; primary excludes raw continuous values; context variant adds raw duration/HR',
      'test_limit':'follow-up explicitly informed by earlier boundary failures; reused participant test partition; not fresh independent evaluation',
      'extended_grid':{'hours_sleep':[0,6.9,6.95,6.99,6.9999999,float(np.nextafter(7.,-np.inf)),7,float(np.nextafter(7.,np.inf)),7.01,24],
                       'stress_level':list(range(1,11)),'intensity':['Low','Medium','High'],'duration_minutes':[20,70,120],'avg_heart_rate':[83,130,201]},
      'timing':'same process, raw dataframes through preprocessing, 3 warmups/21 repetitions, one thread, no model load/PHP startup; previous models rebenchmarked not retrained',
      'versions':oldprotocol['versions']}
    base.write(OUT/'protocol.json',protocol)
    for f in ['h1_h7_flag_features.py','h1_h7_flag_experiment.py']:(OUT/f).write_bytes((ROOT/'ml'/f).read_bytes())
    # Preserve targets; only a versioned feature view is added.
    flags=ExactPolicyFlags().transform(d[base.F3])
    pd.concat([d[['source_row','participant_id','date','split','rule','target','duration_change','intensity_change','source_sha256','policy_sha256']],flags],axis=1).to_csv(OUT/'derived_flag_ledger.csv',index=False)
    tr,va,te=[d.loc[d.split.eq(s)] for s in ['train','validation','test']];dev=d.loc[d.split.ne('test')]
    priorgrid=pd.read_csv(OLD/'artificial_boundary_predictions.csv')[base.F5+['rule','target']]
    grid=protocol['extended_grid']; extended=pd.DataFrame(itertools.product(*grid.values()),columns=grid.keys())
    extended=pd.concat([extended,base.php_labels(extended)],axis=1)
    candidates={}; selections={}; models={}
    for name,cols in protocol['raw_feature_sets'].items():
        context=name=='flags_context'
        for family,configs in base.CONFIGS.items():
            key=name+'_'+family;candidates[key]=[]
            for cfg in configs:
                model=pipeline(family,cfg,context).fit(tr[cols],tr.target)
                metric=base.metrics(va.target,model.predict(va[cols]),va.participant_id)
                candidates[key].append({'config':cfg,'metrics':metric})
                print(key,cfg,metric['macro_f1'],flush=True)
            best=max(range(len(configs)),key=lambda i:candidates[key][i]['metrics']['macro_f1'])
            selections[key]={'config':configs[best],'index':best,'validation':candidates[key][best]['metrics']}
        models[name+'_majority']=(cols,pipeline('majority',{},context).fit(tr[cols],tr.target))
    base.write(OUT/'validation_selection.json',{'candidates':candidates,'selected':selections})
    for key,z in selections.items():
        context=key.startswith('flags_context');cols=base.F5 if context else base.F3;family=key.rsplit('_',1)[1]
        models[key]=(cols,pipeline(family,z['config'],context).fit(dev[cols],dev.target))
    results={};size={};timing={};test=te[['source_row','participant_id','date',*base.F5,'rule','target']].copy()
    b=priorgrid.copy();x=extended.copy()
    for key,(cols,model) in models.items():
        test[key]=model.predict(te[cols]);b[key]=model.predict(b[cols]);x[key]=model.predict(x[cols])
        results[key]={'validation':selections[key]['validation'] if key in selections else base.metrics(va.target,model.predict(va[cols]),va.participant_id),
          'test':base.metrics(te.target,test[key],te.participant_id),'test_diagnostics':base.diagnostics(te,test[key]),
          'previous_boundary':base.metrics(b.target,b[key]),'extended_boundary':base.metrics(x.target,x[key]),
          'extended_diagnostics':base.diagnostics(x,x[key])}
        bundle={'status':'RESEARCH_ONLY_NOT_INTEGRATED','features':cols,'policy_sha256':oldprotocol['policy_sha256'],'model':model}
        f=OUT/(key+'.joblib');joblib.dump(bundle,f,compress=0)
        assert np.array_equal(joblib.load(f)['model'].predict(te[cols]),test[key])
        tree=model.named_steps['classifier'].named_steps['model']
        nodes=sum(t.tree_.node_count for t in tree.estimators_) if hasattr(tree,'estimators_') else getattr(getattr(tree,'tree_',None),'node_count',0)
        size[key]={'bytes':f.stat().st_size,'nodes':int(nodes)}
        timing[key]=base.benchmark(lambda z:model.predict(z[cols]),te)
    # Exact primary flag state space = 2 sleep flags x3 stress bands x3 intensity categories.
    finite=pd.DataFrame(itertools.product([6.,8.],[2,5,9],['Low','Medium','High']),columns=base.F3)
    finite['duration_minutes']=70.;finite['avg_heart_rate']=130.
    finite=pd.concat([finite,base.php_labels(finite)],axis=1)
    for key,(cols,model) in models.items():finite[key]=model.predict(finite[cols])
    # Invalid/missing raw inputs must fail before producing reassuring False flags.
    invalid=[];template=te[base.F5].iloc[:1].copy()
    for col,val in [('hours_sleep',np.nan),('hours_sleep',np.inf),('hours_sleep',-1),('hours_sleep',25),('stress_level',np.nan),('stress_level',0),('stress_level',11),('stress_level',3.5),('intensity','Unknown'),('intensity',None)]:
        q=template.copy();q[col]=val
        for name,context in [('flags',False),('flags_context',True)]:
            try:ExactPolicyFlags(context).transform(q); rejected=False
            except ValueError:rejected=True
            invalid.append({'variant':name,'field':col,'value':str(val),'rejected':rejected})
    assert all(v['rejected'] for v in invalid)
    previous={}
    for key in ['three_tree','three_rf','five_tree','five_rf']:
        bundle=joblib.load(OLD/(key+'.joblib'));model=bundle['model'];cols=bundle['features']
        previous[key]={'test':base.metrics(te.target,model.predict(te[cols]),te.participant_id),'previous_boundary':base.metrics(b.target,model.predict(b[cols])),'extended_boundary':base.metrics(x.target,model.predict(x[cols]))}
        timing['previous_'+key]=base.benchmark(lambda z:model.predict(z[cols]),te)
    timing['direct_python_equivalent']=base.benchmark(base.direct_predict,te)
    test.to_csv(OUT/'test_predictions.csv',index=False);b.to_csv(OUT/'previous_boundary_predictions.csv',index=False);x.to_csv(OUT/'extended_boundary_predictions.csv',index=False);finite.to_csv(OUT/'all_18_states.csv',index=False)
    base.write(OUT/'metrics.json',{'results':results,'previous_models_not_retrained':previous,'sizes':size,'timing':timing,'extended_rows':len(x),'invalid_checks':invalid})
    after={s:base.sha(ROOT/s) for s in before}; changed=[s for s in before if before[s]!=after[s]]
    base.write(OUT/'preservation.json',{'before':before,'after':after,'changed':changed,'count':len(before)})
    nonruntime=[s for s in changed if not s.startswith('web/storage/')]
    assert not nonruntime,nonruntime
    base.write(OUT/'output_hashes.json',{p.name:base.sha(p) for p in OUT.iterdir() if p.is_file()})
    print('COMPLETED; changed runtime files:',len(changed),flush=True)
if __name__=='__main__':
    with threadpool_limits(limits=1):run()
