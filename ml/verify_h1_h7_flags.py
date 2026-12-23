"""Independent scalar/metric/reload checks; no fitting or selection."""
import h1_h7_imitation_experiment as b
from pathlib import Path
import json
import pandas as pd
import numpy as np
import joblib
P=b.ROOT/'ml/results/h1_h7_flags_v1'
def oracle(row):
    if row.hours_sleep<7 or row.stress_level>=8:return 'Reduce'
    if row.stress_level<=3 and row.intensity=='Low':return 'Increase'
    return 'Maintain'
report={};metrics=json.loads((P/'metrics.json').read_text())
for file,stage in [('test_predictions.csv','test'),('previous_boundary_predictions.csv','previous_boundary'),('extended_boundary_predictions.csv','extended_boundary'),('all_18_states.csv',None)]:
    d=pd.read_csv(P/file,float_precision='round_trip')
    assert d.target.tolist()==[oracle(r) for r in d.itertuples()]
    errors={}
    for key in metrics['results']:
        z=joblib.load(P/(key+'.joblib'));pred=z['model'].predict(d[z['features']]);assert np.array_equal(pred,d[key])
        errors[key]=int((pred!=d.target).sum())
        if stage:
            cm=[[int(((d.target==a)&(d[key]==c)).sum()) for c in b.CLASSES] for a in b.CLASSES]
            assert cm==metrics['results'][key][stage]['confusion_counts']
            f=[]
            for i in range(3):
                den=sum(cm[i])+sum(r[i] for r in cm);f.append(2*cm[i][i]/den if den else 0)
            assert abs(sum(f)/3-metrics['results'][key][stage]['macro_f1'])<1e-12
    report[file]={'rows':len(d),'oracle_match':True,'reload_match':True,'errors':errors}
ledger=pd.read_csv(P/'derived_flag_ledger.csv',dtype={'participant_id':str})
groups=[set(g.participant_id) for _,g in ledger.groupby('split')]
assert all(not groups[i]&groups[j] for i in range(3) for j in range(i))
pres=json.loads((P/'preservation.json').read_text());assert not pres['changed']
assert all(b.sha(b.ROOT/s)==h for s,h in pres['before'].items())
report['preservation']={'files':pres['count'],'all_unchanged':True}
report['participant_disjoint']=True
report['invalid_inputs_rejected']=all(x['rejected'] for x in metrics['invalid_checks'])
b.write(P/'independent_verification.json',report)
b.write(P/'output_hashes.json',{f.name:b.sha(f) for f in P.iterdir() if f.is_file() and f.name!='output_hashes.json'})
print('Independent verification passed:',json.dumps(report['preservation']))
