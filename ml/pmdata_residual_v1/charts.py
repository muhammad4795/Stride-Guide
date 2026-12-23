from pathlib import Path
import pandas as pd
import xml.etree.ElementTree as ET
o=Path(__file__).resolve().parent/'results'
s=pd.read_csv(o/'scores.csv')
p=pd.read_csv(o/'participants.csv')
def plot(name,title,labels,rows,scale):
    h=128+len(rows)*39
    el=[f'<svg xmlns="http://www.w3.org/2000/svg" width="920" height="{h}" viewBox="0 0 920 {h}"><rect width="100%" height="100%" fill="#f6f8fa"/><g fill="#17324a" font-family="Arial,sans-serif">']
    def text(x,y,msg,size=14):el.append(f'<text x="{x}" y="{y}" font-size="{size}">{msg}</text>')
    text(20,32,title,21)
    for k,v in enumerate(labels):text(202+k*358,65,v,16)
    for i,(label,vals) in enumerate(rows):
        y=82+i*39
        text(20,y+16,label)
        for j,v in enumerate(vals):
            x=202+j*358
            width=v*270/scale
            color=['#006e70','#5d4899'][j]
            el.append(f'<rect x="{x}" y="{y}" width="{width}" height="20" fill="{color}"/>')
            text(x+width+5,y+16,f'{v:.3f}')
    text(20,h-15,'Mean absolute error in readiness points. All bars start at zero. Shorter is better.')
    file=o/name
    file.write_text(''.join(el)+'</g></svg>')
    ET.parse(file)
tab=s.pivot(index='model',columns='mode',values='mae')
plot('models.svg','Forecast error on the same eligible dates',['Held-out participants (186 dates)','March (32 dates)'],list(tab.iterrows()),1.4)
u=p[p['mode']=='LOPO']
rows=[(f'{i}  (n={int(g.n.iloc[0])})',g.set_index('model').loc[['Weekly','Residual_RF'],'mae']) for i,g in u.groupby('id')]
plot('people.svg','Does correcting the weekly mean help each runner?',['Zero correction','Primary residual RF'],rows,max(max(x) for _,x in rows)*1.05)
