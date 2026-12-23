"""Exploratory synthetic WHOOP recovery-band classification; not a deployed model.

Run from any directory using the project's Python environment. Source CSV is read-only.
Outputs contain metrics and split membership, not a deployable model or recommendations.
"""
from pathlib import Path
import hashlib
import json
import platform

import numpy as np
import pandas as pd
import sklearn
from sklearn.dummy import DummyClassifier
from sklearn.ensemble import RandomForestClassifier
from sklearn.impute import SimpleImputer
from sklearn.metrics import accuracy_score, classification_report, confusion_matrix, f1_score
from sklearn.model_selection import GroupShuffleSplit
from sklearn.pipeline import make_pipeline

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'dataset/whoop_fitness_dataset_100k.csv'
OUT = ROOT / 'ml/results/whoop_three_inputs'
FEATURES = ['sleep_hours', 'previous_duration_minutes', 'previous_workout_avg_hr']
LABELS = ['Reduce', 'Maintain', 'Increase']
SEED = 42


def bands(scores):
    return np.select([scores < 34, scores < 67], ['Reduce', 'Maintain'], default='Increase')


def metrics(y, predictions):
    return {
        'rows': len(y),
        'accuracy': float(accuracy_score(y, predictions)),
        'macro_f1': float(f1_score(y, predictions, labels=LABELS, average='macro', zero_division=0)),
        'classification_report': classification_report(y, predictions, labels=LABELS, output_dict=True, zero_division=0),
        'confusion_matrix_true_rows_predicted_columns': confusion_matrix(y, predictions, labels=LABELS).tolist(),
        'predicted_counts': pd.Series(predictions).value_counts().to_dict(),
    }


def model(config):
    # -1 denotes unavailable workout HR, not a physiological measurement.
    # No extra missingness feature is added: the model still receives three inputs.
    return make_pipeline(SimpleImputer(strategy='constant', fill_value=-1),
                         RandomForestClassifier(n_estimators=200, random_state=SEED,
                                                n_jobs=2, **config))


