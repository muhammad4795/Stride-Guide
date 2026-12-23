"""Inference-only tests. Never trains, rewrites artifacts or touches the database."""
import copy
import hashlib
import json
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'demo'))
import predict_sample as demo

class DemoTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.bundle = demo.load_bundle()
        cls.samples = json.loads((Path(demo.__file__).parent / 'samples.json').read_text())

    def test_fixtures(self):
        expected = ['Increase_duration','Maintain_both','Reduce_duration','Reduce_intensity','Reduce_both',None,None,None]
        for sample, action in zip(self.samples, expected):
            with self.subTest(sample=sample['id']):
                r = demo.simulate(self.bundle, sample)
                self.assertEqual(r['action'], action)
                self.assertEqual(r['status'], 'invalid_input' if sample['id']=='sample-missing' else 'simulation_only' if action else 'policy_withheld')
                self.assertNotIn('raw_model_direction', r)
                if action is None: self.assertIsNone(r['direction'])

    def test_invalid_values(self):
        for key, value in [('avg_heart_rate',None), ('avg_heart_rate',float('inf')), ('hours_sleep',float('nan')),
                           ('intensity','Unknown'), ('stress_level',2.5), ('stress_level',True), ('stress_level','2'),
                           ('stress_level',0), ('stress_level',11), ('duration_seconds',0), ('hours_sleep',25)]:
            with self.subTest(key=key, value=value):
                sample = {**self.samples[0], key:value}
                r = demo.simulate(self.bundle, sample)
                self.assertEqual(r['status'], 'invalid_input')
                self.assertIsNone(r['direction']); self.assertIsNone(r['action'])

    def test_mapping_once_fractional(self):
        original = demo.predict_simulation
        with patch.object(demo, 'predict_simulation', wraps=original) as helper:
            demo.simulate(self.bundle, self.samples[0])
            frame = helper.call_args.args[1]
            self.assertEqual(list(frame.columns), demo.FEATURES)
            self.assertEqual(frame.iloc[0].duration_minutes, 40)
            demo.simulate(self.bundle, {**self.samples[0], 'duration_seconds':2401})
            self.assertEqual(helper.call_args.args[1].iloc[0].duration_minutes, 2401/60)

    def test_disagreement_hides_raw(self):
        bundle = copy.copy(self.bundle)
        class IncompatibleModel:
            def predict(self, frame): return ['Reduce'] * len(frame)
        bundle['model'] = IncompatibleModel()
        r = demo.simulate(bundle, self.samples[0])
        self.assertEqual(r['status'], 'policy_disagreement')
        self.assertIsNone(r['direction']); self.assertIsNone(r['action'])
        self.assertNotIn('raw_model_direction', r)

    def test_missing_or_untrusted_model_never_loaded(self):
        with patch.object(Path, 'read_bytes', side_effect=FileNotFoundError), patch.object(demo.joblib, 'load') as load:
            with self.assertRaises(FileNotFoundError): demo.load_bundle()
            load.assert_not_called()
        with patch.object(Path, 'read_bytes', return_value=b'untrusted'), patch.object(demo.joblib, 'load') as load:
            with self.assertRaises(ValueError): demo.load_bundle()
            load.assert_not_called()

    def test_inference_preserves_artifact(self):
        before = hashlib.sha256(demo.MODEL.read_bytes()).hexdigest()
        demo.simulate(self.bundle, self.samples[0])
        self.assertEqual(before, demo.EXPECTED_HASH)
        self.assertEqual(hashlib.sha256(demo.MODEL.read_bytes()).hexdigest(), before)

if __name__ == '__main__': unittest.main(verbosity=2)
