"""Prepare original six-input data; train only with documented, reviewed labels.

No recommendation rules or clinical thresholds are implemented here.
Run `python ml/original_pipeline.py --help` from any directory.
"""
from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path
import platform
import sys

import numpy as np
import pandas as pd

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'dataset/health_fitness_dataset.csv'
FEATURES = ['hours_sleep', 'stress_level', 'duration_minutes', 'intensity',
            'avg_heart_rate', 'fitness_level']
NUMERIC = [f for f in FEATURES if f != 'intensity']
KEYS = ['participant_id', 'date']
CLASSES = ['Increase', 'Maintain', 'Reduce']
INTENSITIES = ['Low', 'Medium', 'High']
SEED = 42
# These cases have already informed rubric discussions: keep their participants
# out of validation/test, including their other dates.
PILOT_PARTICIPANTS = ['695','58','296','1896','2336','2452',
                      '2014','1068','938','521','2329','1547']
LABEL_FIELDS = ['source_sha256', *KEYS, 'label', 'review_status', 'label_origin',
                'rule_version', 'matched_rule', 'rationale', 'reviewer_ref',
                'reviewed_at', 'rule_label']


class DataError(ValueError):
    """Actionable validation failure; do not proceed to training."""


def sha256(path):
    h = hashlib.sha256()
    with Path(path).open('rb') as f:
        for block in iter(lambda: f.read(1024 * 1024), b''):
            h.update(block)
    return h.hexdigest()


def write_json(path, value):
    Path(path).write_text(json.dumps(value, indent=2, allow_nan=False), encoding='utf-8')


def required_columns(frame, columns, context):
    missing = sorted(set(columns) - set(frame.columns))
    if missing:
        raise DataError(f'{context}: missing columns {missing}')


def fresh_directory(path):
    path = Path(path).resolve()
    if path.exists():
        raise DataError(f'Output already exists: {path}. Choose a new directory; no files were overwritten.')
    path.mkdir(parents=True)
    return path


def valid_dates(values):
    return (values.str.fullmatch(r'\d{4}-\d{2}-\d{2}').fillna(False)
            & pd.to_datetime(values, format='%Y-%m-%d', errors='coerce').notna())


def check_features(frame):
    """Technical/source-scale checks only, not medical eligibility checks."""
    required_columns(frame, FEATURES, 'Features')
    reasons = pd.Series('', index=frame.index, dtype='str')
    parsed = frame.copy()

    def flag(mask, reason):
        reasons.loc[mask] = reasons.loc[mask] + reason + ';'

    for name in NUMERIC:
        parsed[name] = pd.to_numeric(frame[name], errors='coerce')
        flag(~np.isfinite(parsed[name]), f'{name}:missing_or_nonfinite')
    flag(~parsed.hours_sleep.between(0, 24), 'hours_sleep:outside_clock_bounds')
    flag(~parsed.stress_level.between(1, 10), 'stress_level:outside_recorded_scale')
    flag(parsed.duration_minutes.le(0), 'duration_minutes:not_positive')
    flag(parsed.avg_heart_rate.le(0), 'avg_heart_rate:not_positive')
    flag(parsed.fitness_level.lt(0), 'fitness_level:negative')
    flag(~frame.intensity.isin(INTENSITIES), 'intensity:missing_or_unknown')
    return parsed, reasons.str.rstrip(';')


def assign_splits(participants, forced_train=(), seed=SEED):
    ids = sorted(set(str(x) for x in participants))
    if len(ids) < 5:
        raise DataError('At least five distinct participants are required for three partitions.')
    heldout_count = max(1, int(np.ceil(len(ids) * .2)))
    train_count = len(ids) - 2 * heldout_count
    forced = sorted(set(forced_train) & set(ids))
    if len(forced) > train_count:
        raise DataError('Too many pilot participants for the training partition.')
    remaining = np.array(sorted(set(ids) - set(forced)), dtype=object)
    np.random.default_rng(seed).shuffle(remaining)
    n = train_count - len(forced)
    groups = {'train': forced + remaining[:n].tolist(),
              'validation': remaining[n:n + heldout_count].tolist(),
              'test': remaining[n + heldout_count:].tolist()}
    return pd.DataFrame([(person, split) for split, people in groups.items()
                         for person in people], columns=['participant_id', 'split']).sort_values('participant_id')


