// Read-only Malaysia-time calendar and weekly summaries.
(() => {
  'use strict';
  const $=name=>document.getElementById('training-'+name);
  const zone='Asia/Kuala_Lumpur', levels=['Low','Medium','High'];
  const weekdays=['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
  const user=()=>String(window.strideAuth.getUser()?.id??'');
  const day=(iso,opts={day:'numeric',month:'short',year:'numeric'})=>
    new Date(iso+'T00:00:00Z').toLocaleDateString('en-GB',{...opts,timeZone:'UTC'});
  function shift(date,n){
    const d=new Date(date+'T00:00:00Z');
    d.setUTCDate(d.getUTCDate()+n);
    return d.toISOString().slice(0,10);
  }
  const clock=iso=>iso.slice(11,16);
  const mins=v=>v==null?'Unavailable':(v/60).toFixed(1).replace(/\.0$/,'')+' min';
  const pct=v=>v==null?'—':v.toFixed(1)+'%';
  const hr=v=>v==null?'Unavailable':v.toFixed(1)+' bpm';
  const signed=(v,format=String)=>v==null?'—':(v>0?'+':'')+format(v);
  const runs=n=>n+(n===1?' run':' runs');
  function el(tag,text,cls){
    const node=document.createElement(tag);
    if(text!=null)node.textContent=text;
    if(cls)node.className=cls;
    return node;
  }
  const group=(cls,...children)=>{const n=el('div',null,cls);n.append(...children);return n;};
  const note=t=>el('p',t,'tr-note');
  function button(text,fn,disabled=false){
    const b=el('button',text); b.type='button'; b.disabled=disabled;b.onclick=fn;return b;
  }
  const status=t=>{const n=note(t);n.setAttribute('role','status');return n;};
  let month='',selected='',weekDate='',epoch=0,historyRun=null;
  const tickets={};
  async function request(path){
    const r=await window.strideAuth.request(path,{cache:'no-store',signal:AbortSignal.timeout(18000)});
    if(!r.ok)throw Object.assign(Error(),{status:r.status});
    return r.result.data;
  }
  // Check session identity on both sides of each owner-scoped read.
  async function read(key,path,done,fail){
    const who=user(),generation=epoch,route=location.hash;
    const token=tickets[key]=Symbol();
    const active=()=>who&&user()===who&&generation===epoch&&tickets[key]===token&&route===location.hash;
    async function check(){
      if(String((await request('/api/auth/me')).user.id)!==who)throw Object.assign(Error(),{status:401});
    }
    try{
      await check();if(!active())return;
      const data=await request(path);if(!active())return;
      await check();if(active())done(data,who);
    }catch(error){
      if(!active())return;
      if(error.status===401){reset();window.strideAuth.requestSignIn();return;}
      fail(error.status);
    }
  }
  function load(key,param,focus=false){
    const cal=key==='calendar', host=$(key);
    if(cal)tickets.shortcut=null;
    const title=cal?'Training calendar':'Weekly summary';
    const path=cal?'/api/training-calendar':'/api/weekly-summary';
    host.replaceChildren(status('Loading '+title.toLowerCase()+'…'));
    host.setAttribute('aria-busy','true');
    read(key,path+(param?(cal?'?month=':'?date=')+param:''),data=>{
      if(data.status!=='available'||data.timezone!==zone)throw Error();
      host.replaceChildren();
      if(cal)calendar(host,data);else weekly(host,data,key==='analysis');
      host.setAttribute('aria-busy','false');
      if(focus){const h=host.querySelector('h2');h.tabIndex=-1;h.focus({preventScroll:true});}
      if(cal&&returnToCalendar){
        returnToCalendar=false;
        host.querySelector('[aria-pressed=true]')?.focus({preventScroll:true});
        host.scrollIntoView({block:'start'});
      }
    },code=>{
      host.setAttribute('aria-busy','false');
      host.replaceChildren(status(title+(code===422?' is outside the available dates.':' is unavailable right now.')),
        button('Retry',()=>load(key,param,true)));
      if(param)host.append(button(cal?'Current month':'Current week',()=>load(key,'',true)));
    });
  }
  function nav(label,prev,next,go,unit){
    const arrow=(value,text,sign)=>{
      const b=button(sign,()=>go(value),!value);
      b.setAttribute('aria-label',text+' '+unit);return b;
    };
    return group('tr-nav',arrow(prev,'Previous','‹'),el('h2',label),arrow(next,'Next','›'));
  }
  function dot(level){return el('i',null,'tr-dot '+(level||'Unrated'));}
  function calendar(host,data){
    month=data.month;
    const today=data.computed_at.slice(0,10);
    const grid=group('tr-grid',...weekdays.map(w=>el('span',w)));
    const panel=group('tr-day');panel.setAttribute('aria-live','polite');
    const go=m=>{selected='';load('calendar',m,true);};
    const heading=nav(day(month+'-01',{month:'long',year:'numeric'}),data.previous_month,data.next_month,go,'month');
    const legend=group('tr-legend',...levels.concat('Unrated').map(l=>group('',dot(l),l)));
    const dates=[];
    function choose(d){
      tickets.shortcut=null;
      selected=d.date;
      dates.forEach(b=>b.setAttribute('aria-pressed',String(b.value===selected)));
      panel.replaceChildren(el('h3',(selected===today?'Today · ':'')+day(selected)),note(d.coverage==='outside'?'This date is still ahead.':
        d.items.length?runs(d.total_runs)+' · Malaysia time':'No confirmed runs recorded for this date.'));
      for(const r of d.items)panel.append(record(r));
    }
    data.days.forEach((d,i)=>{
      const b=button(String(Number(d.date.slice(-2))),()=>choose(d));
      b.value=d.date;
      if(i===0)b.style.gridColumnStart=String((new Date(d.date).getUTCDay()+6)%7+1);
      if(d.date===today)b.setAttribute('aria-current','date');
      if(d.coverage==='outside')b.className='tr-future';
      const marks=group('tr-marks');
      for(const r of d.items)marks.append(dot(r.exercise_intensity));
      b.append(marks);
      b.setAttribute('aria-label',day(d.date)+', '+(d.coverage==='outside'?'upcoming':runs(d.total_runs))+
        d.items.map(r=>', '+(r.exercise_intensity||'unrated')).join(''));
      dates.push(b);grid.append(b);
    });
    const current=data.days.find(d=>d.date===selected)||data.days.find(d=>d.date===today)||
      data.days.find(d=>d.items.length)||data.days[0];
    choose(current);
    host.append(group('tr-head',el('h2','Training calendar'),button('Today',()=>{selected='';load('calendar','',true);})),
      group('tr-split',group('tr-month',heading,grid,legend),panel),
      note((data.total_runs?runs(data.total_runs)+' this month. ':'No confirmed runs recorded this month. ')+
      'Blank dates do not establish rest. Only confirmed runs are shown.'));
  }
  function record(r,mode='calendar'){
    const box=group('tr-run');
    const source=r.source==='polar'?'Polar':'Manual';
    box.append(group('tr-row',dot(r.exercise_intensity),el('strong',clock(r.started_at)+' · '+source),note('Run #'+r.id)),
      el('p',(r.duration_seconds==null?'Duration unavailable':mins(r.duration_seconds))+' · '+(r.exercise_intensity||'Unrated')+' · '+(r.average_heart_rate_bpm==null?'HR unavailable':r.average_heart_rate_bpm+' bpm')));
    const msg=status(''),actions=group('tr-actions');
    const open=rec=>shortcut(r,rec,msg);
    if(mode!=='history')actions.append(button('View Workout',()=>open(false)));
    if(mode!=='latest'){
      actions.append(button('Get Recommendation',()=>open(true)));
      if(!r.exercise_intensity||!(r.duration_seconds>0))box.append(note('Review the duration and effort before using this run.'));
    }
    if(mode==='history'){
      actions.append(button('Review run',()=>window.strideRecords.reviewForRecommendation(r.id)));
      actions.append(button('Back to calendar',()=>{location.hash='dashboard';returnToCalendar=true;}));
    }
    box.append(actions,msg);return box;
  }
  let returnToCalendar=false;
  function shortcut(item,rec,msg){
    if(!msg.isConnected)return;
    for(const message of document.querySelectorAll('.tr-actions + [role=status]'))message.replaceChildren();
    msg.textContent='Checking saved run…';
    const changed=()=>msg.replaceChildren('This run changed or is unavailable. ',button('Refresh calendar',()=>{
      if(location.hash==='#dashboard')load('calendar',month,true);
      else{historyRun=null;returnToCalendar=true;location.hash='dashboard';}
    }));
    read('shortcut','/api/workouts/'+encodeURIComponent(item.id),({record:r},who)=>{
      if(r?.id!==item.id||r.revision!==item.revision||r.review_status!=='confirmed'||!window.strideRunReference.isRunning(r))return changed();
      msg.textContent='';
      if(rec){
        if(!r.exercise_intensity||!(r.duration_seconds>0)){
          msg.replaceChildren('This run needs a duration and effort rating. ',button('Review run',()=>window.strideRecords.reviewForRecommendation(r.id)));
          return;
        }
        msg.textContent=window.strideCalendarReference(r,who);
      }else{
        historyRun=r;location.hash='workout-history';
      }
    },code=>{if(code===404||code===409)changed();else msg.textContent='Could not check this run. Try again.';});
  }

  function chart(s){
    const max=Math.max(1,...s.days.map(d=>d.total_duration_seconds??0));
    const list=el('ol',null,'tr-chart');list.setAttribute('aria-label','Daily recorded running minutes');
    s.days.forEach((d,i)=>{
      const outside=d.coverage==='outside',v=d.total_duration_seconds;
      const value=outside?'—':v==null?'?':mins(v).replace(' min','')+(d.duration_status==='partial'?'*':'');
      const bar=el('i');
      bar.style.height=100*(v??0)/max+'%';
      const li=el('li');
      const label=day(d.date)+' · '+(outside?'Outside elapsed period':runs(d.total_runs)+' · '+(d.duration_status==='partial'?'known ':'')+mins(v));
      li.title=label;li.setAttribute('aria-label',label);
      li.append(el('b',value),group('tr-bar',bar),weekdays[i]);list.append(li);
    });
    return group('tr-plot',el('h3','Daily minutes'),list,
      note([s.days.some(d=>d.coverage==='outside')?'— Upcoming':'',s.days.some(d=>d.duration_status==='partial')?'* Known minutes only':'',
        s.days.some(d=>d.duration_status==='unavailable')?'? Missing duration':''].filter(Boolean).join(' · ')));
  }
  const measures=[
    ['total_runs','Sessions',String],['total_duration_seconds','Total duration',mins],
    ['average_duration_seconds','Average run',mins],['average_hr_bpm','Average HR',hr],
    ['longest_duration_seconds','Longest run',mins],['active_days','Active days',String]
  ];
  function insight(item,partial){
    const end=partial?' so far this week':' that week';
    const prior=partial?'the same elapsed period last week':'the previous week';
    const n=item.count;
    switch(item.id){
      case 'no_recorded_runs':return 'No confirmed runs recorded'+end+'.';
      case 'active_days':return 'You recorded runs on '+n+(n===1?' day':' days')+end+'.';
      case 'run_count_difference':return n===0?'You recorded as many runs as in '+prior+'.':
        'You recorded '+Math.abs(n)+(n>0?' more':' fewer')+(Math.abs(n)===1?' run':' runs')+' than in '+prior+'.';
      case 'duration_change':return 'Recorded running time '+(item.pct===0?'was unchanged':(item.pct>0?'increased':'decreased')+' by '+pct(Math.abs(item.pct)))+' compared with '+prior+'.';
      case 'longest_known_run':return 'Your longest measured run'+end+' was '+mins(item.seconds)+'.';
      case 'rated_share':return pct(item.pct)+' of rated runs were '+item.level.toLowerCase()+' intensity ('+n+' of '+item.rated_runs+').';
    }
  }
  function weekly(host,data,detail){
    const {selected:s,previous:p,comparison:c,partial_week:partial,latest_run:last}=data;
    const span=w=>day(w.week_start)+' – '+day(w.week_end);
    if(detail){
      weekDate=s.week_start;
      const next=shift(weekDate,7),prev=shift(weekDate,-7);
      host.append(group('tr-head',nav(span(s),prev<'1001-01-01'?null:prev,
        partial||next>data.computed_at.slice(0,10)||next>'9998-12-31'?null:next,
        date=>load('analysis',date,true),'week'),button('This week',()=>load('analysis','',true))));
    }else host.append(group('tr-head',el('h2','This week'),note(span(s))));
    host.append(note((partial?'Partial week · through '+day(data.computed_at.slice(0,10))+' at '+clock(data.computed_at):'Completed week')+
      ' MYT · '+(partial?'Compared with the same elapsed period last week.':'Compared with the previous week.')));
    const metrics=group('tr-metrics');
    for(const [key,label,format] of measures.slice(0,detail?6:4)){
      const delta=c[key]?.difference;
      const title=key==='total_duration_seconds'&&s.duration_status==='partial'?'Known duration':label;
      const metric=group('tr-metric',note(title),el('strong',format(s[key])));
      if(!detail&&['total_runs','total_duration_seconds'].includes(key)){
        metric.append(note(delta==null?'Change unavailable':signed(delta,format)+(key==='total_runs'?(Math.abs(delta)===1?' session':' sessions'):'')+' vs last week'));
      }
      metrics.append(metric);
    }
    const main=group('tr-split',metrics,chart(s));host.append(main);
    if(!s.total_runs)host.append(note('No confirmed runs recorded in this period. Missing entries do not establish inactivity.'));
    else if(detail||s.runs_with_duration!==s.total_runs||s.runs_with_hr!==s.total_runs)
      host.append(note('Measured duration on '+s.runs_with_duration+' of '+s.total_runs+' runs · Average HR from '+s.runs_with_hr+' of '+s.total_runs+' runs.'));
    if(s.predates_account||p.predates_account)host.append(note('Part of the comparison predates your account. Some changes are unavailable.'));
    if(!s.total_runs&&!detail)host.append(button('Add or import a run',()=>{location.hash='recommendation';}));
    if(!detail){
      if(last)host.append(group('tr-latest',el('h3','Latest confirmed run · '+day(last.run_date)),record(last,'latest')));
      return;
    }
    const insights=el('ul',null,'tr-insights');
    for(const item of data.insights){const line=insight(item,partial);if(line)insights.append(el('li',line));}
    if(insights.childElementCount)host.append(el('h3','Personalised insights'),insights);
    host.append(el('h3','Previous week · '+span(p)),note(partial?'Both periods stop at the same weekday and time.':'Both weeks cover Monday to Sunday.'));
    const rows=group('tr-comparison');
    const row=(...cells)=>rows.append(group('tr-line',...cells.map(v=>el('span',v))));
    row('Measure','Selected','Previous','Change');
    for(const [key,label,format] of measures){
      const delta=c[key];
      const value=w=>format(w[key])+(key==='total_duration_seconds'&&w.duration_status==='partial'?' known':'');
      row(label,value(s),value(p),delta?.difference==null?'—':signed(delta.difference,format)+' · '+signed(delta.change_pct,pct));
    }
    host.append(rows,note('— Change unavailable. Missing measurements, no previous baseline or incomplete account history can limit comparisons.'),
      note('Previous week with duration: '+p.runs_with_duration+' of '+p.total_runs+' runs. With HR: '+p.runs_with_hr+' of '+p.total_runs+'.'),
      el('h3','Recorded intensity'),note('Shares use rated runs only. Selected week: '+s.rated_runs+' rated, '+(s.total_runs-s.rated_runs)+' unrated. Previous: '+p.rated_runs+' rated, '+(p.total_runs-p.rated_runs)+' unrated.'));
    for(const level of levels){
      const v=s.intensity[level],old=p.intensity[level],diff=c.intensity[level];
      const line=group('tr-row',dot(level),el('strong',level),el('span',v.count+' · '+pct(v.pct)));
      const meter=el('meter');meter.max=100;meter.value=v.pct??0;meter.setAttribute('aria-label',level+' share');meter.className=level;
      if(v.pct!=null)line.append(meter);
      host.append(line,note('Previous: '+old.count+' · '+pct(old.pct)+' | Count change: '+signed(diff.difference)+' · '+signed(diff.change_pct,pct)+
        ' | Share change: '+signed(diff.percentage_points,x=>x.toFixed(1)+' percentage points')));
    }
    const rec=s.recommendations;
    host.append(el('h3','Saved experimental assessments · '+rec.total),
      note('By assessment time, including hypothetical comparisons. These counts do not measure exercise or adherence.'),
      group('tr-directions',...['Increase','Maintain','Reduce'].map(k=>el('strong',k+' '+rec.directions[k]))));
  }
  function reset(){
    epoch++;month=selected=weekDate='';historyRun=null;returnToCalendar=false;
    for(const key of ['calendar','analysis','week','history'])$(key).replaceChildren();
    $('history').hidden=true;$('analysis').parentElement.open=false;
  }
  function route(){
    epoch++;
    if(location.hash!=='#dashboard')returnToCalendar=false;
    if(!user())return;
    if(location.hash!=='#workout-history'){
      historyRun=null;$('history').hidden=true;$('history').replaceChildren();
    }
    if(location.hash==='#workout-history'&&historyRun){
      const h=$('history');h.hidden=false;
      h.replaceChildren(el('h2','Selected run · '+day(historyRun.run_date||historyRun.started_at.slice(0,10))),note('Confirmed · Malaysia time'),record(historyRun,'history'));
      h.focus({preventScroll:true});h.scrollIntoView({block:'nearest'});
    }
    if(!document.getElementById('app-view').hidden&&!document.getElementById('field').hidden){
      load('week');load('calendar',month);
    }else if(location.hash==='#analytics'&&$('analysis').parentElement.open)load('analysis',weekDate);
  }
  $('analysis').parentElement.addEventListener('toggle',e=>{
    if(e.target.open&&user()&&location.hash==='#analytics')load('analysis',weekDate);
  });
  window.addEventListener('stride-user',()=>{reset();queueMicrotask(route);});
  window.addEventListener('hashchange',route);
  for(const event of ['stride-polar-imported','stride-workout-changed','stride-assessment-saved']){
    window.addEventListener(event,()=>{if(location.hash==='#dashboard'||location.hash==='#analytics')route();
      else if(location.hash==='#workout-history')$('history').hidden=true;});
  }
  window.addEventListener('pageshow',e=>{if(e.persisted)route();});
  // Recheck ownership and elapsed time after returning from another tab.
  document.addEventListener('visibilitychange',()=>{
    if(document.hidden){epoch++;return;}
    if(location.hash==='#workout-history'&&historyRun){
      const snapshot=historyRun;
      $('history').hidden=true;
      read('history','/api/workouts/'+encodeURIComponent(snapshot.id),({record:r})=>{
        if(r.id===snapshot.id&&r.revision===snapshot.revision&&r.review_status==='confirmed')$('history').hidden=false;
        else historyRun=null;
      },()=>{historyRun=null;});
    }else if(location.hash==='#dashboard'||location.hash==='#analytics')route();
  });
  route();
})();
