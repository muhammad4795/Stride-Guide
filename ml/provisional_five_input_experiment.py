"""Isolated, unreviewed rule-imitation experiment, never exercise advice.

This does not bypass or modify original_pipeline's approval requirements.
Use --acknowledge-unreviewed-simulation to explicitly run this research scenario.
"""
from __future__ import annotations

import argparse
from datetime import datetime, timezone
import json
from pathlib import Path
import platform
import sys

import numpy as np
import pandas as pd

import original_pipeline as original

FEATURES = ['hours_sleep', 'stress_level', 'duration_minutes', 'intensity', 'avg_heart_rate']
NUMERIC = [name for name in FEATURES if name != 'intensity']
VERSION = 'five_input_provisional_v1'
CONFIG = {'sleep_cutoff': 7.0, 'high_stress_cutoff': 8.0, 'low_stress_ceiling': 3.0,
          'duration_upper_quantile': .75, 'hr_upper_quantile': .75,
          'short_duration_quantile': .50}
SCENARIO = (
    'Hypothetical adult runner, without illness/injury or other contraindications, '
    'already eligible for progression within a suitable plan. A next comparable session '
    'is assumed to repeat the recorded duration and intensity. Labels describe only '
    'a candidate duration direction, leaving intensity fixed; no adjustment amount '
    'or session date is prescribed. Sleep/stress are assumed available after the recorded '
    'session. None of these contextual assumptions is verified by the five inputs. '
    'This is a software simulation, not recommendations for the source participants.'
)
REASONS = {
    'R0': 'Missing, nonfinite or technically invalid input; no provisional label.',
    'R1': 'Short-sleep flag and high-stress flag; candidate duration reduction in the assumed scenario.',
    'R2': 'At least one sleep/stress flag together with a workload or population-relative HR flag.',
    'R3': 'No flags, Low intensity, low stress, and duration at/below training Low-intensity median; '
          'candidate progression ONLY under the assumed progression-eligible scenario.',
    'R4': 'No flags, but R3 not matched; candidate unchanged duration in the assumed suitable plan.',
    'R5': 'Remaining or conflicting flags; insufficient basis within this rule set; label withheld.',
}


def parse_features(frame):
    original.required_columns(frame, FEATURES, 'Five-input experiment')
    x = frame[FEATURES].copy()
    for name in NUMERIC:
        x[name] = pd.to_numeric(x[name], errors='coerce')
    valid = (np.isfinite(x[NUMERIC]).all(axis=1)
             & x.hours_sleep.between(0, 24) & x.stress_level.between(1, 10)
             & x.duration_minutes.gt(0) & x.avg_heart_rate.gt(0)
             & x.intensity.isin(original.INTENSITIES))
    return x, valid


def fit_reference(train, config=None):
    """Empirical cutoffs from training rows only; NOT physiological zones."""
    config = dict(CONFIG if config is None else config)
    if 'split' not in train or not train.split.eq('train').all():
        raise original.DataError('Reference estimation accepts training rows only.')
    x, valid = parse_features(train)
    if not valid.all():
        raise original.DataError('Invalid training input while estimating reference cutoffs.')
    cutoffs = {}
    for intensity in original.INTENSITIES:
        subset = x.loc[x.intensity.eq(intensity)]
        if len(subset) < 20:
            raise original.DataError(f'Need at least 20 training rows for {intensity} reference estimation.')
        cutoffs[intensity] = {
            'training_rows': len(subset),
            'duration_upper': float(subset.duration_minutes.quantile(config['duration_upper_quantile'])),
            'hr_upper': float(subset.avg_heart_rate.quantile(config['hr_upper_quantile'])),
            'short_duration': float(subset.duration_minutes.quantile(config['short_duration_quantile']))}
    return {'version': VERSION, 'config': config, 'by_intensity': cutoffs,
            'fit_partition': 'train', 'interpretation': 'Synthetic population distribution cutoffs, '
            'not personal baselines, HR zones, physiological overload or validated recovery limits.'}


