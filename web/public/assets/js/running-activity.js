(() => {
  'use strict';
  const $ = id => document.getElementById('activity-' + id);
  if (!$('panel')) return;
  const historyTab = document.getElementById('assessment-tab'), historyPanel = document.getElementById('assessment-panel');
  let section = 'activity', owner = '', generation = 0, busy = false, preset = 30, filters = {};
  const active = () => location.hash === '#analytics' && section === 'activity';
  const node = (tag, text, cls) => { const el = document.createElement(tag); if (text != null) el.textContent = text; if (cls) el.className = cls; return el; };
  const day = value => new Intl.DateTimeFormat('en-GB', {timeZone:'UTC',day:'numeric',month:'short',year:'numeric'}).format(new Date(value + 'T00:00:00Z'));
  const today = () => { const p = new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Kuala_Lumpur',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()); const v = type => p.find(x=>x.type===type).value; return `${v('year')}-${v('month')}-${v('day')}`; };
  function range(days) { const to = today(), from = new Date(to+'T00:00:00Z'); from.setUTCDate(from.getUTCDate()-days+1); return {date_from:from.toISOString().slice(0,10),date_to:to}; }
  function duration(seconds) {
    if (seconds == null) return 'Duration unavailable';
    const ms = Math.round(seconds * 1000), hours = Math.floor(ms/3600000), minutes = Math.floor(ms%3600000/60000), rest = ms%60000/1000;
    return [hours ? hours+' h' : '', minutes ? minutes+' min' : '', rest || (!hours&&!minutes) ? rest+' s' : ''].filter(Boolean).join(' ');
  }
  function status(text, error=false) { $('status').textContent=text; $('status').className=error?'field-error':'field-help'; }
  function controls() { $('refresh').disabled=busy; $('panel').setAttribute('aria-busy',String(busy)); }
  function errors() { ['from','to'].forEach(id=>{$(id+'-error').textContent='';$(id).removeAttribute('aria-invalid');}); }
  function selection() { for(const [id,value] of [['seven',7],['thirty',30],['custom',0]]) $(id).setAttribute('aria-pressed',String(preset===value)); }
  function setRange(value) { filters=value; $('from').value=value.date_from; $('to').value=value.date_to; }
  function clear() {
    generation++;busy=false;preset=30;setRange(range(30));selection();errors();
    window.strideInsights?.clear('activity-hr');$('results').hidden=true; $('weeks').replaceChildren();$('line').replaceChildren();$('runs').replaceChildren();
    ['total','duration'].forEach(id=>$(id).textContent='—');['period','coverage'].forEach(id=>$(id).textContent='');controls();
  }
  function dirty() { generation++;busy=false;window.strideInsights?.clear('activity-hr');$('results').hidden=true;preset=0;selection();errors();controls();status('Run dates changed. Choose Apply run dates to update this view.'); }
  function select(view, focus=false) {
    if(view!=='activity') window.strideInsights?.clear('activity-hr');
    section=view; const isActivity=view==='activity';
    $('panel').hidden=!isActivity;historyPanel.hidden=isActivity;
    for(const [button,selected] of [[$('tab'),isActivity],[historyTab,!isActivity]]) { button.setAttribute('aria-selected',String(selected));button.tabIndex=selected?0:-1; }
    generation++;busy=false;controls();
    window.dispatchEvent(new CustomEvent('stride-analytics-section',{detail:{section:view}}));
    if(isActivity&&active()) resume();
    if(focus)(isActivity?$('tab'):historyTab).focus();
  }
  window.strideAnalytics={section:()=>section,open:select};
  $('tab').onclick=()=>select('activity');historyTab.onclick=()=>select('history');
  for(const tab of [$('tab'),historyTab]) tab.addEventListener('keydown',event=>{
    if(['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) { event.preventDefault();select(event.key==='Home'?'activity':event.key==='End'?'history':section==='activity'?'history':'activity',true); }
  });
  document.getElementById('rec-analytics-link')?.addEventListener('click',()=>select('history'));
  async function request(path) {
    const response=await fetch(path,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(20000)}), payload=await response.json();
    if(!response.ok) throw Object.assign(new Error('Activity request failed'),{code:payload.error?.code,fields:payload.error?.fields});
    if(!payload.data) throw new Error('Incomplete response');
    return payload.data;
  }
  async function identity(expected) { const data=await request('/api/auth/me'); if(String(data.user?.id)!==expected) throw Object.assign(new Error('Account changed'),{code:'account_changed'}); }
  function aggregate(a) {
    const count=n=>Number.isInteger(n)&&n>=0;
    return a && count(a.total_runs)&&count(a.runs_with_duration)&&count(a.runs_without_duration)
      && a.runs_with_duration+a.runs_without_duration===a.total_runs
      && count(a.sources?.manual)&&count(a.sources?.polar)&&a.sources.manual+a.sources.polar===a.total_runs
      && (a.duration_status==='unavailable' ? a.total_duration_seconds===null&&a.total_runs>0&&a.runs_with_duration===0 : Number.isFinite(a.total_duration_seconds)&&a.total_duration_seconds>=0&&['complete','partial'].includes(a.duration_status));
  }
  function lineChart(weeks) {
    const svgNode=(tag,attrs={},text)=>{const el=document.createElementNS('http://www.w3.org/2000/svg',tag);for(const [k,v] of Object.entries(attrs))el.setAttribute(k,String(v));if(text!=null)el.textContent=text;return el;};
    const width=Math.max(640,weeks.length*28), left=66,right=28,top=35,bottom=240;
    const svg=svgNode('svg',{viewBox:'0 0 '+width+' 300',width,height:300,role:'img','aria-label':'Weekly recorded running duration in minutes. Exact dates, durations and run counts are listed below.'});
    const max=Math.max(1,...weeks.map(w=>(w.total_duration_seconds??0)/60));
    const ceiling=Math.ceil(max/4)*4;
    const x=i=>weeks.length===1?(left+width-right)/2:left+i*(width-left-right)/(weeks.length-1);
    const y=seconds=>bottom-(seconds/60/ceiling)*(bottom-top);
    svg.append(svgNode('text',{x:left,y:18},'Recorded minutes'));
    for(let i=0;i<=4;i++){const py=bottom-i*(bottom-top)/4;svg.append(svgNode('line',{x1:left,x2:width-right,y1:py,y2:py,stroke:'#dce3d3'}),svgNode('text',{x:left-10,y:py+5,'text-anchor':'end'},String(ceiling*i/4)));}
    let previous=null;
    weeks.forEach((w,i)=>{
      const px=x(i);
      if(w.total_duration_seconds===null){previous=null;svg.append(svgNode('text',{x:px,y:bottom-8,'text-anchor':'middle',fill:'#8c4615'},'?'));}
      else {
        const py=y(w.total_duration_seconds);
        if(previous)svg.append(svgNode('line',{x1:previous.x,y1:previous.y,x2:px,y2:py,stroke:'#356b53','stroke-width':2.5}));
        const point=svgNode('circle',{cx:px,cy:py,r:5,fill:w.partial_week||w.duration_status==='partial'?'#fff':'#356b53',stroke:w.partial_week||w.duration_status==='partial'?'#8c4615':'#356b53','stroke-width':2});
        point.append(svgNode('title',{},day(w.week_start)+' – '+day(w.week_end)+': '+duration(w.total_duration_seconds)+'; '+w.total_runs+' recorded runs'+(w.partial_week?'; partial week':'')+(w.runs_without_duration?'; '+w.runs_without_duration+' without duration':'')));
        svg.append(point);previous={x:px,y:py};
      }
      if(i===0||i===weeks.length-1||i%Math.max(1,Math.ceil(weeks.length/6))===0)svg.append(svgNode('text',{x:px,y:bottom+25,'text-anchor':i===0?'start':i===weeks.length-1?'end':'middle'},w.week_start.slice(8)+'/'+w.week_start.slice(5,7)));
    });
    svg.append(svgNode('text',{x:left,y:294},'Week starting Monday · Malaysia time'));
    $('line').replaceChildren(svg);
  }
  function render(data) {
    if(data.status!=='available'||data.timezone!=='Asia/Kuala_Lumpur'||data.date_basis!=='run_start'||data.week_definition!=='Monday-Sunday'||data.filters?.date_from!==filters.date_from||data.filters?.date_to!==filters.date_to||!aggregate(data.summary)||!Array.isArray(data.weeks)||!data.weeks.every(aggregate)||!Array.isArray(data.items)) throw new Error('Incomplete activity summary');
    const s=data.summary;
    $('period').textContent=`Run dates · ${day(data.filters.date_from)} to ${day(data.filters.date_to)} · Malaysia time`;
    $('total').textContent=String(s.total_runs);$('duration').textContent=duration(s.total_duration_seconds);
    $('duration-label').textContent=s.duration_status==='partial'?'Known recorded duration':'Total running time';
    $('coverage').textContent=`Manual: ${s.sources.manual} · Polar: ${s.sources.polar}. `+(s.runs_without_duration?`${s.runs_without_duration} confirmed run${s.runs_without_duration===1?' has':'s have'} no usable duration; no time is estimated.`:'All recorded durations in this period are included.');
    $('empty').hidden=s.total_runs!==0;
    $('weeks').replaceChildren();lineChart(data.weeks);
    for(const w of data.weeks) {
      const row=node('div',null,'activity-week'), label=node('p',`${day(w.week_start)} – ${day(w.week_end)}`,'activity-week-label');
      if(w.partial_week) label.append(node('span',`Partial week · ${day(w.included_from)} – ${day(w.included_to)} included`,'field-help'));
      const text=`${duration(w.total_duration_seconds)}${w.duration_status==='partial'?' known duration':''} · ${w.total_runs} recorded run${w.total_runs===1?'':'s'}${w.runs_without_duration?` · ${w.runs_without_duration} without duration`:''}`;
      row.append(label,node('p',text,'activity-week-value'));$('weeks').append(row);
    }
    $('runs').replaceChildren();
    for(const item of data.items) {
      const row=node('li'), info=node('div');info.append(node('strong',day(item.run_date)),node('span',`${item.source==='manual'?'Manual':'Polar'} · Run #${item.id}`,'field-help'));
      row.append(info,node('span',duration(item.duration_seconds),'activity-run-duration'));$('runs').append(row);
    }
    if(!data.items.length)$('runs').append(node('li','No confirmed running records in this period.'));
    window.strideInsights?.activity(data.items,owner,run =>
      day(run.run_date)+(run.started_at?' '+new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Kuala_Lumpur',timeStyle:'short'}).format(new Date(run.started_at)):'')+' · '+(run.source==='manual'?'Manual':'Polar')+' · '+duration(run.duration_seconds)+' · #'+run.id);
    $('results').hidden=false;status(s.total_runs?'Recorded running activity is up to date.':'No confirmed running records in this period.');
  }
  async function load() {
    if(!owner||!active())return;
    const ticket=++generation, expected=owner;busy=true;window.strideInsights?.clear('activity-hr');$('results').hidden=true;controls();status('Loading recorded runs…');
    try {
      await identity(expected);if(ticket!==generation)return;
      const data=await request('/api/running-activity?'+new URLSearchParams(filters));await identity(expected);
      if(ticket!==generation)return;render(data);
    } catch(error) {
      if(ticket!==generation)return;
      if(['unauthenticated','account_changed'].includes(error.code)) {clear();owner='';status('Sign in again to view your recorded running activity.',true);return;}
      status(error.code==='validation_failed'?'Check the run dates below.':'Running activity is unavailable. Your dates are kept; try Refresh running activity.',true);
      for(const [field,message] of Object.entries(error.fields||{})) {const id={date_from:'from',date_to:'to'}[field];if(id){$(id+'-error').textContent=message;$(id).setAttribute('aria-invalid','true');}}
    } finally {if(ticket===generation){busy=false;controls();}}
  }
  function resume() {
    if(!owner)return;
    if($('from').value!==filters.date_from||$('to').value!==filters.date_to) {status('Run dates changed. Choose Apply run dates to update this view.');return;}
    if(preset)setRange(range(preset));load();
  }
  function quick(days) {preset=days;setRange(range(days));selection();errors();load();}
  $('seven').onclick=()=>quick(7);$('thirty').onclick=()=>quick(30);
  $('custom').onclick=()=>{preset=0;selection();$('from').focus();};
  $('filter').addEventListener('submit',event=>{
    event.preventDefault();errors();let valid=true;
    for(const id of ['from','to']) {const v=$(id).value, parsed=new Date(v+'T00:00:00Z');if(!$(id).validity.valid||!/^\d{4}-\d{2}-\d{2}$/.test(v)||!Number.isFinite(parsed.getTime())||parsed.toISOString().slice(0,10)!==v||v<'1000-01-01'||v>'9998-12-31') {$(id+'-error').textContent='Choose a valid run date.';$(id).setAttribute('aria-invalid','true');valid=false;}}
    if(valid) {const days=(Date.parse($('to').value+'T00:00:00Z')-Date.parse($('from').value+'T00:00:00Z'))/86400000+1;if(days<1||days>366){$('to-error').textContent=days<1?'Choose an end date on or after the start date.':'Choose a period of 366 days or fewer.';$('to').setAttribute('aria-invalid','true');valid=false;}}
    if(!valid){generation++;busy=false;window.strideInsights?.clear('activity-hr');$('results').hidden=true;controls();status('Check the run dates.',true);return;}
    preset=0;selection();setRange({date_from:$('from').value,date_to:$('to').value});load();
  });
  ['from','to'].forEach(id=>$(id).addEventListener('input',dirty));
  $('refresh').onclick=()=>{errors();if(preset)setRange(range(preset));else setRange(filters);load();};
  window.addEventListener('stride-user',()=>{clear();owner=String(window.strideAuth?.getUser()?.id||'');status(owner?'Open Running Activity to view recorded runs.':'Sign in to view recorded runs.');if(active())load();});
  window.addEventListener('hashchange',()=>{if(active())resume();else{window.strideInsights?.clear('activity-hr');generation++;busy=false;controls();}});
  clear();owner=String(window.strideAuth?.getUser()?.id||'');if(active())load();
})();