def prepare(source, output):
    source = Path(source).resolve()
    source_hash = sha256(source)
    raw = pd.read_csv(source, dtype=str, keep_default_na=False)
    required_columns(raw, ['activity_type', *KEYS, *FEATURES], 'Source')
    running = raw.loc[raw.activity_type.eq('Running')].copy()
    if running.empty:
        raise DataError('No exact Running records found.')
    running.insert(0, 'source_row', running.index + 2)
    parsed, reasons = check_features(running)
    bad_id = ~running.participant_id.str.fullmatch(r'[1-9]\d*').fillna(False)
    bad_date = ~valid_dates(running.date)
    ambiguous = running.duplicated(KEYS, keep=False)
    for mask, name in [(bad_id, 'invalid_participant_id'), (bad_date, 'invalid_date'),
                       (ambiguous, 'ambiguous_participant_date')]:
        reasons.loc[mask] += ';' + name
    reasons = reasons.str.strip(';')
    eligible = parsed.loc[reasons.eq(''), ['source_row', *KEYS, *FEATURES]].copy()
    if eligible.empty:
        raise DataError('No technically eligible records; resolve source issues before preparing splits.')
    eligible = eligible.sort_values(KEYS).reset_index(drop=True)
    splits = assign_splits(eligible.participant_id, PILOT_PARTICIPANTS)
    prepared = eligible.merge(splits, on='participant_id', how='left', validate='many_to_one')
    rejected = running.loc[reasons.ne(''), ['source_row', *KEYS, *FEATURES]].copy()
    rejected['issues'] = reasons.loc[reasons.ne('')]
    numeric_summary = {}
    for name in NUMERIC:
        s = pd.to_numeric(running[name], errors='coerce')
        s = s[np.isfinite(s)]
        numeric_summary[name] = ({'min': float(s.min()), 'max': float(s.max()),
                                  'median': float(s.median()), 'unique': int(s.nunique())}
                                 if len(s) else None)
    history = raw.loc[valid_dates(raw.date)].copy().sort_values(KEYS)
    history['fitness'] = pd.to_numeric(history.fitness_level, errors='coerce')
    history['fitness_change'] = history.groupby('participant_id').fitness.diff()
    changes = history.fitness_change.dropna()
    comparison = pd.DataFrame({'change': history.fitness_change,
                               'duration': pd.to_numeric(history.duration_minutes, errors='coerce')}).dropna()
    corr = comparison.change.corr(comparison.duration)
    audit = {
        'status': 'prepared_without_labels', 'source': str(source), 'source_sha256': source_hash,
        'source_rows': len(raw), 'source_columns': list(raw.columns),
        'source_exact_duplicate_rows_beyond_first': int(raw.duplicated().sum()),
        'running_rows': len(running), 'running_participants': int(running.participant_id.nunique()),
        'running_exact_duplicate_rows_beyond_first': int(running.drop(columns='source_row').duplicated().sum()),
        'ambiguous_running_key_rows': int(ambiguous.sum()),
        'missing_or_blank_running_values': {c: int(running[c].str.strip().eq('').sum()) for c in KEYS + FEATURES},
        'running_numeric_summary': numeric_summary,
        'running_intensity_counts': running.intensity.value_counts(dropna=False).to_dict(),
        'technically_eligible_rows': len(prepared), 'quarantined_rows': len(rejected),
        'split_counts': {s: {'rows': int(prepared.split.eq(s).sum()),
                             'participants': int(splits.split.eq(s).sum())}
                         for s in ['train', 'validation', 'test']},
        'fitness_history_all_activities': {
            'adjacent_observed_changes': len(changes), 'negative_changes': int(changes.lt(0).sum()),
            'change_correlation_with_current_duration': float(corr) if np.isfinite(corr) else None,
            'interpretation': 'Descriptive diagnostic, not a recovered generation formula or a fitness validation.'},
        'limitations': ['Technical eligibility is not recommendation eligibility.',
                       'Synthetic source; no recommendation labels or outcome validation.',
                       'Fitness formula and timing, stress anchors, intensity mapping remain unresolved.',
                       'Splits assess unseen participants, not future dates or Polar transfer.',
                       'Pilot-review participants are training-only; no target-based re-splitting.']}
    out = fresh_directory(output)
    prepared.to_csv(out / 'running_features.csv', index=False)
    splits.to_csv(out / 'participant_splits.csv', index=False)
    rejected.to_csv(out / 'quarantine.csv', index=False)
    ledger = prepared[KEYS].copy()
    ledger.insert(0, 'source_sha256', source_hash)
    for c in LABEL_FIELDS:
        if c not in ledger: ledger[c] = ''
    ledger['review_status'] = 'pending'
    ledger[LABEL_FIELDS].to_csv(out / 'labels_template.csv', index=False)
    write_json(out / 'audit.json', audit)
    approval = {'status': 'pending', 'source_sha256': source_hash,
                'features': FEATURES, 'rule_version': '', 'supervisor_review_ref': '',
                'expert_review_refs': [], 'rules_document_ref': '',
                'decision_timing': '', 'target_definition': '', 'training_reference': '',
                'population_and_exclusions': '', 'feature_definitions': {f: '' for f in FEATURES},
                'fitness_source_compatibility': '', 'approved_at': ''}
    write_json(out / 'approval_template.json', approval)
    names = ['running_features.csv', 'participant_splits.csv', 'quarantine.csv', 'audit.json']
    write_json(out / 'manifest.json', {
        'format_version': 1, 'source_sha256': source_hash, 'features': FEATURES,
        'seed': SEED, 'pilot_train_only': sorted(set(PILOT_PARTICIPANTS) & set(splits.participant_id)),
        'files': {name: sha256(out / name) for name in names},
        'versions': {'python': platform.python_version(), 'pandas': pd.__version__, 'numpy': np.__version__}})
    print(json.dumps({k: audit[k] for k in ['status', 'running_rows', 'technically_eligible_rows',
                                          'quarantined_rows', 'split_counts']}, indent=2))
    return audit


