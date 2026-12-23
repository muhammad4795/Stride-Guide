"""Fixed local sample inference only. No training, database or uploaded model paths."""
import hashlib
import io
import json
import math
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'ml'))
import joblib
import numpy as np
import pandas as pd
import sklearn
from adjustment_five_input_experiment import predict_simulation, FEATURES, STATUS, VERSION

OUTPUT = ROOT / 'ml/results/five_input_adjustment_v2'
MODEL = OUTPUT / 'EXPERIMENT_ONLY_random_forest.joblib'
# Pinned to the owner-produced artifact as well as its manifest; no browser path is accepted.
EXPECTED_HASH = 'be1d22391fca0e8d3c7a471f42bb38ce79b7fb9ad00c386789a9353acd324e0c'

def load_bundle():
    if (sklearn.__version__, pd.__version__, np.__version__) != ('1.9.0', '3.0.5', '2.5.3'):
        raise ValueError('Unexpected model-library versions')
    manifest = json.loads((OUTPUT / 'output_hashes.json').read_text())
    artifact = MODEL.read_bytes()
    if manifest.get(MODEL.name) != EXPECTED_HASH or hashlib.sha256(artifact).hexdigest() != EXPECTED_HASH:
        raise ValueError('Untrusted model artifact')
    bundle = joblib.load(io.BytesIO(artifact))
    if bundle.get('status') != STATUS or bundle.get('rule_version') != VERSION or bundle.get('features') != FEATURES:
        raise ValueError('Unexpected model metadata')
    return bundle

def simulate(bundle, sample):
    result = {'sample_id': sample['id'], 'model_version': VERSION,
              'status': 'invalid_input', 'direction': None, 'action': None}
    numbers = [sample.get(k) for k in ('hours_sleep', 'stress_level', 'duration_seconds', 'avg_heart_rate')]
    if any(type(v) not in (int, float) or not math.isfinite(v) for v in numbers):
        return result
    sleep, stress, seconds, hr = numbers
    if not (0 <= sleep <= 24 and 1 <= stress <= 10 and stress == int(stress) and seconds > 0 and hr > 0
            and sample.get('intensity') in ('Low', 'Medium', 'High')):
        return result
    frame = pd.DataFrame([[sleep, stress, seconds / 60, sample['intensity'], hr]], columns=FEATURES)
    row = predict_simulation(bundle, frame, assume_scenario=True).iloc[0]
    result['status'] = row['status']
    if row['status'] == 'simulation_only':
        result.update(direction=row['returned_direction'], action=row['returned_action'])
    # Deliberately do not serialize raw_model_direction, including on disagreements.
    return result

def main():
    request = json.loads(sys.stdin.read(2048))
    if not isinstance(request, dict) or set(request) != {'sample_id'}:
        raise ValueError('Only a fixture ID is accepted')
    samples = json.loads((Path(__file__).parent / 'samples.json').read_text())
    sample = next(s for s in samples if s['id'] == request['sample_id'])
    print(json.dumps(simulate(load_bundle(), sample), allow_nan=False))

if __name__ == '__main__':
    try:
        main()
    except Exception:
        # Never expose process paths, tracebacks or partial/raw advice over HTTP.
        print('Sample inference unavailable', file=sys.stderr)
        sys.exit(1)
