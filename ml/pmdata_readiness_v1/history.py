"""Exploratory matched history sensitivity, no refitting or choice of model."""
import pandas as pd,numpy as np
from pathlib import Path
B=Path(__file__).resolve().parent
O=B/'verified'
s=B.parents[1]/'docs/pmdata_hybrid_2026-12-15/source'
d=pd.read_csv(O/'eligible.csv')
for person,g in d.groupby('id'):
    w=pd.read_csv(s/person/'pmsys/wellness.csv')
    w['day']=pd.to_datetime(w.effective_time_frame,utc=True,format='mixed').dt.normalize()
    w=w.sort_values('effective_time_frame').drop_duplicates('day',keep='last')
    for i,row in g.iterrows():
        t=pd.Timestamp(row.date,tz='UTC')
        h=w[(w.day<t)&(w.day>=t-pd.Timedelta(days=7))&w.readiness.between(0,10)]
        for n in (1,3,5,7):d.at[i,'last'+str(n)]=h.readiness.tail(n).mean()
for label,a in [('LOPO',d),('March',d[d.date>='2020-03-01'])]:
    for n in (1,3,5,7):
        error=a['last'+str(n)]-a.ready
        print(label,n,len(a),error.abs().mean(),np.sqrt((error**2).mean()))
d[['id','date','ready','last1','last3','last5','last7']].to_csv(O/'readiness_only.csv',index=False)
