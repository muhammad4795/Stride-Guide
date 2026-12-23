"""Artificial fixtures test software behaviour, never recommendation quality."""
import contextlib
import copy
import io
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import original_pipeline as p


def fixture():
    # Arbitrary labels only exercise all branches of the software interface.
    rows = []
    for person in range(1, 31):
        for day, label in enumerate(p.CLASSES, 1):
            rows.append({'participant_id': str(person), 'date': f'2024-01-{day:02}',
                         'hours_sleep': str(5 + day), 'stress_level': str(day),
                         'duration_minutes': str(20 + day), 'intensity': p.INTENSITIES[day-1],
                         'avg_heart_rate': str(100 + day), 'fitness_level': str(day / 10),
                         'activity_type': 'Running', 'fixture_label': label})
    frame = pd.DataFrame(rows)
    return frame.merge(p.assign_splits(frame.participant_id), on='participant_id', validate='many_to_one')


def ledger_for(frame):
    ledger = frame[p.KEYS].copy()
    for c in p.LABEL_FIELDS:
        if c not in ledger: ledger[c] = ''
    ledger['source_sha256'] = 'a'*64
    ledger['label'] = frame.fixture_label.values
    ledger['review_status'] = 'approved'
    ledger['label_origin'] = 'expert_reviewed_rule'
    ledger['rule_version'] = 'TEST_ONLY'
    ledger['matched_rule'] = 'ARTIFICIAL_FIXTURE'
    ledger['rationale'] = 'Software test only; not training advice or expert approval.'
    ledger['reviewer_ref'] = 'TEST_ONLY'
    ledger['reviewed_at'] = '2026-09-13'
    ledger['rule_label'] = ledger.label
    return ledger[p.LABEL_FIELDS]