def load_prepared(directory):
    directory = Path(directory)
    manifest = json.loads((directory / 'manifest.json').read_text(encoding='utf-8'))
    if manifest.get('features') != FEATURES or manifest.get('format_version') != 1:
        raise DataError('Prepared manifest has an unsupported schema.')
    expected = {'running_features.csv', 'participant_splits.csv', 'quarantine.csv', 'audit.json'}
    if set(manifest.get('files', {})) != expected:
        raise DataError('Prepared manifest file inventory is invalid.')
    for name, digest in manifest['files'].items():
        if sha256(directory / name) != digest:
            raise DataError(f'Prepared file changed: {name}. Restore it or prepare a new version.')
    data = pd.read_csv(directory / 'running_features.csv', dtype=str, keep_default_na=False)
    required_columns(data, ['source_row', *KEYS, *FEATURES, 'split'], 'Prepared data')
    if data.duplicated(KEYS).any() or data.empty:
        raise DataError('Prepared data has duplicate keys or no records.')
    data, issues = check_features(data)
    if issues.ne('').any():
        raise DataError('Prepared features fail technical validation.')
    splits = pd.read_csv(directory / 'participant_splits.csv', dtype=str, keep_default_na=False)
    expected_splits = assign_splits(data.participant_id, PILOT_PARTICIPANTS)
    if not splits.sort_values('participant_id').reset_index(drop=True).equals(expected_splits.reset_index(drop=True)):
        raise DataError('Participant assignments differ from the fixed split protocol.')
    split_map = splits.set_index('participant_id')['split']
    if not data.split.equals(data.participant_id.map(split_map)):
        raise DataError('Record split differs from its participant split.')
    return data, manifest


def require_review(approval, manifest, base):
    if approval.get('status') != 'approved':
        raise DataError('Training blocked: the review record is pending. Obtain and document review first.')
    if approval.get('source_sha256') != manifest['source_sha256'] or approval.get('features') != FEATURES:
        raise DataError('Review record does not match this source and six-input schema.')
    for key in ['rule_version', 'decision_timing', 'target_definition', 'training_reference',
                'population_and_exclusions', 'fitness_source_compatibility']:
        if not isinstance(approval.get(key), str) or not approval[key].strip():
            raise DataError(f'Review record requires {key}.')
    defs = approval.get('feature_definitions', {})
    if set(defs) != set(FEATURES) or not all(isinstance(v, str) and v.strip() for v in defs.values()):
        raise DataError('Review record requires definitions for all six inputs.')
    if not valid_dates(pd.Series([str(approval.get('approved_at', ''))])).all():
        raise DataError('approved_at must be a valid YYYY-MM-DD date.')
    refs = approval.get('expert_review_refs')
    if not isinstance(refs, list) or not refs:
        raise DataError('At least one documented domain review is required; supervisor decides reviewer count.')
    evidence = refs + [approval.get('supervisor_review_ref'), approval.get('rules_document_ref')]
    hashes = {}
    for ref in evidence:
        if not isinstance(ref, str) or not ref.strip():
            raise DataError('Review evidence references must name local files.')
        path = Path(ref)
        path = path if path.is_absolute() else Path(base) / path
        if not path.is_file():
            raise DataError(f'Review evidence file not found: {ref}')
        hashes[ref] = sha256(path)
    return hashes


