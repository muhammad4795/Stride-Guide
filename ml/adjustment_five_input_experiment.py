"""Versioned direction + action simulation; never deployed exercise advice."""
from __future__ import annotations

import argparse
import json
from pathlib import Path

import numpy as np
import pandas as pd

import original_pipeline as original
import provisional_five_input_experiment as prior

VERSION = 'five_input_adjustment_v2'
FEATURES = prior.FEATURES
STATUS = 'EXPERIMENT_ONLY_NOT_FOR_USER_RECOMMENDATIONS'
CONFIGS = {
    'forest': {'shallow': {'max_depth': 6, 'min_samples_leaf': 10},
               'moderate': {'max_depth': 12, 'min_samples_leaf': 5},
               'balanced': {'max_depth': 12, 'min_samples_leaf': 5, 'class_weight': 'balanced'}},
    'tree': {'compact': {'max_depth': 6, 'min_samples_leaf': 10},
             'flexible': {'max_depth': 12, 'min_samples_leaf': 5}}}
ACTIONS = {
    'Increase_duration': ('Increase', 'Maintain'),
    'Maintain_both': ('Maintain', 'Maintain'),
    'Reduce_duration': ('Reduce', 'Maintain'),
    'Reduce_intensity': ('Maintain', 'Reduce'),
    'Reduce_both': ('Reduce', 'Reduce')}


def adjustment_labels(frame, reference, *, assume_scenario=False):
    old = prior.provisional_labels(frame, reference, assume_scenario=assume_scenario)
    x, valid = prior.parse_features(frame)
    d = x.duration_minutes.gt(x.intensity.map(
        {k: v['duration_upper'] for k, v in reference['by_intensity'].items()}))
    k = x.intensity.eq('High')
    h = old.H_population_hr_proxy.fillna(False).astype(bool)
    reduce = old.provisional_label.eq('Reduce')
    masks = [reduce & x.intensity.eq('Low') & h,
             reduce & d & (k | h) & x.intensity.isin(['Medium', 'High']),
             reduce & ~d & (k | h) & x.intensity.isin(['Medium', 'High']),
             reduce & d & ~k & ~h,
             reduce & old.matched_rule.eq('R1') & ~d & ~k & ~h,
             old.provisional_label.eq('Increase'), old.provisional_label.eq('Maintain')]
    detail = pd.Series(np.select(masks, ['A0', 'A1', 'A2', 'A3', 'A4', 'I-D', 'M'],
                                 default='A5'), index=frame.index)
    action = detail.map({'A1': 'Reduce_both', 'A2': 'Reduce_intensity',
                         'A3': 'Reduce_duration', 'A4': 'Reduce_duration',
                         'I-D': 'Increase_duration', 'M': 'Maintain_both'}).fillna('')
    result = old.rename(columns={'provisional_label': 'candidate_direction',
                                'reason': 'inherited_direction_reason'}).copy()
    result['detail_rule'] = detail
    result['action'] = action
    result['target_label'] = result.candidate_direction.where(action.ne(''), '')
    result['label_status'] = np.where(action.ne(''), 'generated_simulation', 'withheld')
    result['duration_change'] = action.map({a: v[0] for a, v in ACTIONS.items()}).fillna('')
    result['intensity_change'] = action.map({a: v[1] for a, v in ACTIONS.items()}).fillna('')
    result['D_duration_proxy'] = d.astype('boolean').mask(~valid)
    result['K_high_intensity'] = k.astype('boolean').mask(~valid)
    return result