def main():
    assert list(bands(np.array([0, 33.9, 34, 66.9, 67, 100]))) == [
        'Reduce', 'Reduce', 'Maintain', 'Maintain', 'Increase', 'Increase']
    df = pd.read_csv(SOURCE, parse_dates=['date']).sort_values(['user_id', 'date']).reset_index(drop=True)
    assert not df.duplicated(['user_id', 'date']).any(), 'Ambiguous user-date records'
    assert df[['sleep_hours', 'activity_duration_min', 'avg_heart_rate', 'recovery_score']].notna().all().all()
    assert df.recovery_score.between(0, 100).all()
    assert df.sleep_hours.between(0, 24).all()
    rest = df.workout_completed.eq(0)
    assert (df.loc[rest, ['activity_duration_min', 'avg_heart_rate']] == 0).all().all()
    assert (df.loc[~rest, ['activity_duration_min', 'avg_heart_rate']] > 0).all().all()
    df['workout_hr_valid'] = df.avg_heart_rate.where(~rest)
    by_user = df.groupby('user_id', sort=False)
    df['previous_date'] = by_user.date.shift(1)
    df['previous_duration_minutes'] = by_user.activity_duration_min.shift(1)
    df['previous_workout_avg_hr'] = by_user.workout_hr_valid.shift(1)
    consecutive = (df.date - df.previous_date).eq(pd.Timedelta(days=1))
    data = df.loc[consecutive].copy().reset_index(drop=True)
    data['target'] = bands(data.recovery_score)
    assert data.previous_duration_minutes.notna().all()
    assert data.previous_workout_avg_hr.isna().equals(data.previous_duration_minutes.eq(0))
    x, y = data[FEATURES], data.target
    development, test = next(GroupShuffleSplit(n_splits=1, test_size=.2, random_state=SEED)
                             .split(x, y, groups=data.user_id))
    train_rel, validation_rel = next(GroupShuffleSplit(n_splits=1, test_size=.25, random_state=SEED)
                                   .split(x.iloc[development], y.iloc[development], groups=data.user_id.iloc[development]))
    train, validation = development[train_rel], development[validation_rel]
    splits = {'train': train, 'validation': validation, 'test': test}
    users = {k: set(data.user_id.iloc[v]) for k, v in splits.items()}
    assert not (users['train'] & users['validation'] or users['train'] & users['test'] or users['validation'] & users['test'])
    configs = {
        'regularized': {'max_depth': 8, 'min_samples_leaf': 50},
        'regularized_balanced': {'max_depth': 8, 'min_samples_leaf': 50, 'class_weight': 'balanced'},
        'flexible': {'max_depth': None, 'min_samples_leaf': 5},
    }
    results = {
        'source': str(SOURCE), 'sha256': hashlib.sha256(SOURCE.read_bytes()).hexdigest(),
        'versions': {'python': platform.python_version(), 'pandas': pd.__version__, 'numpy': np.__version__, 'sklearn': sklearn.__version__},
        'seed': SEED, 'features': FEATURES, 'label_order': LABELS,
        'source_rows': len(df), 'usable_rows': len(data), 'excluded_no_previous_calendar_day': int((~consecutive).sum()),
        'previous_rest_days': int(data.previous_workout_avg_hr.isna().sum()),
        'label_counts': y.value_counts().to_dict(),
        'splits': {k: {'rows': len(v), 'users': sorted(users[k]), 'label_counts': y.iloc[v].value_counts().to_dict()} for k, v in splits.items()},
        'configs': configs, 'validation': {}, 'test': {},
    }
    for name, config in configs.items():
        print(f'Training validation candidate: {name}', flush=True)
        candidate = model(config).fit(x.iloc[train], y.iloc[train])
        results['validation'][name] = metrics(y.iloc[validation], candidate.predict(x.iloc[validation]))
    selected = max(configs, key=lambda name: results['validation'][name]['macro_f1'])
    results['selected_by_validation_macro_f1'] = selected
    print(f'Selected {selected}; evaluating untouched test users', flush=True)
    fitted = model(configs[selected]).fit(x.iloc[development], y.iloc[development])
    prediction = fitted.predict(x.iloc[test])
    results['test']['random_forest'] = metrics(y.iloc[test], prediction)
    for strategy in ['most_frequent', 'stratified']:
        baseline = make_pipeline(SimpleImputer(strategy='constant', fill_value=-1),
                                 DummyClassifier(strategy=strategy, random_state=SEED))
        baseline.fit(x.iloc[development], y.iloc[development])
        results['test'][strategy] = metrics(y.iloc[test], baseline.predict(x.iloc[test]))
    runner = data.primary_sport.iloc[test].eq('Running').to_numpy()
    results['running_test_users'] = int(data.iloc[test].loc[runner, 'user_id'].nunique())
    if runner.any():
        results['running_subset'] = metrics(y.iloc[test].iloc[runner], prediction[runner])
    # Secondary check: forecast later dates for already observed users.
    # Same selected parameters; no tuning against these results.
    cutoff = data.date.quantile(.8)
    early, late = data.date.le(cutoff), data.date.gt(cutoff)
    temporal_model = model(configs[selected]).fit(x.loc[early], y.loc[early])
    temporal_base = DummyClassifier(strategy='most_frequent').fit(x.loc[early], y.loc[early])
    results['temporal_check'] = {
        'cutoff': str(cutoff), 'train_rows': int(early.sum()),
        'random_forest': metrics(y.loc[late], temporal_model.predict(x.loc[late])),
        'most_frequent': metrics(y.loc[late], temporal_base.predict(x.loc[late])),
    }
    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / 'metrics.json').write_text(json.dumps(results, indent=2), encoding='utf-8')
    print(json.dumps({k: results[k] for k in ['selected_by_validation_macro_f1', 'test', 'running_subset', 'temporal_check']}, indent=2))


if __name__ == '__main__':
    main()
