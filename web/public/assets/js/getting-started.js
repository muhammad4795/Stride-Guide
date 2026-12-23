(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  if (!$('getting-started')) return;
  let owner='', version=0, progress=[null,null,null], preference={}, storageOK=true;
  const key=()=>`stride:getting-started:v1:${owner}`;
  const node=(tag,text)=>{const el=document.createElement(tag);el.textContent=text;return el;};
  function persist(){try{localStorage.setItem(key(),JSON.stringify(preference));}catch{storageOK=false;}}
  function render(message='') {
    const done=[...progress,progress[2]===true && preference.viewed===true];
    if(done.every(v=>v===true) && !preference.completed){preference.completed=true;preference.collapsed=true;persist();}
    $('guide-body').hidden=preference.collapsed===true;
    $('guide-toggle').textContent=preference.collapsed?'Getting started help':'Collapse guide';
    $('guide-toggle').setAttribute('aria-expanded',String(!preference.collapsed));
    $('guide-status').textContent=message || `${done.filter(v=>v===true).length} of 4 steps complete${storageOK?'':'. Browser preferences could not be saved; this choice lasts for this visit.'}`;
    $('guide-steps').replaceChildren();
    ['Add a run','Review and confirm a run','Get an experimental recommendation using current sleep and stress','View the saved assessment in Analytics'].forEach((label,i)=>{
      const li=node('li',`${done[i]===true?'✓ Completed — ':done[i]===null?'Checking — ':''}${label}`);
      if(done[i]===true)li.className='is-complete';$('guide-steps').append(li);
    });
    $('guide-actions').replaceChildren();
    const action=(label,fn,primary=true)=>{const b=node('button',label);b.type='button';b.className=`button button--${primary?'primary':'secondary'}`;b.onclick=fn;$('guide-actions').append(b);};
    const route=hash=>{location.hash=hash;};
    if(progress[0]===false){
      action('Connect Polar',()=>route('#polar'));
      action('Add manually',()=>window.strideRecords?.openManualEntry());
    } else if(progress[1]===false)action('Review a run',()=>route('#recommendation'));
    else if(progress[2]===false)action('Get experimental recommendation',()=>route('#recommendation'));
    else if(progress[2]===true && !done[3])action('View in Analytics',openHistory);
    if(progress.some(v=>v===null))action('Refresh progress',refresh,false);
    // Avoid competing dashboard calls to action while the guide is expanded.
    $('dashboard-primary').hidden=!preference.collapsed;
    $('today-start-help').hidden=false;
  }
  function openHistory(){window.strideAnalytics?.open('history');location.hash='#analytics';}
  async function get(path){const r=await fetch(path,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(20000)});const j=await r.json();if(!r.ok||!j.data)throw new Error('unavailable');return j.data;}
  async function refresh(){
    if(!owner)return;
    const ticket=++version,expected=owner;
    progress=[null,null,null];render('Checking saved progress…');
    const identity=async()=>{const d=await get('/api/auth/me');if(String(d.user?.id)!==expected)throw new Error('account');};
    try{
      await identity(); if(ticket!==version)return;
      const results=await Promise.allSettled([
        (async()=>{let run=false,confirmed=false,page=1;
          while(true){const d=await get('/api/workouts?limit=20&page='+page);if(ticket!==version)throw new Error('changed');
            if(!Array.isArray(d.items)||!Number.isInteger(d.total)||!Number.isInteger(d.limit)||d.limit<1||d.page!==page)throw new Error('shape');
            for(const r of d.items){if(window.strideRunReference.isRunning(r)&&r.review_status!=='rejected'){run=true;if(r.review_status==='confirmed')confirmed=true;}}
            if(confirmed||page*d.limit>=d.total)return [run,confirmed];
            if(!d.items.length||page>=500)throw new Error('incomplete');page++;
          }
        })(),
        get('/api/recommendation-history?limit=1&page=1').then(d=>{if(!Number.isInteger(d.total)||d.total<0)throw new Error('shape');return d.total>0;})
      ]);
      await identity();if(ticket!==version)return;
      progress=[...(results[0].status==='fulfilled'?results[0].value:[null,null]),results[1].status==='fulfilled'?results[1].value:null];
      render(progress.some(v=>v===null)?'Some saved progress could not be checked. Refresh to try again.':'');
    }catch{if(ticket===version){progress=[null,null,null];render('Progress could not be checked. Refresh or sign in again.');}}
  }
  function reset(){version++;owner=String(window.strideAuth?.getUser()?.id||'');progress=[null,null,null];preference={};storageOK=true;
    if(owner){try{const p=JSON.parse(localStorage.getItem(key()));if(p&&typeof p==='object')preference={collapsed:p.collapsed===true,viewed:p.viewed===true,completed:p.completed===true};}catch{storageOK=false;}}
    render();if(owner)refresh();
  }
  $('guide-toggle').onclick=()=>{preference.collapsed=!preference.collapsed;persist();render();};
  window.addEventListener('stride-user',reset);
  ['stride-workout-changed','stride-assessment-saved'].forEach(name=>window.addEventListener(name,refresh));
  window.addEventListener('stride-polar-imported',e=>{if(String(e.detail.owner)===owner)refresh();});
  window.addEventListener('hashchange',()=>{if(location.hash==='#dashboard')refresh();});
  window.addEventListener('stride-assessments-viewed',e=>{if(owner && String(e.detail.owner)===owner){preference.viewed=true;persist();render();}});
  $('rec-analytics-link').onclick=()=>{window.strideAnalytics?.open('history');};
  reset();
})();
