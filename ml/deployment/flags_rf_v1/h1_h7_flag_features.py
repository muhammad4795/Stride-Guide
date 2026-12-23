"""Research-only exact policy predicates. Does not change or call the live app."""
import numpy as np
import pandas as pd
from sklearn.base import BaseEstimator, TransformerMixin

class ExactPolicyFlags(TransformerMixin, BaseEstimator):
    def __init__(self, include_context=False): self.include_context=include_context
    def fit(self,X,y=None):
        self.transform(X)
        self.feature_names_in_=np.array(list(X.columns),dtype=object)
        return self
    def transform(self,X):
        required=['hours_sleep','stress_level','intensity']
        if self.include_context: required+=['duration_minutes','avg_heart_rate']
        if not isinstance(X,pd.DataFrame) or any(c not in X for c in required):
            raise ValueError('Missing research feature columns')
        for c in [c for c in required if c!='intensity']:
            if not pd.api.types.is_numeric_dtype(X[c]) or not np.isfinite(X[c]).all():
                raise ValueError('Required numeric input must be finite')
        if not X.hours_sleep.between(0,24).all() or not (X.stress_level.between(1,10)&X.stress_level.mod(1).eq(0)).all():
            raise ValueError('Invalid sleep/stress domain')
        if not X.intensity.isin(['Low','Medium','High']).all(): raise ValueError('Unknown intensity')
        if self.include_context and not (X.duration_minutes.gt(0)&X.avg_heart_rate.ge(0)).all():
            raise ValueError('Invalid context inputs')
        # Compare original numeric values before sklearn's internal float32 conversion.
        z=pd.DataFrame({'sleep_below_7':X.hours_sleep.lt(7).astype(int),
                        'stress_at_least_8':X.stress_level.ge(8).astype(int),
                        'stress_at_most_3':X.stress_level.le(3).astype(int),
                        'intensity':X.intensity},index=X.index)
        if self.include_context:
            z['duration_minutes']=X.duration_minutes
            z['avg_heart_rate']=X.avg_heart_rate
        return z
