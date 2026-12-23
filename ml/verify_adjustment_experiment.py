"""Independent scalar replay and artifact checks for adjustment v2."""
import json

import pandas as pd

import original_pipeline as original
import adjustment_five_input_experiment as experiment


def scalar(row, refs):
    # Deliberately does not call the vectorised label generator or v1 labeller.
    r = refs['by_intensity'][row.intensity]
    c = refs['config']
    s = row.hours_sleep < c['sleep_cutoff']
    t = row.stress_level >= c['high_stress_cutoff']
    d = row.duration_minutes > r['duration_upper']
    k = row.intensity == 'High'
    h = row.avg_heart_rate > r['hr_upper']
    if s and t:
        direction, rule = 'Reduce', 'R1'
    elif (s or t) and (d or k or h):
        direction, rule = 'Reduce', 'R2'
    elif not any([s, t, d, k, h]):
        if row.intensity == 'Low' and row.stress_level <= c['low_stress_ceiling'] and row.duration_minutes <= r['short_duration']:
            direction, rule = 'Increase', 'R3'
        else:
            direction, rule = 'Maintain', 'R4'
    else:
        return '', '', 'R5', 'A5'
    if direction == 'Increase':
        return direction, 'Increase_duration', rule, 'I-D'
    if direction == 'Maintain':
        return direction, 'Maintain_both', rule, 'M'
    if row.intensity == 'Low' and h:
        return '', '', rule, 'A0'
    if d and (k or h) and row.intensity in ['Medium', 'High']:
        return direction, 'Reduce_both', rule, 'A1'
    if not d and (k or h) and row.intensity in ['Medium', 'High']:
        return direction, 'Reduce_intensity', rule, 'A2'
    if d and not k and not h:
        return direction, 'Reduce_duration', rule, 'A3'
    if rule == 'R1' and not any([d, k, h]):
        return direction, 'Reduce_duration', rule, 'A4'
    return '', '', rule, 'A5'


def verify():
    out = original.ROOT/'ml/results/five_input_adjustment_v2'
    protocol = json.loads((out/'protocol.json').read_text())
    hashes = json.loads((out/'output_hashes.json').read_text())
    assert all(original.sha256(out/name) == digest for name, digest in hashes.items())
    ledger = pd.read_csv(out/'generated_label_ledger.csv', keep_default_na=False,
                         dtype={'participant_id': str, 'source_row': str})
    prepared, _ = original.load_prepared(original.ROOT/'ml/results/original_preparation_v1')
    assert list(ledger.columns).count('fitness_level') == 0
    pd.testing.assert_frame_equal(ledger[['source_row', *original.KEYS, *experiment.FEATURES, 'split']],
                                  prepared[['source_row', *original.KEYS, *experiment.FEATURES, 'split']],
                                  check_dtype=False)
    assert ledger.groupby('participant_id').split.nunique().max() == 1
    assert set(protocol['features']) == set(experiment.FEATURES)
    train = ledger.loc[ledger.split.eq('train')]
    for intensity, ref in protocol['reference']['by_intensity'].items():
        subset = train.loc[train.intensity.eq(intensity)]
        assert subset.duration_minutes.quantile(.75) == ref['duration_upper']
        assert subset.avg_heart_rate.quantile(.75) == ref['hr_upper']
        assert subset.duration_minutes.quantile(.5) == ref['short_duration']
    for row in ledger.itertuples(index=False):
        assert scalar(row, protocol['reference']) == (row.target_label, row.action, row.matched_rule, row.detail_rule)
    selected = pd.read_csv(out/'generated_training_dataset.csv', keep_default_na=False,
                           dtype={'participant_id': str, 'source_row': str})
    pd.testing.assert_frame_equal(selected, ledger.loc[ledger.target_label.ne('')].reset_index(drop=True))
    predictions = pd.read_csv(out/'test_predictions.csv')
    metrics = json.loads((out/'metrics.json').read_text())
    for name in ['random_forest', 'decision_tree', 'majority_baseline']:
        assert original.evaluate(predictions.target_label, predictions[name]) == metrics['test'][name]
    guard = pd.read_csv(out/'all_test_policy_outputs.csv', keep_default_na=False)
    assert len(guard) == len(ledger.loc[ledger.split.eq('test')])
    assert guard.loc[guard.target_label.eq(''), 'returned_action'].eq('').all()
    emitted = guard.returned_action.ne('')
    assert guard.loc[emitted, 'returned_direction'].eq(guard.loc[emitted, 'target_label']).all()
    assert guard.loc[emitted, 'returned_action'].eq(guard.loc[emitted, 'action']).all()
    preserved = json.loads((out/'preservation_verification.json').read_text())
    assert all(original.sha256(original.ROOT/name) == digest for name, digest in preserved['hashes'].items())
    result = {'passed': True, 'scalar_replay_rows': len(ledger), 'training_rows': len(selected),
              'participant_disjoint': True, 'training_only_references': True,
              'artifacts_match_hashes': True, 'protected_files_unchanged': True,
              'metrics_independently_recomputed': True, 'guard_verified_on_all_test_rows': len(guard)}
    original.write_json(out/'independent_verification.json', result)
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    verify()