def validate_labels(data, ledger, approval, source_hash):
    required_columns(ledger, LABEL_FIELDS, 'Label ledger')
    ledger = ledger[LABEL_FIELDS].copy().fillna('')
    if ledger.duplicated(KEYS).any():
        raise DataError('Label ledger contains duplicate participant/date keys.')
    if ledger.empty or not ledger.source_sha256.eq(source_hash).all():
        raise DataError('Label ledger is empty or contains a different source hash.')
    joined = data.merge(ledger, on=KEYS, how='outer', validate='one_to_one', indicator=True)
    if not joined['_merge'].eq('both').all():
        raise DataError('Ledger must contain exactly the prepared keys, including unlabelled rows.')
    allowed_status = ['pending', 'approved', 'insufficient_information', 'rejected']
    if not joined.review_status.isin(allowed_status).all():
        raise DataError('Unknown review_status in label ledger.')
    approved = joined.review_status.eq('approved')
    if joined.loc[~approved, 'label'].ne('').any():
        raise DataError('Unapproved or insufficient-information rows must have a blank final label.')
    target = joined.loc[approved].copy()
    if target.empty:
        raise DataError('Training blocked: no approved recommendation labels exist.')
    if not target.label.isin(CLASSES).all():
        raise DataError('Approved labels must be Increase, Maintain or Reduce, not a missing-information class.')
    for name in ['rule_version', 'rationale', 'reviewer_ref', 'reviewed_at', 'label_origin']:
        if target[name].str.strip().eq('').any():
            raise DataError(f'Approved rows require {name}.')
    if not target.rule_version.eq(approval['rule_version']).all():
        raise DataError('Label rule version differs from the reviewed rule version.')
    if not valid_dates(target.reviewed_at).all():
        raise DataError('Label review dates must be valid YYYY-MM-DD dates.')
    if not target.label_origin.isin(['expert_reviewed_rule', 'manual_expert']).all():
        raise DataError('Unsupported label_origin.')
    rule_based = target.label_origin.eq('expert_reviewed_rule')
    if target.loc[rule_based, 'matched_rule'].str.strip().eq('').any():
        raise DataError('Rule-generated labels require a matched_rule.')
    if not target.loc[rule_based, 'rule_label'].eq(target.loc[rule_based, 'label']).all():
        raise DataError('Rule-generated final labels must match the recorded rule_label.')
    if not target.rule_label.isin(['', *CLASSES]).all():
        raise DataError('Unknown comparison rule_label.')
    for split in ['train', 'validation', 'test']:
        subset = target.loc[target.split.eq(split)]
        if set(subset.label) != set(CLASSES):
            raise DataError(f'{split} does not contain approved examples of all three classes. '
                            'Do not re-shuffle to improve scores; resolve label coverage with the supervisor.')
    return target, {'prepared_rows': len(data), 'approved_rows': len(target),
                    'excluded_by_status': joined.loc[~approved].review_status.value_counts().to_dict(),
                    'class_counts': {s: target.loc[target.split.eq(s)].label.value_counts().to_dict()
                                     for s in ['train', 'validation', 'test']}}


def reviewed_data(prepared, labels, review):
    data, manifest = load_prepared(prepared)
    review = Path(review)
    approval = json.loads(review.read_text(encoding='utf-8'))
    evidence_hashes = require_review(approval, manifest, review.parent)
    ledger = pd.read_csv(labels, dtype=str, keep_default_na=False)
    target, coverage = validate_labels(data, ledger, approval, manifest['source_sha256'])
    provenance = {'source_sha256': manifest['source_sha256'], 'labels_sha256': sha256(labels),
                  'approval_sha256': sha256(review), 'manifest_sha256': sha256(Path(prepared)/'manifest.json'),
                  'review_evidence_sha256': evidence_hashes, 'rule_version': approval['rule_version']}
    return target, coverage, provenance


def build_model(config):
    from sklearn.compose import ColumnTransformer
    from sklearn.ensemble import RandomForestClassifier
    from sklearn.pipeline import Pipeline
    from sklearn.preprocessing import OneHotEncoder
    pre = ColumnTransformer([('numeric', 'passthrough', NUMERIC),
                             ('intensity', OneHotEncoder(categories=[INTENSITIES],
                                                         handle_unknown='error'), ['intensity'])],
                            remainder='drop')
    return Pipeline([('preprocess', pre), ('forest', RandomForestClassifier(
        n_estimators=200, random_state=SEED, n_jobs=2, **config))])


def evaluate(y, predicted):
    from sklearn.metrics import accuracy_score, classification_report, confusion_matrix, f1_score
    return {'rows': len(y), 'accuracy': float(accuracy_score(y, predicted)),
            'macro_f1': float(f1_score(y, predicted, labels=CLASSES, average='macro', zero_division=0)),
            'class_order': CLASSES, 'confusion_matrix': confusion_matrix(y, predicted, labels=CLASSES).tolist(),
            'per_class': classification_report(y, predicted, labels=CLASSES, output_dict=True, zero_division=0)}


