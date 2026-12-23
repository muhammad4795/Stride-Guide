(() => {
  const $=s=>document.querySelector(s), all=s=>Array.from(document.querySelectorAll(s));
  // Keep the active task hash when jumping past the navigation.
  $('.skip-link').addEventListener('click',event=>{
    const target=document.getElementById(event.currentTarget.hash.slice(1));
    if(!target)return;
    event.preventDefault();
    target.focus({preventScroll:true});
    target.scrollIntoView({block:'start'});
  });
  const clamp=n=>Math.min(1,Math.max(0,n));
  const pin=$('.pin'), opening=$('.opening'), articles=all('.script article'), frames=all('.frames>div');
  const photoMotion=$('#photo-motion');
  function syncMotion(){
    opening.classList.remove('zoom-opt-in');
    photoMotion.hidden=document.documentElement.dataset.motion!=='off';
    photoMotion.textContent='Enable photo zoom';
    queue();
  }
  photoMotion.onclick=()=>{
    const preference=$('#appearance-motion');
    if(!preference.disabled&&!preference.checked){
      preference.click();
      $('.scroll-cue').focus({preventScroll:true});
    }else{
      // A one-page override for the opening only. Leave device preferences intact.
      const enabled=opening.classList.toggle('zoom-opt-in');
      photoMotion.textContent=enabled?'Disable photo zoom':'Enable photo zoom';
      queue();
    }
  };
  const set=(node,name,value)=>node.style.setProperty('--'+name,value);
  let scheduled=false;
  function paint(){
    scheduled=false;
    if($('#home-view').hidden)return;
    const off=document.documentElement.dataset.motion==='off', phone=innerWidth<=680;
    const height=pin.offsetHeight, top=opening.getBoundingClientRect().top;
    const p=off&&!opening.classList.contains('zoom-opt-in')?0:clamp(-top/Math.max(1,opening.offsetHeight-height)), expand=clamp(p*1.45);
    const t=expand*expand*(3-2*expand);
    const bounds=articles.map(a=>a.getBoundingClientRect().top);
    const last=$('.outlook').getBoundingClientRect().top;
    set(pin,'ix',(phone?16:33)*(1-t)+'%');
    set(pin,'iy',(phone?17:13)*(1-t)+'%');
    set(pin,'round',(1-t)*50+'vw');
    const fill=phone?1.29:Math.max(1,innerWidth/Math.max(innerWidth*.48,height*.59))*1.015;
    set(pin,'sz',1+(fill-1)*t);
    set(pin,'fade',clamp(1-p*3.2));
    set(pin,'zoom',1+p*.65);
    set(pin,'end',clamp((p-.52)*3.5));
    set(pin,'shift',60*(1-clamp((p-.52)*3.5))+'px');
    articles.forEach((article,i)=>{
      const y=bounds[i]/height;
      const show=off?1:clamp((1-y)*2.2);
      set(article,'show',show);
      set(article,'lift',(1-show)*45+'px');
      set(frames[i],'wipe',(off?(y>.36?100:0):100*clamp((y-.04)*1.6))+'%');
      set(frames[i],'drift',(off?0:(clamp((y+1)/2)-.5)*10)+'%');
    });
    set($('.outlook'),'scale',off?1:1+clamp(last/height)*.16);
  }
  function queue(){if(!scheduled){scheduled=true;requestAnimationFrame(paint)}}
  addEventListener('scroll',queue,{passive:true});addEventListener('resize',queue);
  new MutationObserver(syncMotion).observe(document.documentElement,{attributes:true,attributeFilter:['data-motion']});
  syncMotion();
  const menu=$('#short-nav'),trigger=$('#menu-trigger'),account=$('.avatar');
  function toggle(open){menu.classList.toggle('open',open);trigger.setAttribute('aria-expanded',String(open));if(open)account.open=false}
  trigger.onclick=()=>{
    const opening=!menu.classList.contains('open');
    toggle(opening);
    if(opening)menu.querySelector('a').focus({preventScroll:true});
  };
  document.addEventListener('focusin',e=>{
    if(!menu.contains(e.target)&&e.target!==trigger)toggle(false);
    if(!account.contains(e.target))account.open=false;
  });
  document.addEventListener('click',e=>{
    if(!trigger.contains(e.target))toggle(false);
    if(!account.contains(e.target))account.open=false;
  });
  document.addEventListener('keydown',e=>{
    if(e.key==='Escape'&&menu.classList.contains('open')){toggle(false);trigger.focus()}
    if(e.key==='Escape'&&account.open){account.open=false;account.querySelector('summary').focus()}
  });
  const summary=$('#today-recommendation-summary');
  $('#guide-jump').onclick=()=>{
    $('#guide-toggle').focus({preventScroll:true});
    $('#getting-started').scrollIntoView({block:'start'});
  };
  function sync(){
    const value=summary.textContent.split(' · ')[0];
    const known=['Increase','Maintain','Reduce'].includes(value);
    $('#direction').textContent=known?value:'No result yet';
    $('#direction').classList.toggle('empty',!known);
    $('.dashboard-notes details').hidden=!known;
    $('.field-copy small').textContent=known?'Today’s recommendation  /  Experimental':'Your next run  /  Experimental';
  }
  new MutationObserver(sync).observe(summary,{childList:true,subtree:true,characterData:true});sync();
  const zone='Asia/Kuala_Lumpur';
  const hour=date=>Number(new Intl.DateTimeFormat('en-GB',{timeZone:zone,hour:'2-digit',hourCycle:'h23'}).format(date));
  const part=h=>h<12?'morning':h<18?'afternoon':'evening';
  function dashboard(){
    $('#salute').textContent='Good '+part(hour(new Date()));
  }
  function initials(){
    const words=$('#user-name').textContent.trim().split(/\s+/);
    account.querySelector('summary').textContent=words.slice(0,2).map(w=>Array.from(w)[0]).join('').toUpperCase()||'SG';
  }
  new MutationObserver(initials).observe($('#user-name'),{childList:true});
  initials();
  addEventListener('stride-polar-status',event=>{
    const state=event.detail?.state;
    $('#sync-label').textContent=!event.detail?.available?'Polar unavailable':state==='connected'?'Polar connected':state==='reauthorize'?'Reconnect Polar':'Connect Polar';
  });
  addEventListener('stride-user',()=>{
    account.open=false;
    toggle(false);
    $('#sync-label').textContent='Checking Polar…';
    $('.four-weeks').open=false;
    $('.dashboard-notes details').open=false;
    // Login updates the route with replaceState, without firing hashchange.
    queueMicrotask(dashboard);
  });
  $('.four-weeks').addEventListener('toggle',event=>{
    if(event.target.open&&!$('#dashboard-activity-status').textContent&&!$('#dashboard-activity-summary').textContent)$('#dashboard-activity-retry').click();
  });
  addEventListener('stride-polar-imported',dashboard);
  addEventListener('focus',dashboard);
  new MutationObserver(queue).observe($('#home-view'),{attributes:true,attributeFilter:['hidden']});
  addEventListener('hashchange',()=>{queue();dashboard();toggle(false)});
  addEventListener('stride-workout-changed',dashboard);
  paint();dashboard();
})();
/* Share one menu and its keyboard behaviour across signed-in views. */
(() => {
  const field=document.querySelector('#field'), nav=field.querySelector('.field-nav');
  const band=document.createElement('div');
  band.id='journal-nav';
  document.querySelector('#app-view').prepend(band);
  nav.querySelector('nav').setAttribute('aria-label','Primary navigation');
  function sync(){
    const target=field.hidden?band:field;
    if(nav.parentElement!==target){
      if(field.hidden)band.append(nav);
      else field.querySelector('.wide-photo').after(nav);
    }
    band.hidden=!field.hidden;
    const page=document.querySelector('#main-content > [data-page]:not([hidden])')?.dataset.page;
    for(const link of nav.querySelectorAll('nav a')){
      if(link.hash==='#'+page)link.setAttribute('aria-current','page');
      else link.removeAttribute('aria-current');
    }
  }
  const watch=new MutationObserver(sync);
  document.querySelectorAll('#main-content > [data-page]').forEach(el=>watch.observe(el,{attributes:true,attributeFilter:['hidden']}));
  sync();
})();