def provisional_labels(frame, reference, *, assume_scenario=False):
    """Assign selective hypothetical labels. Scenario opt-in is mandatory."""
    if not assume_scenario:
        raise original.DataError('No verified plan/context. Explicit simulation assumption is required.')
    x, valid = parse_features(frame)
    config = reference['config']
    lookup = reference['by_intensity']
    duration_upper = x.intensity.map({k: v['duration_upper'] for k, v in lookup.items()})
    hr_upper = x.intensity.map({k: v['hr_upper'] for k, v in lookup.items()})
    short_duration = x.intensity.map({k: v['short_duration'] for k, v in lookup.items()})
    s = x.hours_sleep.lt(config['sleep_cutoff'])
    t = x.stress_level.ge(config['high_stress_cutoff'])
    w = x.intensity.eq('High') | x.duration_minutes.gt(duration_upper)
    h = x.avg_heart_rate.gt(hr_upper)
    clear = ~(s | t | w | h)
    masks = [~valid, valid & s & t, valid & (s | t) & (w | h),
             valid & clear & x.intensity.eq('Low')
             & x.stress_level.le(config['low_stress_ceiling']) & x.duration_minutes.le(short_duration),
             valid & clear]
    rule = pd.Series(np.select(masks, ['R0','R1','R2','R3','R4'], default='R5'), index=frame.index)
    label = rule.map({'R1': 'Reduce', 'R2': 'Reduce', 'R3': 'Increase', 'R4': 'Maintain'}).fillna('')
    result = pd.DataFrame({'provisional_label': label, 'matched_rule': rule,
                           'label_status': np.where(label.eq(''), 'withheld', 'provisional_unreviewed'),
                           'reason': rule.map(REASONS), 'S_short_sleep': s,
                           'T_high_stress': t, 'W_workload_proxy': w, 'H_population_hr_proxy': h},
                          index=frame.index)
    # Unknown values do not become a reassuring False flag.
    for flag in ['S_short_sleep','T_high_stress','W_workload_proxy','H_population_hr_proxy']:
        result[flag] = result[flag].astype('boolean').mask(~valid)
    return result


def model(kind, config):
    from sklearn.compose import ColumnTransformer
    from sklearn.ensemble import RandomForestClassifier
    from sklearn.tree import DecisionTreeClassifier
    from sklearn.preprocessing import OneHotEncoder
    from sklearn.pipeline import Pipeline
    pre = ColumnTransformer([('numeric', 'passthrough', NUMERIC),
                             ('intensity', OneHotEncoder(categories=[original.INTENSITIES],
                                                         handle_unknown='error'), ['intensity'])], remainder='drop')
    estimator = (RandomForestClassifier(n_estimators=200, n_jobs=2, random_state=42, **config)
                 if kind == 'forest' else DecisionTreeClassifier(random_state=42, **config))
    return Pipeline([('preprocess', pre), ('classifier', estimator)])


def sensitivity_on_training(train, baseline_reference):
    baseline = provisional_labels(train, baseline_reference, assume_scenario=True).provisional_label
    variants = [('sleep_6_5', 'sleep_cutoff', 6.5), ('sleep_7_5', 'sleep_cutoff', 7.5),
                ('high_stress_7', 'high_stress_cutoff', 7), ('high_stress_9', 'high_stress_cutoff', 9),
                ('duration_q70', 'duration_upper_quantile', .70),
                ('duration_q80', 'duration_upper_quantile', .80),
                ('hr_q70', 'hr_upper_quantile', .70), ('hr_q80', 'hr_upper_quantile', .80)]
    result = {}
    for name, key, value in variants:
        config = {**CONFIG, key: value}
        ref = fit_reference(train, config)
        alternative = provisional_labels(train, ref, assume_scenario=True).provisional_label
        both = baseline.ne('') & alternative.ne('')
        result[name] = {'changed_label_or_withholding_rows': int(baseline.ne(alternative).sum()),
                        'changed_label_or_withholding_fraction': float(baseline.ne(alternative).mean()),
                        'class_changes_among_both_labelled': int((both & baseline.ne(alternative)).sum()),
                        'counts_including_withheld': alternative.replace('', 'Withheld').value_counts().to_dict()}
    return result