def run_experiment(data, configs=None):
    """Only called after review validation, or by explicitly artificial unit tests."""
    from sklearn.dummy import DummyClassifier
    configs = configs or {'shallow': {'max_depth': 6, 'min_samples_leaf': 10},
                          'moderate': {'max_depth': 12, 'min_samples_leaf': 5},
                          'balanced': {'max_depth': 12, 'min_samples_leaf': 5, 'class_weight': 'balanced'}}
    train = data.loc[data.split.eq('train')]
    val = data.loc[data.split.eq('validation')]
    test = data.loc[data.split.eq('test')]
    validations = {}
    for name, config in configs.items():
        model = build_model(config).fit(train[FEATURES], train.label)
        validations[name] = evaluate(val.label, model.predict(val[FEATURES]))
    winner = max(configs, key=lambda name: validations[name]['macro_f1'])
    development = data.loc[~data.split.eq('test')]
    models = {'random_forest': build_model(configs[winner]),
              'majority_baseline': DummyClassifier(strategy='most_frequent'),
              'stratified_baseline': DummyClassifier(strategy='stratified', random_state=SEED)}
    scores = {}
    predictions = test[KEYS + ['label', 'label_origin', 'rule_label']].copy()
    for name, model in models.items():
        model.fit(development[FEATURES], development.label)
        predictions[name] = model.predict(test[FEATURES])
        scores[name] = evaluate(test.label, predictions[name])
    comparable = test.rule_label.isin(CLASSES)
    rule_comparison = ({'rows_without_rule_label': int((~comparable).sum()),
                        **evaluate(test.loc[comparable, 'label'], test.loc[comparable, 'rule_label'])}
                       if comparable.any() else {'status': 'no_comparison_rule_labels'})
    by_origin = {origin: {name: evaluate(group.label, group[name]) for name in models}
                 for origin, group in predictions.groupby('label_origin')}
    return {'configs': configs, 'selection': 'highest validation macro F1; first configuration breaks ties',
            'selected': winner, 'validation': validations, 'test': scores,
            'test_by_label_origin': by_origin,
            'rule_comparison': rule_comparison,
            'interpretation': 'Rule-generated targets measure imitation. Rule agreement is tautological '
                              'when the same rules generate the targets. No real-runner efficacy is established.'}, predictions


def train(prepared, labels, review, output):
    data, coverage, provenance = reviewed_data(prepared, labels, review)
    # A fresh result directory prevents accidentally overwriting a prior test run.
    if Path(output).exists():
        raise DataError('Result directory already exists; previous results will not be overwritten.')
    import sklearn
    result, predictions = run_experiment(data)
    out = fresh_directory(output)
    result.update({'coverage': coverage, 'provenance': provenance, 'features': FEATURES, 'seed': SEED,
                   'versions': {'python': platform.python_version(), 'numpy': np.__version__,
                                'pandas': pd.__version__, 'sklearn': sklearn.__version__},
                   'deployment_model_saved': False})
    write_json(out / 'metrics.json', result)
    predictions.to_csv(out / 'test_predictions.csv', index=False)
    for name, score in result['test'].items():
        pd.DataFrame(score['confusion_matrix'], index=CLASSES, columns=CLASSES).to_csv(
            out / f'{name}_confusion_matrix.csv', index_label='actual_label')
    print(json.dumps({'selected': result['selected'], 'test': result['test']}, indent=2))


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    prep = commands.add_parser('prepare', help='Audit and prepare features; create no labels or model.')
    prep.add_argument('--source', type=Path, default=SOURCE)
    prep.add_argument('--output', type=Path, default=ROOT/'ml/results/original_preparation_v1')
    for name in ['validate', 'train']:
        sub = commands.add_parser(name)
        sub.add_argument('--prepared', type=Path, required=True)
        sub.add_argument('--labels', type=Path, required=True)
        sub.add_argument('--review', type=Path, required=True)
        if name == 'train': sub.add_argument('--output', type=Path, required=True)
    args = parser.parse_args(argv)
    try:
        if args.command == 'prepare': prepare(args.source, args.output)
        elif args.command == 'validate':
            _, coverage, _ = reviewed_data(args.prepared, args.labels, args.review)
            print(json.dumps(coverage, indent=2))
        else: train(args.prepared, args.labels, args.review, args.output)
    except (DataError, OSError, json.JSONDecodeError) as exc:
        print(f'Cannot proceed: {exc}', file=sys.stderr)
        return 2
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