def predict_simulation(bundle, frame, *, assume_scenario=False):
    """Explicit rule-compatibility guard; output is a simulation, not a clinical gate."""
    if bundle.get('status') != STATUS or bundle.get('rule_version') != VERSION:
        raise original.DataError('Not an adjustment-v2 experimental bundle.')
    policy = adjustment_labels(frame, bundle['reference'], assume_scenario=assume_scenario)
    x, valid = prior.parse_features(frame)
    raw = pd.Series('', index=frame.index, dtype=str)
    if valid.any():
        raw.loc[valid] = bundle['model'].predict(x.loc[valid, FEATURES])
    eligible = policy.target_label.ne('')
    compatible = eligible & raw.eq(policy.target_label)
    return pd.DataFrame({'raw_model_direction': raw,
                         'returned_direction': raw.where(compatible, ''),
                         'returned_action': policy.action.where(compatible, ''),
                         'status': np.select([~valid, ~eligible, ~compatible],
                                             ['invalid_input', 'policy_withheld', 'policy_disagreement'],
                                             default='simulation_only')}, index=frame.index)


def preservation_inventory():
    roots = ['dataset', 'web', 'database', 'ml/results/original_preparation_v1',
             'ml/results/provisional_five_input_v1']
    paths = [p for root in roots for p in (original.ROOT/root).rglob('*') if p.is_file()]
    paths += [original.ROOT/'ml/original_pipeline.py', Path(prior.__file__)]
    return {str(p.relative_to(original.ROOT)): original.sha256(p) for p in paths}


