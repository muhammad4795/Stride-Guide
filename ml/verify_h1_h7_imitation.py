"""Independent saved-output audit. No training or model selection."""
from pathlib import Path
import sys,json,hashlib
ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tmp/h1_h7_research_deps'))
import pandas as pd
import numpy as np
import joblib
P=ROOT/'ml/results/h1_h7_imitation_v1_run2'
def sha(p):return hashlib.sha256(p.read_bytes()).hexdigest()
def oracle(s,t,i):
    if s<7 or t>=8:return 'Reduce'
    if i=='Low' and t<=3:return 'Increase'
    return 'Maintain'
d=pd.read_csv(P/'generated_label_ledger.csv',dtype={'participant_id':str})
assert d.target.tolist()==[oracle(s,t,i) for s,t,i in d[['hours_sleep','stress_level','intensity']].itertuples(index=False,name=None)]
groups=[set(g.participant_id) for _,g in d.groupby('split')]
assert all(not (groups[i]&groups[j]) for i in range(3) for j in range(i))
m=json.loads((P/'metrics.json').read_text()); p=json.loads((P/'protocol.json').read_text())
assert sha(P/'executed_experiment_source.py')==p['script_sha256']
test=pd.read_csv(P/'test_predictions.csv',dtype={'participant_id':str})
grid=pd.read_csv(P/'artificial_boundary_predictions.csv')
assert grid.target.tolist()==[oracle(s,t,i) for s,t,i in grid[['hours_sleep','stress_level','intensity']].itertuples(index=False,name=None)]
diagnostics={}
for key in [k for k in m['results'] if k!='direct_rules']:
    bundle=joblib.load(P/(key+'.joblib')); model=bundle['model']; cols=bundle['features']
    assert np.array_equal(model.predict(test[cols]),test[key])
    assert np.array_equal(model.predict(grid[cols]),grid[key])
    for table,stage in [(test,'test'),(grid,'artificial')]:
        cm=[[int(((table.target==a)&(table[key]==b)).sum()) for b in ['Increase','Maintain','Reduce']] for a in ['Increase','Maintain','Reduce']]
        assert cm==m['results'][key][stage]['confusion_counts']
        fs=[]
        for i in range(3):
            tp=cm[i][i]; denom=sum(cm[i])+sum(r[i] for r in cm);fs.append(2*tp/denom if denom else 0)
        assert abs(sum(fs)/3-m['results'][key][stage]['macro_f1'])<1e-12
    err=grid.loc[grid.target.ne(grid[key])]
    detail={'artificial_errors_by_sleep':err.hours_sleep.value_counts().to_dict(),'artificial_error_count':len(err),'duration_hr_invariance_violations':int(grid.groupby(['hours_sleep','stress_level','intensity'])[key].nunique().gt(1).sum())}
    if key.endswith('tree'):
        tree=model.named_steps['model'].tree_
        detail['tree_thresholds']=tree.threshold[tree.feature>=0].tolist()
        detail['tree_features']=model.named_steps['preprocess'].get_feature_names_out().tolist()
    diagnostics[key]=detail
baseline=json.loads((ROOT/'docs/evaluation/dataset_comparison_audit_2026-12-11.json').read_text())['preservation']['hashes']
differences=[s for s,h in baseline.items() if sha(ROOT/s)!=h]
assert not differences
report={'passed':True,'ledger_rows':len(d),'test_rows':len(test),'artificial_rows':len(grid),'participant_disjoint':True,'saved_predictions_reload_match':True,'independent_scalar_direction_match':True,'confusion_macro_f1_recomputed':True,'diagnostics':diagnostics,'preservation':{'known_baseline_files_checked':len(baseline),'unchanged':True,'scope':'all files recorded in prior dataset/results/engine audit','limitation':'The execution final broad web/database inventory assertion failed before its before-map was persisted. Specific changed files cannot be reconstructed. Current session/rate-limit files have recent timestamps, consistent with concurrent app use, but exact causation is not established. No app/database operations exist in the experiment. No broad byte-for-byte preservation claim is made.'}}
(P/'independent_verification.json').write_text(json.dumps(report,indent=2),encoding='utf-8')
(P/'output_hashes.json').write_text(json.dumps({f.name:sha(f) for f in P.iterdir() if f.is_file() and f.name!='output_hashes.json'},indent=2),encoding='utf-8')
print(json.dumps(report,indent=2))