class ValidationTests(unittest.TestCase):
    def setUp(self):
        self.data = fixture()
        self.ledger = ledger_for(self.data)
        self.review = {'rule_version': 'TEST_ONLY'}

    def validate(self, ledger=None):
        return p.validate_labels(self.data, self.ledger if ledger is None else ledger,
                                 self.review, 'a'*64)

    def test_feature_schema_is_exactly_original_six(self):
        self.assertEqual(len(p.FEATURES), 6)
        self.assertNotIn('participant_id', p.FEATURES)
        self.assertNotIn('date', p.FEATURES)
        self.assertNotIn('label', p.FEATURES)

    def test_split_reproducible_order_independent_disjoint(self):
        ids = self.data.participant_id
        a = p.assign_splits(ids, forced_train=['1'])
        b = p.assign_splits(ids.iloc[::-1], forced_train=['1'])
        pd.testing.assert_frame_equal(a, b)
        self.assertFalse(a.participant_id.duplicated().any())
        self.assertEqual(set(a.split), {'train', 'validation', 'test'})
        self.assertEqual(a.loc[a.participant_id.eq('1'), 'split'].item(), 'train')

    def test_small_participant_pool_refused(self):
        with self.assertRaises(p.DataError): p.assign_splits(['1','2','3'])

    def test_missing_and_nonfinite_values_are_not_imputed(self):
        for value in ['', 'NaN', 'inf', '-inf', 'unknown']:
            with self.subTest(value=value):
                x = self.data.copy(); x.loc[0, 'hours_sleep'] = value
                _, issues = p.check_features(x)
                self.assertNotEqual(issues.iloc[0], '')

    def test_bad_category_and_technical_bounds(self):
        for field, value in [('intensity','Extreme'), ('duration_minutes','0'),
                             ('avg_heart_rate','-1'), ('stress_level','11'),
                             ('fitness_level','-0.1'), ('hours_sleep','25')]:
            with self.subTest(field=field):
                x = self.data.copy(); x.loc[0, field] = value
                _, issues = p.check_features(x)
                self.assertNotEqual(issues.iloc[0], '')

    def test_no_invented_medical_upper_hr_limit(self):
        x = self.data.copy(); x.loc[0,'avg_heart_rate']='205'
        _, issues=p.check_features(x)
        self.assertEqual(issues.iloc[0], '')

    def test_dates_strict(self):
        self.assertEqual(p.valid_dates(pd.Series(['2024-02-29','2024-02-30','1/2/24',''])).tolist(),
                         [True, False, False, False])

    def test_approved_ledger_passes_and_can_be_reordered(self):
        target, coverage = self.validate(self.ledger.iloc[::-1])
        self.assertEqual(len(target), len(self.data))
        self.assertEqual(coverage['approved_rows'], 90)

    def test_duplicate_unknown_or_missing_keys_refused(self):
        for ledger in [pd.concat([self.ledger, self.ledger.iloc[[0]]]), self.ledger.iloc[1:]]:
            with self.assertRaises(p.DataError): self.validate(ledger)
        altered=self.ledger.copy();altered.loc[0,'participant_id']='999'
        with self.assertRaises(p.DataError):self.validate(altered)

    def test_source_hash_mismatch_refused(self):
        self.ledger.loc[0,'source_sha256']='b'*64
        with self.assertRaises(p.DataError):self.validate()

    def test_pending_or_insufficient_labels_never_become_targets(self):
        self.ledger.loc[0, 'review_status']='insufficient_information'
        with self.assertRaises(p.DataError):self.validate()
        self.ledger.loc[0,'label']=''
        target, coverage=self.validate()
        self.assertEqual(len(target),89)
        self.assertEqual(coverage['excluded_by_status'],{'insufficient_information':1})

    def test_no_approved_labels_blocks_training(self):
        self.ledger['review_status']='pending';self.ledger['label']=''
        with self.assertRaisesRegex(p.DataError,'no approved'):self.validate()

    def test_invalid_class_rejected(self):
        self.ledger.loc[0,'label']='Insufficient information'
        with self.assertRaises(p.DataError):self.validate()

    def test_all_provenance_fields_required(self):
        for field in ['rule_version','matched_rule','rationale','reviewer_ref','reviewed_at','label_origin']:
            x=self.ledger.copy();x.loc[0,field]=''
            with self.subTest(field=field),self.assertRaises(p.DataError):self.validate(x)

    def test_rule_version_and_rule_label_consistency(self):
        for field,value in [('rule_version','wrong'),('rule_label','Reduce'),('reviewed_at','2026-99-01')]:
            x=self.ledger.copy();x.loc[0,field]=value
            with self.subTest(field=field),self.assertRaises(p.DataError):self.validate(x)

    def test_missing_class_in_test_is_not_silently_scored(self):
        x=self.ledger.copy()
        mask=self.data.split.eq('test') & self.data.fixture_label.eq('Reduce')
        x.loc[mask,'review_status']='pending';x.loc[mask,'label']=''
        with self.assertRaisesRegex(p.DataError,'test does not contain'):self.validate(x)

    def test_pending_approval_refused(self):
        with self.assertRaisesRegex(p.DataError,'pending'):
            p.require_review({'status':'pending'}, {}, Path('.'))

    def test_documented_review_structure(self):
        with tempfile.TemporaryDirectory() as tmp:
            evidence=Path(tmp)/'TEST_ONLY.txt'
            evidence.write_text('Artificial test fixture, not an approval.',encoding='utf-8')
            review={'status':'approved','source_sha256':'a'*64,'features':p.FEATURES,
                    'rule_version':'TEST_ONLY','decision_timing':'test','target_definition':'test',
                    'training_reference':'test','population_and_exclusions':'test',
                    'fitness_source_compatibility':'test','feature_definitions':{f:'test' for f in p.FEATURES},
                    'approved_at':'2026-09-13','expert_review_refs':['TEST_ONLY.txt'],
                    'supervisor_review_ref':'TEST_ONLY.txt','rules_document_ref':'TEST_ONLY.txt'}
            hashes=p.require_review(review,{'source_sha256':'a'*64},tmp)
            self.assertEqual(hashes['TEST_ONLY.txt'],p.sha256(evidence))
            bad=copy.deepcopy(review);bad['feature_definitions']['fitness_level']=''
            with self.assertRaises(p.DataError):p.require_review(bad,{'source_sha256':'a'*64},tmp)
            bad=copy.deepcopy(review);bad['expert_review_refs']=['missing.txt']
            with self.assertRaises(p.DataError):p.require_review(bad,{'source_sha256':'a'*64},tmp)