def run(output, acknowledge=False):
    if not acknowledge:
        raise original.DataError('Explicit acknowledgement of hypothetical simulation required.')
    if output.exists():
        raise original.DataError('Use a fresh output directory; no overwrite is allowed.')
    before = preservation_inventory()
    data, manifest = original.load_prepared(original.ROOT/'ml/results/original_preparation_v1')
    if original.sha256(original.SOURCE) != manifest['source_sha256']:
        raise original.DataError('Original source does not match prepared data.')
    data = data[['source_row', *original.KEYS, *FEATURES, 'split']].copy()
    reference = prior.fit_reference(data.loc[data.split.eq('train')])
    data = pd.concat([data, adjustment_labels(data, reference, assume_scenario=True)], axis=1)
    data['rule_version'] = VERSION
    data['source_sha256'] = manifest['source_sha256']
    labelled = data.loc[data.target_label.ne('')].copy()
    out = original.fresh_directory(output)
    # Freeze all choices before fitting. The test partition was previously used in v1.
    original.write_json(out/'protocol.json', {
        'status': STATUS, 'rule_version': VERSION, 'features': FEATURES, 'reference': reference,
        'source_sha256': manifest['source_sha256'], 'script_sha256': original.sha256(__file__),
        'inherited_script_sha256': original.sha256(prior.__file__), 'configs': CONFIGS,
        'protocol_document_sha256': original.sha256(original.ROOT/'docs/FIVE_INPUT_ADJUSTMENT_V2_PROTOCOL.md'),
        'selection': 'Validation macro-F1; first listed configuration wins ties. Refit train+validation.',
        'test_limit': 'Reused participant test partition: exploratory evaluation, not a new untouched holdout.',
        'action_policy': 'A0 first, A1-A4 reductions, I-D duration-only increase, M unchanged both; otherwise withheld.',
        'scenario': 'Adult, no contraindications, suitable plan, progression eligible; not observed. '
                    'Compare next hypothetical comparable run against selected completed run. '
                    'Sleep/stress assumed available post-run. No dose or date prescribed.'})
    data.to_csv(out/'generated_label_ledger.csv', index=False)
    labelled.to_csv(out/'generated_training_dataset.csv', index=False)
    train = labelled.loc[labelled.split.eq('train')]
    val = labelled.loc[labelled.split.eq('validation')]
    test = labelled.loc[labelled.split.eq('test')]
    coverage = {}
    for split in ['train', 'validation', 'test']:
        total = data.loc[data.split.eq(split)]
        part = labelled.loc[labelled.split.eq(split)]
        if set(part.target_label) != set(original.CLASSES):
            raise original.DataError(f'Missing class in {split}.')
        coverage[split] = {'all_rows': len(total), 'labelled_rows': len(part),
                           'withheld_rows': len(total)-len(part), 'fraction': len(part)/len(total),
                           'class_counts': part.target_label.value_counts().to_dict(),
                           'action_counts': part.action.value_counts().to_dict()}
    validation, winners = {}, {}
    for family, choices in CONFIGS.items():
        validation[family] = {}
        for name, config in choices.items():
            print(f'Fitting {family}/{name}', flush=True)
            estimator = prior.model(family, config).fit(train[FEATURES], train.target_label)
            validation[family][name] = original.evaluate(val.target_label, estimator.predict(val[FEATURES]))
        winners[family] = max(choices, key=lambda name: validation[family][name]['macro_f1'])
    original.write_json(out/'validation_selection.json', {'scores': validation, 'winners': winners})
    from sklearn.dummy import DummyClassifier
    import sklearn
    import joblib
    development = labelled.loc[~labelled.split.eq('test')]
    models = {'random_forest': prior.model('forest', CONFIGS['forest'][winners['forest']]),
              'decision_tree': prior.model('tree', CONFIGS['tree'][winners['tree']]),
              'majority_baseline': DummyClassifier(strategy='most_frequent')}
    scores = {}
    predictions = test[original.KEYS+FEATURES+['target_label', 'action']].copy()
    for name, estimator in models.items():
        estimator.fit(development[FEATURES], development.target_label)
        predictions[name] = estimator.predict(test[FEATURES])
        scores[name] = original.evaluate(test.target_label, predictions[name])
    predictions.to_csv(out/'test_predictions.csv', index=False)
    bundle = {'status': STATUS, 'rule_version': VERSION, 'features': FEATURES,
              'model': models['random_forest'], 'reference': reference}
    joblib.dump(bundle, out/'EXPERIMENT_ONLY_random_forest.joblib')
    restored = joblib.load(out/'EXPERIMENT_ONLY_random_forest.joblib')
    assert np.array_equal(restored['model'].predict(test[FEATURES]), predictions.random_forest)
    all_test = data.loc[data.split.eq('test')]
    guarded = predict_simulation(restored, all_test, assume_scenario=True)
    pd.concat([all_test[original.KEYS+['target_label', 'action']], guarded], axis=1).to_csv(
        out/'all_test_policy_outputs.csv', index=False)
    after = preservation_inventory()
    if before != after:
        raise original.DataError('Protected files changed during the run; investigate before accepting results.')
    original.write_json(out/'preservation_verification.json', {'unchanged': True, 'hashes': before})
    metrics = {'status': STATUS, 'all_rows': len(data), 'labelled_rows': len(labelled),
               'withheld_rows': len(data)-len(labelled), 'coverage': coverage, 'test': scores,
               'selected_configs': winners, 'action_counts': labelled.action.value_counts().to_dict(),
               'additional_withheld_vs_v1': int((data.candidate_direction.ne('') & data.target_label.eq('')).sum()),
               'all_test_guard_status': guarded.status.value_counts().to_dict(),
               'saved_model_roundtrip_verified': True, 'protected_files_unchanged': True,
               'versions': {'sklearn': sklearn.__version__, 'pandas': pd.__version__, 'numpy': np.__version__},
               'interpretation': 'Selective generated-rule agreement only; no evidence of appropriate advice. '
                                 'Action details are policy outputs, not RF predictions. No deployment.'}
    original.write_json(out/'metrics.json', metrics)
    original.write_json(out/'output_hashes.json', {p.name: original.sha256(p) for p in out.iterdir() if p.is_file()})
    print(json.dumps(metrics, indent=2))
    return metrics


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, default=original.ROOT/'ml/results/five_input_adjustment_v2')
    parser.add_argument('--acknowledge-unreviewed-simulation', action='store_true')
    args = parser.parse_args()
    run(args.output, args.acknowledge_unreviewed_simulation)
