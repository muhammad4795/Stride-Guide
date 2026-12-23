from pathlib import Path
import pandas as pd
b=Path(__file__).resolve().parent/'verified'
s=pd.read_csv(b/'scores.csv')
p=pd.read_csv(b/'people.csv')
def chart(name,title,caption,rows,labels,maximum):
    h=140+42*len(rows)
    svg=[f'<svg xmlns="http://www.w3.org/2000/svg" width="880" height="{h}" viewBox="0 0 880 {h}"><rect width="100%" height="100%" fill="#fafafa"/><g font-family="Arial,sans-serif" fill="#182d45">']
    def t(x,y,msg,size=14):
        svg.append(f'<text x="{x}" y="{y}" font-size="{size}">{msg}</text>')
    t(22,30,title,21)
    t(22,54,caption)
    for i,label in enumerate(labels):
        t(225+315*i,87,label,16)
    for j,(label,values) in enumerate(rows):
        y=104+j*42
        t(22,y+16,label)
        for i,v in enumerate(values):
            x=225+315*i
            w=v*235/maximum
            color=['#126e75','#5354a0'][i]
            svg.append(f'<rect x="{x}" y="{y}" width="{w}" height="21" fill="{color}"/>')
            t(x+w+6,y+16,f'{v:.3f}')
    t(22,h-12,'Mean absolute error in readiness points. Each bar starts at zero. Smaller is better.')
    (b/name).write_text(''.join(svg)+'</g></svg>')
z=s[s.scenario=='primary'].pivot(index='model',columns='mode',values='mae')
chart('comparison.svg','Next-morning readiness | model comparison','Same observations within each evaluation. The two evaluations overlap.',list(z.iterrows()),['Held-out people (186)','March (32)'],1.75)
q=p[(p.scenario=='primary')&(p['mode']=='LOPO')]
rows=[(f'{k}   (n={int(g.n.iloc[0])})',g.set_index('model').loc[['Personal7','RF_history'],'mae']) for k,g in q.groupby('id')]
chart('participants.svg','How much the errors vary across runners','Each person was excluded from model fitting for their predictions.',rows,['Personal weekly mean','RF with history'],max(v.max() for _,v in rows)*1.04)
