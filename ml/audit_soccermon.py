"""Read-only audit of the uploaded SoccerMon subjective source files."""
from pathlib import Path
import json
import pandas as pd

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'dataset/subjective dataset'


def main():
    frames, summaries = [], {}
    for path in sorted((SOURCE / 'wellness').glob('*.csv')):
        wide = pd.read_csv(path)
        wide = wide.rename(columns={wide.columns[0]: 'date'})
        wide['date'] = pd.to_datetime(wide.date, format='%d.%m.%Y')
        long = wide.melt(id_vars='date', var_name='athlete', value_name=path.stem)
        assert not long.duplicated(['date', 'athlete']).any()
        values = long[path.stem].dropna()
        summaries[path.stem] = {'dates': len(wide), 'athlete_columns': len(wide.columns)-1,
            'nonmissing': len(values), 'min': float(values.min()), 'max': float(values.max()),
            'distribution': values.value_counts().sort_index().to_dict()}
        frames.append(long.set_index(['date', 'athlete']))
    data = pd.concat(frames, axis=1).reset_index()
    sessions = json.loads((SOURCE / 'training-load/session.json').read_text())
    rows = [dict(s, athlete=athlete) for athlete, entries in sessions.items() for s in entries]
    sessions = pd.DataFrame(rows)
    sessions['date'] = pd.to_datetime(sessions.date, format='%d.%m.%Y')
    duration = sessions.groupby(['athlete', 'date']).duration.sum().rename('previous_duration').reset_index()
    duration['date'] += pd.Timedelta(days=1)
    data = data.merge(duration, on=['athlete', 'date'], how='left', validate='one_to_one')
    ready = data[data.readiness.notna()]
    cols = ['sleep_duration', 'fatigue', 'soreness', 'stress']
    complete = ready.dropna(subset=cols)
    result = {'source': str(SOURCE), 'date_start': str(data.date.min().date()),
        'date_end': str(data.date.max().date()), 'wellness': summaries,
        'readiness_rows': len(ready), 'readiness_athletes': ready.athlete.nunique(),
        'complete_four_inputs': len(complete), 'complete_four_athletes': complete.athlete.nunique(),
        'complete_five_with_recorded_previous_session': int(complete.previous_duration.notna().sum()),
        'previous_session_unavailable': int(complete.previous_duration.isna().sum()),
        'complete_by_team': complete.athlete.str.split('-').str[0].value_counts().to_dict(),
        'session_count': len(sessions), 'session_athletes': sessions.athlete.nunique(),
        'session_columns': list(sessions.columns),
        'duration_summary': sessions.duration.describe().to_dict(),
        'zero_duration_sessions': int(sessions.duration.eq(0).sum()),
        'negative_duration_sessions': int(sessions.duration.lt(0).sum()),
        'rpe_distribution': sessions.rpe.value_counts().sort_index().to_dict(),
        'srpe_product_mismatch': int((sessions.srpe - sessions.duration * sessions.rpe).abs().gt(.001).sum()),
        'duplicate_session_rows': int(sessions.duplicated().sum()),
        'multiple_session_days': int(sessions.groupby(['athlete', 'date']).size().gt(1).sum()),
        'correlations_complete_four': complete[cols + ['readiness']].corr().readiness.to_dict(),
        'readiness_distribution_complete_four': complete.readiness.value_counts().sort_index().to_dict()}
    out = ROOT / 'ml/results/soccermon_audit'
    out.mkdir(parents=True, exist_ok=True)
    (out / 'audit.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    main()
