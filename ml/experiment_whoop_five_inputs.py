"""Five-input feasibility and bounded dataset diagnostics. No deployed model."""
import json
import hashlib
import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestRegressor
from sklearn.metrics import r2_score, mean_absolute_error
from sklearn.inspection import permutation_importance
from sklearn.pipeline import make_pipeline
from sklearn.impute import SimpleImputer
from experiment_whoop_three_inputs import ROOT, SOURCE, FEATURES, bands, metrics, model

OUT = ROOT / 'ml/results/whoop_five_inputs'


def clean_json(value):
    """Represent undefined correlations as JSON null, never nonstandard NaN."""
    if isinstance(value, dict):
        return {k: clean_json(v) for k, v in value.items()}
    if isinstance(value, list):
        return [clean_json(v) for v in value]
    if isinstance(value, float) and not np.isfinite(value):
        return None
    return value


def main():
    old = json.loads((ROOT / 'ml/results/whoop_three_inputs/metrics.json').read_text())
    assert hashlib.sha256(SOURCE.read_bytes()).hexdigest() == old['sha256']
    df = pd.read_csv(SOURCE, parse_dates=['date']).sort_values(['user_id', 'date']).reset_index(drop=True)
    assert not df.duplicated(['user_id', 'date']).any()
    df['workout_hr_valid'] = df.avg_heart_rate.where(df.workout_completed.eq(1))
    group = df.groupby('user_id', sort=False)
    df['previous_date'] = group.date.shift()
    df['previous_duration_minutes'] = group.activity_duration_min.shift()
    df['previous_workout_avg_hr'] = group.workout_hr_valid.shift()
    # Personal reference levels use prior observations only, not future rows.
    # Expanding warm-up within a trailing 28-observation window; first day excluded below.
    for col in ['hrv', 'resting_heart_rate']:
        assert df[col].gt(0).all() and df[col].notna().all()
        baseline = group[col].transform(lambda s: s.shift().rolling(28, min_periods=1).mean())
        df[col + '_deviation_pct'] = (df[col] / baseline - 1) * 100
    data = df.loc[(df.date - df.previous_date).eq(pd.Timedelta(days=1))].copy()
    assert len(data) == old['usable_rows']
    y = pd.Series(bands(data.recovery_score), index=data.index)
    splits = {k: data.user_id.isin(v['users']) for k, v in old['splits'].items()}
    train, val, test = [splits[k] for k in ['train', 'validation', 'test']]
    dev = train | val
    assert (train.astype(int) + val.astype(int) + test.astype(int)).eq(1).all()
    feature_sets = {
        'five_raw': FEATURES + ['hrv', 'resting_heart_rate'],
        'five_personal_deviations': FEATURES + ['hrv_deviation_pct', 'resting_heart_rate_deviation_pct'],
    }
    result = {'source_sha256': old['sha256'], 'versions': old['versions'],
              'split_note': 'Same user partitions as prior three-input experiment; test is a reused exploratory benchmark, not a fresh confirmatory holdout.',
              'feature_sets': feature_sets, 'validation': {}, 'test': {}, 'configs': old['configs']}
    candidates = {}
    for feature_name, cols in feature_sets.items():
        for config_name, config in old['configs'].items():
            key = feature_name + '__' + config_name
            print('Validation: ' + key, flush=True)
            estimator = model(config).fit(data.loc[train, cols], y[train])
            result['validation'][key] = metrics(y[val], estimator.predict(data.loc[val, cols]))
            candidates[key] = (cols, config)
    selected = max(candidates, key=lambda k: result['validation'][k]['macro_f1'])
    result['selected_by_validation_macro_f1'] = selected
    # Report the validation winner for each five-feature design, chosen before test evaluation.
    for name in feature_sets:
        key = max((k for k in candidates if k.startswith(name + '__')),
                  key=lambda k: result['validation'][k]['macro_f1'])
        cols, config = candidates[key]
        print('Test: ' + key, flush=True)
        fitted = model(config).fit(data.loc[dev, cols], y[dev])
        pred = fitted.predict(data.loc[test, cols])
        result['test'][name] = {'configuration': key, **metrics(y[test], pred)}
        if key == selected:
            perm = permutation_importance(fitted, data.loc[test, cols], y[test],
                                          scoring='f1_macro', n_repeats=3, random_state=42, n_jobs=2)
            result['permutation_importance_macro_f1_drop'] = dict(zip(cols, perm.importances_mean.tolist()))
            runner = data.loc[test, 'primary_sport'].eq('Running').to_numpy()
            result['running_subset'] = metrics(y[test].iloc[runner], pred[runner])
            cutoff = pd.Timestamp(old['temporal_check']['cutoff'])
            early = data.date.le(cutoff)
            temporal = model(config).fit(data.loc[early, cols], y[early])
            result['temporal_check'] = metrics(y[~early], temporal.predict(data.loc[~early, cols]))
    # Broader pre-workout numeric data: diagnostic only, outside the 3-5 feature scope.
    broad = ['sleep_hours', 'sleep_efficiency', 'light_sleep_hours', 'rem_sleep_hours',
             'deep_sleep_hours', 'wake_ups', 'time_to_fall_asleep_min', 'hrv',
             'resting_heart_rate', 'hrv_baseline', 'rhr_baseline', 'respiratory_rate',
             'skin_temp_deviation', 'age', 'weight_kg', 'height_cm',
             'hrv_deviation_pct', 'resting_heart_rate_deviation_pct',
             'previous_duration_minutes', 'previous_workout_avg_hr']
    assert 'recovery_score' not in broad
    print('Dataset diagnostic: broader pre-workout measurements', flush=True)
    diagnostic = model({'max_depth': None, 'min_samples_leaf': 5}).fit(data.loc[dev, broad], y[dev])
    result['broad_diagnostic'] = {'features': broad, **metrics(y[test], diagnostic.predict(data.loc[test, broad]))}
    reg = make_pipeline(SimpleImputer(strategy='constant', fill_value=-1),
                        RandomForestRegressor(n_estimators=150, min_samples_leaf=10, random_state=42, n_jobs=2))
    reg.fit(data.loc[dev, broad], data.loc[dev, 'recovery_score'])
    predicted_score = reg.predict(data.loc[test, broad])
    actual_score = data.loc[test, 'recovery_score']
    result['score_regression_diagnostic'] = {
        'r2': float(r2_score(actual_score, predicted_score)),
        'mae': float(mean_absolute_error(actual_score, predicted_score)),
        'training_mean_baseline_mae': float(mean_absolute_error(actual_score, np.full(len(actual_score), data.loc[dev, 'recovery_score'].mean()))),
    }
    result['pearson_correlations'] = data[broad + ['recovery_score']].corr()['recovery_score'].drop('recovery_score').to_dict()
    within = data[broad + ['recovery_score']] - data.groupby('user_id')[broad + ['recovery_score']].transform('mean')
    result['within_user_correlations'] = within.corr()['recovery_score'].drop('recovery_score').to_dict()
    result['constant_columns'] = [c for c in df if df[c].nunique(dropna=False) == 1]
    result['source_baseline_checks'] = {c: int(df.groupby('user_id')[c].nunique().max()) for c in ['hrv_baseline', 'rhr_baseline']}
    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / 'metrics.json').write_text(json.dumps(clean_json(result), indent=2, allow_nan=False), encoding='utf-8')
    print(json.dumps({k: result[k] for k in ['selected_by_validation_macro_f1', 'test', 'temporal_check', 'broad_diagnostic', 'score_regression_diagnostic']}, indent=2), flush=True)


if __name__ == '__main__':
    main()