class IntegrationTests(unittest.TestCase):
    def test_training_outputs_with_temporary_artificial_review(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp); source=root/'fixture.csv'; prepared=root/'prepared'
            raw=fixture().drop(columns=['split','fixture_label'])
            raw.to_csv(source,index=False)
            with contextlib.redirect_stdout(io.StringIO()):p.prepare(source,prepared)
            data,manifest=p.load_prepared(prepared)
            # Entire fixture and documentation are disposable software tests.
            data['fixture_label']=data.date.map({'2024-01-01':'Increase',
                                                 '2024-01-02':'Maintain','2024-01-03':'Reduce'})
            ledger=ledger_for(data);ledger['source_sha256']=manifest['source_sha256']
            ledger.to_csv(root/'labels.csv',index=False)
            evidence=root/'TEST_ONLY.txt';evidence.write_text('Not a real approval.',encoding='utf-8')
            approval=json.loads((prepared/'approval_template.json').read_text())
            approval.update(status='approved',rule_version='TEST_ONLY',approved_at='2026-09-13',
                            expert_review_refs=['TEST_ONLY.txt'],supervisor_review_ref='TEST_ONLY.txt',
                            rules_document_ref='TEST_ONLY.txt')
            for name in ['decision_timing','target_definition','training_reference',
                         'population_and_exclusions','fitness_source_compatibility']:
                approval[name]='Artificial software fixture only.'
            approval['feature_definitions']={f:'Artificial test definition' for f in p.FEATURES}
            p.write_json(root/'review.json',approval)
            with contextlib.redirect_stdout(io.StringIO()):
                p.train(prepared,root/'labels.csv',root/'review.json',root/'results')
            metrics=json.loads((root/'results/metrics.json').read_text())
            self.assertFalse(metrics['deployment_model_saved'])
            self.assertEqual(metrics['features'],p.FEATURES)
            self.assertEqual(metrics['provenance']['source_sha256'],manifest['source_sha256'])
            self.assertEqual(set(metrics['test_by_label_origin']),{'expert_reviewed_rule'})
            self.assertEqual(len(list((root/'results').glob('*confusion_matrix.csv'))),3)
            self.assertTrue((root/'results/test_predictions.csv').is_file())
            with self.assertRaises(p.DataError):
                p.train(prepared,root/'labels.csv',root/'review.json',root/'results')

    def test_prepare_preserves_source_and_refuses_overwrite(self):
        with tempfile.TemporaryDirectory() as tmp:
            source=Path(tmp)/'source.csv';out=Path(tmp)/'prepared'
            fixture().drop(columns=['split','fixture_label']).to_csv(source,index=False)
            before=p.sha256(source)
            with contextlib.redirect_stdout(io.StringIO()):p.prepare(source,out)
            data,manifest=p.load_prepared(out)
            self.assertEqual(len(data),90)
            self.assertEqual(p.sha256(source),before)
            ledger=pd.read_csv(out/'labels_template.csv',dtype=str,keep_default_na=False)
            self.assertTrue(ledger.label.eq('').all())
            self.assertTrue(ledger.review_status.eq('pending').all())
            self.assertEqual(json.loads((out/'approval_template.json').read_text())['status'],'pending')
            with self.assertRaises(p.DataError):p.prepare(source,out)
            with (out/'running_features.csv').open('a') as f:f.write('\n')
            with self.assertRaisesRegex(p.DataError,'changed'):p.load_prepared(out)

    def test_quarantine_never_silently_deduplicates(self):
        with tempfile.TemporaryDirectory() as tmp:
            raw=fixture().drop(columns=['split','fixture_label'])
            raw=pd.concat([raw,raw.iloc[[0]]],ignore_index=True)
            raw.loc[1,'intensity']='invalid'
            source=Path(tmp)/'source.csv';raw.to_csv(source,index=False)
            with contextlib.redirect_stdout(io.StringIO()):result=p.prepare(source,Path(tmp)/'prepared')
            self.assertEqual(result['quarantined_rows'],3)
            self.assertEqual(result['technically_eligible_rows'],88)

    def test_real_pending_review_stops_before_model_fit(self):
        prepared=p.ROOT/'ml/results/original_preparation_v1'
        if not prepared.exists():self.skipTest('Run real preparation first.')
        with tempfile.TemporaryDirectory() as tmp,patch.object(p,'run_experiment') as fit:
            with self.assertRaisesRegex(p.DataError,'pending'):
                p.train(prepared,prepared/'labels_template.csv',prepared/'approval_template.json',Path(tmp)/'run')
            fit.assert_not_called()
            self.assertFalse((Path(tmp)/'run').exists())

    def test_artificial_end_to_end_evaluation_only(self):
        data=fixture();data,_=p.check_features(data)
        data['label']=data.fixture_label
        data['label_origin']='expert_reviewed_rule';data['rule_label']=data.label
        result,preds=p.run_experiment(data,{'test_only':{'max_depth':2,'min_samples_leaf':1}})
        self.assertEqual(result['selected'],'test_only')
        self.assertEqual(set(result['test']),{'random_forest','majority_baseline','stratified_baseline'})
        for score in result['test'].values():
            self.assertEqual(np.asarray(score['confusion_matrix']).sum(),len(preds))
            self.assertEqual(score['class_order'],p.CLASSES)
        # Only the original six feature columns enter preprocessing.
        model=p.build_model({'max_depth':2}).fit(data[p.FEATURES],data.label)
        self.assertEqual(list(model.feature_names_in_),p.FEATURES)
        invalid=data[p.FEATURES].copy();invalid.loc[0,'intensity']='Extreme'
        with self.assertRaises(ValueError):model.predict(invalid)


if __name__=='__main__':unittest.main()
