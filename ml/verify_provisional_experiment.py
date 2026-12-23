"""Independent scalar replay and saved-output checks; no fitting or tuning."""
from pathlib import Path
import json
import numpy as np
import pandas as pd
import joblib
import original_pipeline as o
import provisional_five_input_experiment as p


def scalar_label(row, ref):
    cfg=ref['config'];cut=ref['by_intensity'][row.intensity]
    s=row.hours_sleep<cfg['sleep_cutoff']
    t=row.stress_level>=cfg['high_stress_cutoff']
    w=row.intensity=='High' or row.duration_minutes>cut['duration_upper']
    h=row.avg_heart_rate>cut['hr_upper']
    if s and t:return 'Reduce','R1'
    if (s or t) and (w or h):return 'Reduce','R2'
    if not any([s,t,w,h]):
        if row.intensity=='Low' and row.stress_level<=cfg['low_stress_ceiling'] and row.duration_minutes<=cut['short_duration']:
            return 'Increase','R3'
        return 'Maintain','R4'
    return '','R5'


def main():
    out=o.ROOT/'ml/results/provisional_five_input_v1'
    prepared=o.ROOT/'ml/results/original_preparation_v1'
    expected=json.loads((out/'output_hashes.json').read_text())
    for name,digest in expected.items():
        assert o.sha256(out/name)==digest,name
    protocol=json.loads((out/'protocol.json').read_text())
    metrics=json.loads((out/'metrics.json').read_text())
    data,manifest=o.load_prepared(prepared)
    ledger=pd.read_csv(out/'provisional_label_ledger.csv',keep_default_na=False,dtype={'participant_id':str})
    assert len(ledger)==len(data)==67145
    assert 'fitness_level' not in ledger.columns
    assert ledger.real_world_recommendation.eq('').all()
    assert (~ledger.expert_approved).all()
    assert not ledger.duplicated(o.KEYS).any()
    replay=[scalar_label(row,protocol['reference']) for row in ledger.itertuples(index=False)]
    assert [x[0] for x in replay]==ledger.provisional_label.tolist()
    assert [x[1] for x in replay]==ledger.matched_rule.tolist()
    pd.testing.assert_frame_equal(ledger[o.KEYS+p.FEATURES+['split']],
                                  data[o.KEYS+p.FEATURES+['split']],check_dtype=False)
    people={s:set(ledger.loc[ledger.split.eq(s),'participant_id']) for s in ['train','validation','test']}
    assert not (people['train']&people['validation'] or people['train']&people['test'] or people['validation']&people['test'])
    assert set(o.PILOT_PARTICIPANTS)<=people['train']
    train=ledger.loc[ledger.split.eq('train')]
    for intensity,cut in protocol['reference']['by_intensity'].items():
        subset=train.loc[train.intensity.eq(intensity)]
        assert np.quantile(subset.duration_minutes,.75)==cut['duration_upper']
        assert np.quantile(subset.avg_heart_rate,.75)==cut['hr_upper']
        assert np.quantile(subset.duration_minutes,.50)==cut['short_duration']
    selected=ledger.loc[ledger.provisional_label.ne('')]
    assert len(selected)==metrics['labelled_rows']
    saved=pd.read_csv(out/'provisional_training_dataset.csv',keep_default_na=False,dtype={'participant_id':str})
    pd.testing.assert_frame_equal(saved,selected.reset_index(drop=True))
    predictions=pd.read_csv(out/'test_predictions.csv',dtype={'participant_id':str})
    test=selected.loc[selected.split.eq('test')]
    assert set(map(tuple,predictions[o.KEYS].to_numpy()))==set(map(tuple,test[o.KEYS].to_numpy()))
    bundle=joblib.load(out/'EXPERIMENT_ONLY_random_forest.joblib')
    assert bundle['features']==p.FEATURES
    assert list(bundle['model'].feature_names_in_)==p.FEATURES
    assert np.array_equal(bundle['model'].predict(predictions[p.FEATURES]),predictions.random_forest)
    for name in ['random_forest','decision_tree','majority_baseline','stratified_baseline']:
        assert np.mean(predictions[name]==predictions.provisional_label)==metrics['test'][name]['accuracy']
    assert json.loads((prepared/'approval_template.json').read_text())['status']=='pending'
    pending=pd.read_csv(prepared/'labels_template.csv',keep_default_na=False)
    assert pending.label.eq('').all() and pending.review_status.eq('pending').all()
    raw_hash=o.sha256(o.SOURCE)
    assert raw_hash==manifest['source_sha256']
    report={'independent_scalar_replay_rows':len(ledger), 'scalar_labels_and_rules_match':True,
            'original_source_hash_unchanged':raw_hash, 'feature_values_and_keys_unchanged':True,
            'fitness_excluded':True, 'participant_overlap':0, 'pilot_participants_train_only':True,
            'quantiles_match_training_only_recalculation':True,'output_hashes_verified':True,
            'saved_model_predictions_match':True,'test_metrics_recomputed':True,
            'approved_ledger_and_review_still_pending':True,
            'no_model_refit_or_rule_changes_during_verification':True}
    o.write_json(out/'verification.json',report)
    print(json.dumps(report,indent=2))


if __name__=='__main__':main()
