"""Boundary and isolation tests for hypothetical, unreviewed labels."""
from pathlib import Path
import sys
import unittest
import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import provisional_five_input_experiment as p


def row(**changes):
    result={'hours_sleep':7.0,'stress_level':4.0,'duration_minutes':60.,
            'intensity':'Low','avg_heart_rate':120.}
    return {**result,**changes}


REF={'config':p.CONFIG, 'by_intensity': {
    'Low':{'duration_upper':80.,'hr_upper':140.,'short_duration':60.},
    'Medium':{'duration_upper':80.,'hr_upper':160.,'short_duration':60.},
    'High':{'duration_upper':80.,'hr_upper':190.,'short_duration':60.}}}


class ProvisionalTests(unittest.TestCase):
    def apply(self,rows):
        return p.provisional_labels(pd.DataFrame(rows),REF,assume_scenario=True)

    def test_scenario_must_be_explicit(self):
        with self.assertRaises(p.original.DataError):p.provisional_labels(pd.DataFrame([row()]),REF)

    def test_five_inputs_only_and_fitness_irrelevant(self):
        self.assertEqual(len(p.FEATURES),5)
        a=self.apply([row(fitness_level=0.)]);b=self.apply([row(fitness_level=999999.)])
        pd.testing.assert_frame_equal(a,b)

    def test_all_six_branches(self):
        result=self.apply([row(hours_sleep=np.nan),row(hours_sleep=6.,stress_level=8.),
                           row(hours_sleep=6.,intensity='High'),row(stress_level=3.),
                           row(),row(hours_sleep=6.)])
        self.assertEqual(result.matched_rule.tolist(),['R0','R1','R2','R3','R4','R5'])
        self.assertEqual(result.provisional_label.tolist(),['','Reduce','Reduce','Increase','Maintain',''])

    def test_reduce_priority_over_other_branches(self):
        result=self.apply([row(hours_sleep=6.,stress_level=8.,intensity='High',avg_heart_rate=200.)])
        self.assertEqual(result.matched_rule.item(),'R1')

    def test_sleep_boundary(self):
        result=self.apply([row(hours_sleep=6.999),row(hours_sleep=7.)])
        self.assertEqual(result.provisional_label.tolist(),['','Maintain'])

    def test_stress_boundaries(self):
        result=self.apply([row(stress_level=7.999,duration_minutes=81.),
                           row(stress_level=8.,duration_minutes=81.),
                           row(stress_level=3.),row(stress_level=3.001)])
        self.assertEqual(result.provisional_label.tolist(),['','Reduce','Increase','Maintain'])

    def test_duration_boundaries(self):
        result=self.apply([row(duration_minutes=80.),row(duration_minutes=80.001),
                           row(duration_minutes=60.,stress_level=3.),
                           row(duration_minutes=60.001,stress_level=3.)])
        self.assertEqual(result.provisional_label.tolist(),['Maintain','','Increase','Maintain'])

    def test_hr_boundary_is_conditional_on_intensity(self):
        result=self.apply([row(avg_heart_rate=140.),row(avg_heart_rate=140.001),
                           row(intensity='Medium',avg_heart_rate=140.001)])
        self.assertEqual(result.provisional_label.tolist(),['Maintain','','Maintain'])

    def test_hr_alone_does_not_force_reduction(self):
        result=self.apply([row(avg_heart_rate=150.),row(avg_heart_rate=150.,hours_sleep=6.)])
        self.assertEqual(result.provisional_label.tolist(),['','Reduce'])

    def test_invalid_inputs_withhold_and_flags_unknown(self):
        for key,value in [('hours_sleep',''),('stress_level',11),('duration_minutes',0),
                          ('intensity','Extreme'),('avg_heart_rate',float('inf'))]:
            with self.subTest(key=key):
                result=self.apply([row(**{key:value})])
                self.assertEqual(result.matched_rule.item(),'R0')
                self.assertEqual(result.provisional_label.item(),'')
                self.assertTrue(pd.isna(result.S_short_sleep.item()))

    def test_reference_refuses_heldout_rows(self):
        frame=pd.DataFrame([row(split='test')]*60)
        with self.assertRaises(p.original.DataError):p.fit_reference(frame)

    def test_reference_estimation_and_determinism(self):
        frame=pd.DataFrame([row(split='train',intensity=i,duration_minutes=float(j+20),
                                avg_heart_rate=float(j+100))
                            for i in p.original.INTENSITIES for j in range(20)])
        a=p.fit_reference(frame);b=p.fit_reference(frame.iloc[::-1])
        self.assertEqual(a,b)
        self.assertEqual(a['by_intensity']['Low']['duration_upper'],34.25)
        self.assertEqual(a['by_intensity']['Low']['hr_upper'],114.25)

    def test_model_feature_columns_do_not_include_rule_outputs(self):
        from sklearn.compose import ColumnTransformer
        m=p.model('tree',{'max_depth':3})
        self.assertIsInstance(m.named_steps['preprocess'],ColumnTransformer)
        cols=[col for _,_,columns in m.named_steps['preprocess'].transformers for col in columns]
        self.assertEqual(set(cols),set(p.FEATURES))
        self.assertNotIn('fitness_level',cols)
        self.assertNotIn('matched_rule',cols)

    def test_cli_requires_acknowledgement_before_access(self):
        with self.assertRaises(p.original.DataError):p.run(Path('missing'),Path('missing'),False)


if __name__=='__main__':unittest.main()