def run(prepared, output, acknowledge=False):
    if not acknowledge:
        raise original.DataError('Pass --acknowledge-unreviewed-simulation to run hypothetical labels, not approved recommendations.')
    if Path(output).exists():
        raise original.DataError('Output exists. Use a new directory; previous results will not be overwritten.')
    all_data, source_manifest = original.load_prepared(prepared)
    # Drop fitness immediately: neither rule fitting nor the model receives it.
    data = all_data[['source_row', *original.KEYS, *FEATURES, 'split']].copy()
    train_inputs = data.loc[data.split.eq('train')]
    reference = fit_reference(train_inputs)
    labels = provisional_labels(data, reference, assume_scenario=True)
    data = pd.concat([data, labels], axis=1)
    data['rule_version'] = VERSION
    data['source_sha256'] = source_manifest['source_sha256']
    data['scenario_status'] = 'hypothetical_context_not_observed'
    # Deliberately use different field names/statuses from the approved ledger.
    data['expert_approved'] = False
    data['real_world_recommendation'] = ''
    labelled = data.loc[data.provisional_label.ne('')].copy()
    coverage = {}
    for name in ['train', 'validation', 'test']:
        total = data.loc[data.split.eq(name)]
        selected = labelled.loc[labelled.split.eq(name)]
        if set(selected.provisional_label) != set(original.CLASSES):
            raise original.DataError(f'{name} lacks one of the provisional classes. Do not force labels.')
        coverage[name] = {'all_rows': len(total), 'labelled_rows': len(selected),
                          'withheld_rows': len(total)-len(selected), 'labelled_fraction': len(selected)/len(total),
                          'participants_all': int(total.participant_id.nunique()),
                          'participants_labelled': int(selected.participant_id.nunique()),
                          'class_counts': selected.provisional_label.value_counts().to_dict(),
                          'rule_counts': total.matched_rule.value_counts().to_dict()}
    # Freeze the protocol and training-derived cutoffs before any model fitting.
    out = original.fresh_directory(output)
    original.write_json(out/'protocol.json', {
        'status': 'UNREVIEWED_SIMULATION_NOT_TRAINING_ADVICE', 'rule_version': VERSION,
        'features': FEATURES, 'scenario': SCENARIO, 'rules': REASONS,
        'reference': reference, 'source_manifest_sha256': original.sha256(Path(prepared)/'manifest.json'),
        'source_sha256': source_manifest['source_sha256'], 'script_sha256': original.sha256(__file__),
        'started_utc': datetime.now(timezone.utc).isoformat(),
        'selection': 'Highest validation macro F1 per model family; listed order breaks ties.',
        'test_policy': 'Score frozen selected models once; no label/rule tuning on test outcomes.',
        'citation_scope': 'References support background monitoring concepts, NOT these cutoffs or combined rules.',
        'references': ['https://aasm.org/advocacy/position-statements/adult-sleep-duration-health-advisory/',
                       'https://pubmed.ncbi.nlm.nih.gov/33144349/',
                       'https://pubmed.ncbi.nlm.nih.gov/28463642/',
                       'https://pubmed.ncbi.nlm.nih.gov/27535989/']})
    original.write_json(out/'training_label_sensitivity.json', sensitivity_on_training(train_inputs, reference))
    data.to_csv(out/'provisional_label_ledger.csv', index=False)
    labelled.to_csv(out/'provisional_training_dataset.csv', index=False)
    configs = {
        'forest': {'shallow': {'max_depth': 6, 'min_samples_leaf': 10},
                   'moderate': {'max_depth': 12, 'min_samples_leaf': 5},
                   'balanced': {'max_depth': 12, 'min_samples_leaf': 5, 'class_weight': 'balanced'}},
        'tree': {'compact': {'max_depth': 6, 'min_samples_leaf': 10},
                 'flexible': {'max_depth': 12, 'min_samples_leaf': 5}}}
    train = labelled.loc[labelled.split.eq('train')]
    val = labelled.loc[labelled.split.eq('validation')]
    test = labelled.loc[labelled.split.eq('test')]
    validation, winners = {}, {}
    for family, choices in configs.items():
        validation[family] = {}
        for name, config in choices.items():
            print(f'Fitting {family}/{name} on {len(train)} provisional training rows', flush=True)
            fitted = model(family, config).fit(train[FEATURES], train.provisional_label)
            validation[family][name] = original.evaluate(val.provisional_label, fitted.predict(val[FEATURES]))
        winners[family] = max(choices, key=lambda name: validation[family][name]['macro_f1'])
    original.write_json(out/'validation_selection.json', {'configs': configs, 'validation': validation, 'winners': winners})
    from sklearn.dummy import DummyClassifier
    import sklearn
    import joblib
    development = labelled.loc[~labelled.split.eq('test')]
    models = {'random_forest': model('forest', configs['forest'][winners['forest']]),
              'decision_tree': model('tree', configs['tree'][winners['tree']]),
              'majority_baseline': DummyClassifier(strategy='most_frequent'),
              'stratified_baseline': DummyClassifier(strategy='stratified', random_state=42)}
    scores = {}
    predictions = test[original.KEYS+FEATURES+['provisional_label','matched_rule']].copy()
    for name, fitted in models.items():
        print(f'Final fit and held-out evaluation: {name}', flush=True)
        fitted.fit(development[FEATURES], development.provisional_label)
        predictions[name] = fitted.predict(test[FEATURES])
        scores[name] = original.evaluate(test.provisional_label, predictions[name])
        pd.DataFrame(scores[name]['confusion_matrix'], index=original.CLASSES, columns=original.CLASSES).to_csv(
            out/f'{name}_confusion_matrix.csv', index_label='actual_provisional_label')
    # The generating rules are an oracle for their own labels, not independent evidence.
    oracle = provisional_labels(test, reference, assume_scenario=True).provisional_label
    scores['generating_rules_self_agreement'] = original.evaluate(test.provisional_label, oracle)
    predictions.to_csv(out/'test_predictions.csv', index=False)
    predictions.loc[predictions.random_forest.ne(predictions.provisional_label)].to_csv(out/'rf_disagreements.csv', index=False)
    bundle = {'status': 'EXPERIMENT_ONLY_NOT_FOR_USER_RECOMMENDATIONS', 'model': models['random_forest'],
              'features': FEATURES, 'reference': reference, 'scenario': SCENARIO,
              'rule_version': VERSION, 'source_sha256': source_manifest['source_sha256']}
    model_path = out/'EXPERIMENT_ONLY_random_forest.joblib'
    joblib.dump(bundle, model_path)
    restored = joblib.load(model_path)  # Only the locally created, trusted bundle.
    if not np.array_equal(restored['model'].predict(test[FEATURES]), predictions.random_forest):
        raise original.DataError('Saved-model round trip differs from recorded test predictions.')
    metrics = {'status': 'COMPLETED_UNREVIEWED_RULE_IMITATION', 'rule_version': VERSION, 'features': FEATURES,
               'coverage': coverage, 'selected_configs': winners, 'test': scores,
               'all_rows': len(data), 'labelled_rows': len(labelled), 'withheld_rows': len(data)-len(labelled),
               'class_counts': labelled.provisional_label.value_counts().to_dict(),
               'research_model_saved': True, 'deployment_authorised': False,
               'saved_model_roundtrip_verified': True,
               'interpretation': 'Metrics apply only to selectively labelled hypothetical cases. '
                                 'They measure rule imitation, not expert agreement, recovery prediction, '
                                 'training benefit, safety or wearable transfer.',
               'versions': {'python': platform.python_version(), 'numpy': np.__version__,
                            'pandas': pd.__version__, 'sklearn': sklearn.__version__, 'joblib': joblib.__version__}}
    original.write_json(out/'metrics.json', metrics)
    original.write_json(out/'output_hashes.json', {f.name: original.sha256(f) for f in out.iterdir() if f.is_file()})
    print(json.dumps({'labelled_rows': len(labelled), 'withheld_rows': len(data)-len(labelled),
                      'selected_configs': winners,
                      'test': {k: {'accuracy': v['accuracy'], 'macro_f1': v['macro_f1']} for k,v in scores.items()}}, indent=2))
    return metrics


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--prepared', type=Path, default=original.ROOT/'ml/results/original_preparation_v1')
    parser.add_argument('--output', type=Path, default=original.ROOT/'ml/results/provisional_five_input_v1')
    parser.add_argument('--acknowledge-unreviewed-simulation', action='store_true')
    args = parser.parse_args(argv)
    try:
        run(args.prepared, args.output, args.acknowledge_unreviewed_simulation)
    except (original.DataError, OSError) as exc:
        print(f'Cannot run experiment: {exc}', file=sys.stderr)
        return 2
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
