(() => {
  'use strict';
  const $=id=>document.getElementById('dashboard-activity-'+id);
  if(!$('chart'))return;
  let owner='',generation=0;
  const active=()=>location.hash==='#dashboard'||location.hash==='';
  function period(){const p=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Kuala_Lumpur',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()),part=k=>p.find(x=>x.type===k).value;const to=`${part('year')}-${part('month')}-${part('day')}`,d=new Date(to+'T00:00:00Z');d.setUTCDate(d.getUTCDate()-((d.getUTCDay()+6)%7)-21);return {date_from:d.toISOString().slice(0,10),date_to:to};}
  const date=v=>new Intl.DateTimeFormat('en-GB',{day:'numeric',month:'short',year:'numeric',timeZone:'UTC'}).format(new Date(v+'T00:00:00Z'));
  const minutes=v=>v==null?'Duration unavailable':`${new Intl.NumberFormat('en-MY',{maximumFractionDigits:2}).format(v/60)} min`;
  const svg=(tag,attrs={},text)=>{const e=document.createElementNS('http://www.w3.org/2000/svg',tag);for(const [k,v] of Object.entries(attrs))e.setAttribute(k,String(v));if(text!=null)e.textContent=text;return e;};
  function render(d){
    const valid=a=>a && Number.isInteger(a.total_runs) && a.total_runs>=0 && (a.total_duration_seconds===null || Number.isFinite(a.total_duration_seconds)&&a.total_duration_seconds>=0);
    if(d.status!=='available'||!Array.isArray(d.weeks)||!d.weeks.length||!valid(d.summary)||!d.weeks.every(valid))throw Error();
    const s=d.summary;
    $('summary').textContent=`${s.total_runs} confirmed ${s.total_runs===1?'run':'runs'} · ${s.duration_status==='partial'?'Known duration: ':''}${minutes(s.total_duration_seconds)}`;
    $('text').replaceChildren();$('chart').replaceChildren();
    const chart=svg('svg',{viewBox:'0 0 420 180',role:'img','aria-label':'Weekly recorded running minutes. Exact dates and values are available in the weekly details below.'});
    const max=Math.max(1,...d.weeks.map(w=>(w.total_duration_seconds??0)/60));const ceiling=Math.ceil(max/4)*4;
    for(let i=0;i<=2;i++){const y=130-i*50;chart.append(svg('line',{x1:42,x2:402,y1:y,y2:y,class:'mini-grid'}),svg('text',{x:35,y:y+4,'text-anchor':'end'},String(ceiling*i/2)));}
    chart.append(svg('text',{x:42,y:16},'Minutes'));
    let previous=null;
    d.weeks.forEach((w,i)=>{
      const x=52+i*340/Math.max(1,d.weeks.length-1),y=w.total_duration_seconds==null?null:130-(w.total_duration_seconds/60/ceiling)*100;
      const description=`${date(w.included_from)} – ${date(w.included_to)}${w.partial_week?' (partial week)':''}: ${minutes(w.total_duration_seconds)}${w.duration_status==='partial'?' known':''}; ${w.total_runs} recorded runs${w.runs_without_duration?`; ${w.runs_without_duration} missing duration`:''}.`;
      const li=document.createElement('li');li.textContent=description;$('text').append(li);
      if(y===null){previous=null;chart.append(svg('text',{x,y:122,'text-anchor':'middle'},'?'));}
      else{if(previous)chart.append(svg('line',{x1:previous.x,x2:x,y1:previous.y,y2:y,class:'mini-line'}));const dot=svg('circle',{cx:x,cy:y,r:5,class:w.partial_week||w.duration_status==='partial'?'mini-point partial':'mini-point'});dot.append(svg('title',{},description));chart.append(dot);previous={x,y};}
      chart.append(svg('text',{x,y:155,'text-anchor':'middle'},w.week_start.slice(8)+'/'+w.week_start.slice(5,7)));
    });
    $('chart').append(chart);$('result').hidden=false;$('status').textContent=s.total_runs?'':'No confirmed runs recorded in this period. Add a run or finish reviewing a saved draft to include it here.';
  }
  async function get(url){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(20000)}),j=await r.json();if(!r.ok||!j.data)throw Error();return j.data;}
  async function load(){if(!owner||!active())return;const ticket=++generation,who=owner,range=period();$('result').hidden=true;$('retry').hidden=true;$('status').textContent='Loading recorded runs…';$('period').textContent=`${date(range.date_from)} – ${date(range.date_to)} · Malaysia time · Monday–Sunday weeks`;
    try{const before=await get('/api/auth/me');if(String(before.user?.id)!==who)throw Error();if(ticket!==generation)return;const data=await get('/api/running-activity?'+new URLSearchParams(range));const after=await get('/api/auth/me');if(String(after.user?.id)!==who)throw Error();if(ticket!==generation)return;render(data);}
    catch{if(ticket===generation){$('result').hidden=true;$('status').textContent='Recorded activity could not be loaded. Your saved runs are unchanged.';$('retry').hidden=false;}}
  }
  function reset(){generation++;owner=String(window.strideAuth?.getUser()?.id||'');$('result').hidden=true;$('chart').replaceChildren();$('text').replaceChildren();$('summary').textContent='';$('period').textContent='';$('status').textContent='';$('retry').hidden=true;if(owner)load();}
  $('retry').onclick=load;
  $('link').onclick=()=>window.strideAnalytics?.open('activity');
  window.addEventListener('stride-user',reset);
  window.addEventListener('hashchange',()=>{generation++;if(active())load();});
  window.addEventListener('stride-workout-changed',load);
  window.addEventListener('focus',load);
  window.addEventListener('stride-polar-imported',e=>{if(String(e.detail.owner)===owner)load();});
  reset();
})();
