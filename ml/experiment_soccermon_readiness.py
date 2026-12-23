"""Exploratory four-input prediction of reported readiness, not training advice."""
from pathlib import Path
import hashlib
import json
import platform
import numpy as np
import pandas as pd
import sklearn
from sklearn.ensemble import RandomForestRegressor
from sklearn.linear_model import Ridge
from sklearn.dummy import DummyRegressor
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.model_selection import GroupShuffleSplit
from sklearn.pipeline import make_pipeline
from sklearn.preprocessing import StandardScaler

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'dataset/subjective dataset/wellness'
OUT = ROOT / 'ml/results/soccermon_readiness'
FEATURES = ['sleep_duration', 'fatigue', 'soreness', 'stress']
SEED = 42


def evaluate(y, pred):
    y, pred = np.asarray(y), np.asarray(pred)
    return {'rows': len(y), 'mae': float(mean_absolute_error(y, pred)),
            'rmse': float(np.sqrt(mean_squared_error(y, pred))),
            'r2': float(r2_score(y, pred)),
            'within_one_point': float((np.abs(y-pred) <= 1).mean()),
            'by_actual_score': {str(int(s)): {'rows': int((y == s).sum()),
                'mae': float(np.abs(y[y == s]-pred[y == s]).mean()),
                'mean_prediction': float(pred[y == s].mean())} for s in np.unique(y)}}


def forest(config):
    return RandomForestRegressor(n_estimators=200, random_state=SEED, n_jobs=2, **config)


def main():
    frames, hashes = [], {}
    for name in FEATURES + ['readiness']:
        path = SOURCE / (name + '.csv')
        hashes[path.name] = hashlib.sha256(path.read_bytes()).hexdigest()
        wide = pd.read_csv(path)
        wide = wide.rename(columns={wide.columns[0]: 'date'})
        wide.date = pd.to_datetime(wide.date, format='%d.%m.%Y')
        long = wide.melt(id_vars='date', var_name='athlete', value_name=name)
        assert not long.duplicated(['date', 'athlete']).any()
        frames.append(long.set_index(['date', 'athlete']))
    all_data = pd.concat(frames, axis=1).reset_index()
    data = all_data.dropna(subset=FEATURES + ['readiness']).sort_values(['athlete', 'date']).reset_index(drop=True)
    assert len(data) == 16943
    assert data.readiness.between(1, 10).all()
    assert data[FEATURES[1:]].ge(1).all().all() and data[FEATURES[1:]].le(5).all().all()
    x, y = data[FEATURES], data.readiness
    dev, test = next(GroupShuffleSplit(n_splits=1, test_size=.2, random_state=SEED).split(x, y, data.athlete))
    tr, va = next(GroupShuffleSplit(n_splits=1, test_size=.25, random_state=SEED).split(x.iloc[dev], y.iloc[dev], data.athlete.iloc[dev]))
    train, val = dev[tr], dev[va]
    splits = {'train': train, 'validation': val, 'test': test}
    user_sets = {k: set(data.athlete.iloc[v]) for k,v in splits.items()}
    assert not (user_sets['train'] & user_sets['validation'] or user_sets['train'] & user_sets['test'] or user_sets['validation'] & user_sets['test'])
    configs = {'shallow': {'max_depth': 5, 'min_samples_leaf': 30},
               'moderate': {'max_depth': 10, 'min_samples_leaf': 10},
               'flexible': {'max_depth': None, 'min_samples_leaf': 5}}
    results = {'versions': {'python': platform.python_version(), 'pandas': pd.__version__, 'sklearn': sklearn.__version__},
        'hashes': hashes, 'features': FEATURES, 'target': 'Same-day reported readiness (1-10)',
        'rows': len(data), 'seed': SEED, 'configs': configs,
        'splits': {k: {'rows': len(v), 'athletes': sorted(user_sets[k])} for k,v in splits.items()},
        'validation': {}, 'test': {}}
    for name, config in configs.items():
        print('Validation: ' + name, flush=True)
        fitted = forest(config).fit(x.iloc[train], y.iloc[train])
        results['validation'][name] = evaluate(y.iloc[val], fitted.predict(x.iloc[val]))
    winner = min(configs, key=lambda k: results['validation'][k]['mae'])
    results['selected_by_validation_mae'] = winner
    models = {'random_forest': forest(configs[winner]),
              'ridge': make_pipeline(StandardScaler(), Ridge(alpha=1.0)),
              'mean_baseline': DummyRegressor(strategy='mean'),
              'median_baseline': DummyRegressor(strategy='median')}
    for name, fitted in models.items():
        fitted.fit(x.iloc[dev], y.iloc[dev])
        results['test'][name] = evaluate(y.iloc[test], fitted.predict(x.iloc[test]))
    # Secondary chronological and cross-team checks; no parameter retuning.
    results['secondary_checks'] = {}
    masks = {'later_dates': (data.date.dt.year.eq(2020), data.date.dt.year.eq(2021)),
             'TeamA_to_TeamB': (data.athlete.str.startswith('TeamA-'), data.athlete.str.startswith('TeamB-')),
             'TeamB_to_TeamA': (data.athlete.str.startswith('TeamB-'), data.athlete.str.startswith('TeamA-'))}
    for name, (earlier, later) in masks.items():
        print('Secondary: ' + name, flush=True)
        rf = forest(configs[winner]).fit(x.loc[earlier], y.loc[earlier])
        base = DummyRegressor(strategy='median').fit(x.loc[earlier], y.loc[earlier])
        results['secondary_checks'][name] = {'train_rows': int(earlier.sum()),
            'random_forest': evaluate(y.loc[later], rf.predict(x.loc[later])),
            'median_baseline': evaluate(y.loc[later], base.predict(x.loc[later]))}
    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / 'metrics.json').write_text(json.dumps(results, indent=2, allow_nan=False), encoding='utf-8')
    print(json.dumps({'winner': winner, 'test': results['test'],
                      'secondary': {k: {m: r[m]['mae'] for m in ['random_forest','median_baseline']} for k,r in results['secondary_checks'].items()}}, indent=2))


if __name__ == '__main__':
    main()
