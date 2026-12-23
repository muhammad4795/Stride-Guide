import sys
from pathlib import Path
import unittest

import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import adjustment_five_input_experiment as experiment
import original_pipeline as original

REFERENCE = {'config': {'sleep_cutoff': 7, 'high_stress_cutoff': 8, 'low_stress_ceiling': 3},
             'by_intensity': {k: {'duration_upper': d, 'hr_upper': h, 'short_duration': m}
                              for k, d, h, m in [('Low', 96, 123, 71),
                                                  ('Medium', 95, 142, 70), ('High', 95, 162, 70)]}}


class AdjustmentTests(unittest.TestCase):
    def test_examples_and_boundaries(self):
        cases = [
            (8, 2, 40, 'Low', 110, 'Increase', 'Increase_duration'),
            (8, 5, 60, 'Low', 115, 'Maintain', 'Maintain_both'),
            (6, 8, 40, 'Low', 110, 'Reduce', 'Reduce_duration'),
            (6, 5, 100, 'Low', 115, 'Reduce', 'Reduce_duration'),
            (8, 8, 40, 'High', 150, 'Reduce', 'Reduce_intensity'),
            (6, 5, 110, 'High', 170, 'Reduce', 'Reduce_both'),
            (8, 8, 50, 'Medium', 150, 'Reduce', 'Reduce_intensity'),
            (8, 8, 50, 'Low', 130, '', ''),
            (6, 5, 40, 'Low', 110, '', ''),
            (8, 2, 40, 'High', 150, '', ''),
            (7, 3, 71, 'Low', 123, 'Increase', 'Increase_duration'),
            (7, 4, 96, 'Low', 123, 'Maintain', 'Maintain_both'),
            (6, 8, 100, 'Low', 130, '', ''),
            (6, 8, 95, 'Medium', 142, 'Reduce', 'Reduce_duration'),
            (6, 8, 96, 'Medium', 143, 'Reduce', 'Reduce_both'),
            (None, 8, 40, 'Low', 110, '', ''),
            (8, 11, 40, 'Low', 110, '', ''),
            (8, 2, 0, 'Low', 110, '', ''),
            (8, 2, 40, 'Unknown', 110, '', ''),
            (8, 2, 40, 'Low', float('inf'), '', '')]
        frame = pd.DataFrame([c[:5] for c in cases], columns=experiment.FEATURES,
                             index=range(100, 100+len(cases)))
        got = experiment.adjustment_labels(frame, REFERENCE, assume_scenario=True)
        self.assertEqual(list(zip(got.target_label, got.action)), [c[5:] for c in cases])
        self.assertTrue(got.index.equals(frame.index))

    def test_opt_in_required(self):
        with self.assertRaises(original.DataError):
            experiment.adjustment_labels(pd.DataFrame(columns=experiment.FEATURES), REFERENCE)

    def test_guard(self):
        class WrongModel:
            def predict(self, x):
                return ['Reduce'] * len(x)
        frame = pd.DataFrame([[8, 2, 40, 'Low', 110], [6, 5, 40, 'Low', 110],
                              [None, 5, 40, 'Low', 110], [6, 8, 40, 'Low', 110]],
                             columns=experiment.FEATURES)
        bundle = {'status': experiment.STATUS, 'rule_version': experiment.VERSION,
                  'reference': REFERENCE, 'model': WrongModel()}
        result = experiment.predict_simulation(bundle, frame, assume_scenario=True)
        self.assertEqual(result.status.tolist(), ['policy_disagreement', 'policy_withheld',
                                                 'invalid_input', 'simulation_only'])
        self.assertEqual(result.returned_action.tolist(), ['', '', '', 'Reduce_duration'])
        with self.assertRaises(original.DataError):
            experiment.predict_simulation(bundle, frame)


if __name__ == '__main__':
    unittest.main()
