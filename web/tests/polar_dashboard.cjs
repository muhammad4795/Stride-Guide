// Offline controller tests: no credentials, provider calls, records or database.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = name => fs.readFileSync(path.join(__dirname,'../public/assets/js',name),'utf8');
const tick = () => new Promise(resolve=>setImmediate(resolve));
function setup() {
  const listeners={}, nodes={}, calls=[], emitted=[], navigations=[];
  let user={id:'test-owner'}, dirty=false, now=Date.parse('2026-11-12T12:00:00+08:00'), mode='ok', release;
  const node = id => nodes[id] ||= {textContent:'',hidden:false,disabled:false,checked:false,className:'',events:{},
    addEventListener(name,fn){this.events[name]=fn;},setAttribute(){},focus(){this.focused=true;}};
  const win={strideAuth:{getUser:()=>user},strideRecords:{hasUnsavedChanges:()=>dirty},
    location:{assign:url=>navigations.push(url)},
    addEventListener(name,fn){(listeners[name] ||= []).push(fn);},
    dispatchEvent(event){emitted.push(event); for(const fn of listeners[event.type]||[])fn(event);}};
  class Clock extends Date { static now(){return now;} }
  const ctx={window:win,document:{hidden:false,getElementById:node},Date:Clock,Intl,URL,AbortController,TypeError,
    CustomEvent:class {constructor(type,options){this.type=type;this.detail=options.detail;}},setTimeout:()=>1,clearTimeout(){},setInterval(){},
    fetch:async(url,options)=>{
      calls.push({url,options});
      if(url.endsWith('csrf'))return {ok:true,json:async()=>({data:{csrf_token:'test-token'}})};
      if(mode==='defer') await new Promise(resolve=>release=resolve);
      if(mode==='network')throw new TypeError('fetch failed');
      const code=mode==='rate'?429:mode==='csrf'?403:mode==='unauthorized'?401:mode==='reauthorize'?409:200;
      const data=url.endsWith('connect')&&!url.endsWith('disconnect') ? {authorization_url:mode==='bad-url'?'https://example.test/steal':'https://flow.polar.com/oauth2/authorization?fixture=1'} : url.endsWith('disconnect') ? {state:'disconnected',saved_workouts_retained:true,polar_consent_revoked:false} : {imported:1,duplicates:2,skipped_not_running:6,skipped_invalid:0,imported_with_missing_measurements:1};
      return {ok:code===200,status:code,headers:{get:()=> '900'},json:async()=>({data,error:{code:mode==='reauthorize'?'polar_reauthorize':'fixture'}})};
    }};
  vm.createContext(ctx); vm.runInContext(source('polar-auto.js'),ctx); vm.runInContext(source('polar-controls.js'),ctx);
  const send=(type,detail)=>win.dispatchEvent(new ctx.CustomEvent(type,{detail}));
  return {nodes,calls,emitted,navigations,ctx,win,node,send,
    status:async(state='connected',extra={})=>{send('stride-polar-status',{available:true,state,...extra});await tick();},
    click:async id=>{await node(id).events.click();await tick();},
    consent(){node('polar-consent').checked=true;node('polar-consent').events.change();},
    dirty:value=>dirty=value, mode:value=>mode=value, advance:ms=>now+=ms, release:()=>release(),
    logout(){user=null;send('stride-user',null);},account(){user={id:'other'};send('stride-user',user);}
  };
}
async function tests() {
  {
    const f=setup(); await f.status('not_connected');
    assert.equal(f.node('polar-connect').disabled,true);await f.click('polar-connect');assert.equal(f.calls.length,0);
    f.consent();f.dirty(true);await f.click('polar-connect');assert.equal(f.calls.length,0);assert.match(f.node('polar-action-message').textContent,/Save your run/);
    f.dirty(false);await f.click('polar-connect');assert.equal(f.navigations.length,1);assert.equal(f.calls[1].options.body,'{"consent":true}');
    assert.equal(f.calls[1].options.headers['X-CSRF-Token'],'test-token');
    console.log('PASS consent and unsaved-edit guards; exact connect body, CSRF and allowlisted redirect');
  }
  {
    const f=setup();await f.status('not_connected');f.consent();f.mode('bad-url');await f.click('polar-connect');assert.equal(f.navigations.length,0);
    f.mode('defer');const action=f.click('polar-connect');await tick();f.dirty(true);f.release();await action;
    assert.equal(f.navigations.length,0);assert.match(f.node('polar-action-message').textContent,/new edits/);
    console.log('PASS unexpected authorization URLs and edits during connect cannot redirect');
  }
  {
    const f=setup();await f.status();assert.equal(f.calls.length,2);assert.match(f.node('polar-auto-message').textContent,/6 other or unrecognized/);
    assert.equal(f.emitted.filter(e=>e.type==='stride-polar-imported').length,1);
    assert.equal(f.node('polar-import').disabled,true);await f.click('polar-import');assert.equal(f.calls.length,2);
    f.advance(60001);f.mode('defer');const pending=f.click('polar-import');await tick();await f.status();await f.click('polar-import');assert.equal(f.calls.length,4);
    assert.equal(f.node('polar-disconnect').disabled,true);f.release();await pending;
    assert.equal(f.emitted.filter(e=>e.type==='stride-polar-imported').length,2);
    console.log('PASS one import coordinator: automatic/manual exclusion, cooldown and counts');
  }
  {
    const f=setup();f.mode('rate');await f.status();f.advance(60001);await f.click('polar-import');assert.equal(f.calls.length,2);
    f.advance(240001);await f.status();assert.equal(f.calls.length,2);assert.equal(f.node('polar-import').disabled,true);
    f.advance(600001);f.mode('ok');await f.status();assert.equal(f.calls.length,4);
    console.log('PASS Retry-After blocks manual and automatic retries');
  }
  {
    const f=setup();await f.status('connected',{next_import_at:'2026-11-12T13:00:00+08:00'});assert.equal(f.calls.length,0);
    f.dirty(true);await f.click('polar-disconnect');assert.equal(f.calls.length,0);assert.equal(f.node('polar-disconnect-confirm').hidden,false);
    await f.click('polar-disconnect-cancel');assert.equal(f.calls.length,0);
    await f.click('polar-disconnect');await f.click('polar-disconnect-yes');assert.equal(f.calls[1].url,'/api/polar/disconnect');
    assert.equal(f.calls[1].options.body,'{}');assert.match(f.node('polar-action-message').textContent,/consent has not been revoked/);
    assert.equal(f.node('polar-connect').disabled,true);assert.equal(f.node('polar-import').hidden,true);
    console.log('PASS disconnect requires confirmation, retains edits and resets consent');
  }
  for(const mode of ['network','csrf','unauthorized','reauthorize']) {
    const f=setup();f.mode(mode);await f.status();assert.equal(f.emitted.filter(e=>e.type==='stride-polar-imported').length,0);
    assert.notEqual(f.node('polar-auto-message').textContent,'');
    await f.status(null,{available:false});assert.equal(f.node('polar-import').hidden,true);
    console.log('PASS '+mode+' shows no successful import and unavailable status disables controls');
  }
  {
    const f=setup();f.mode('defer');const pending=f.status();await tick();f.account();f.release();await pending;await tick();
    assert.equal(f.emitted.filter(e=>e.type==='stride-polar-imported').length,0);assert.equal(f.node('polar-auto-message').textContent,'');
    await f.status('reauthorize');assert.equal(f.node('polar-connect').textContent,'Reconnect Polar');
    f.consent();f.logout();assert.equal(f.node('polar-consent').checked,false);assert.equal(f.node('polar-connect').disabled,true);
    console.log('PASS account changes suppress late imports; reconnect/logout reset');
  }
  const recordSource=source('records.js');
  assert.match(recordSource,/if \(owner === event.detail.owner\) refreshLists\(\)/);
  assert.match(recordSource,/s\.dirty \|\| s\.context \|\| s\.pending \|\| s\.busy/);
  assert.match(recordSource,/strideWorkoutGroups\(data.items\)/);
  console.log('PASS record refresh integration retains owner scope, unsaved guards and grouping');
}
tests().catch(error=>{console.error(error);process.exitCode=1;});

