const assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
const source=fs.readFileSync(path.join(__dirname,'../public/assets/js/rule-test.js'),'utf8');
const samples=JSON.parse(fs.readFileSync(path.join(__dirname,'rule_preview_results.json'),'utf8').replace(/^\uFEFF/,''));
const tick=()=>new Promise(r=>setImmediate(r));
function setup(integrated=false, storage=new Map(), simplified=false){
 const nodes={},events={},calls=[];let account='1',failure='',delay=null,persistence='not_enabled',saveFailure='',identityDelay=null,now=Date.parse('2026-11-13T10:00:00+08:00');
 const get=id=>nodes[id]??={value:'',checked:false,hidden:true,textContent:'',disabled:false,options:[],validity:{badInput:false},listeners:{},attrs:{},addEventListener(n,f){this.listeners[n]=f},replaceChildren(...options){this.value='';this.options=options},add(option){this.options.push(option)},setAttribute(k,v){this.attrs[k]=v},removeAttribute(k){delete this.attrs[k]},focus(){this.focused=true}};
 const row=structuredClone(samples['1:8:2'].reference);
 if(integrated){get('recommendation-page').querySelector=selector=>get(selector.slice(5));get('test').tagName='DIV';get('submit').type='button';get('condition-mode').type='hidden';get('condition-mode').value='current';}
 if(simplified){get('recommendation-page').dataset={flow:'simple'};}
 const create=()=>({children:[],style:{},append(...nodes){this.children.push(...nodes)},setAttribute(){},focus(){}});
 if(simplified){get('run-cards').append=function(n){this.options.push(n)};get('run-cards').querySelector=()=>null;}
 const ctx={location:{hash:'#recommendation'},document:{createElement:create,getElementById:get,addEventListener:(n,f)=>events[n]=f,hidden:false},window:{addEventListener:(n,f)=>events[n]=f,sessionStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value),removeItem:key=>storage.delete(key)}},CustomEvent:class{constructor(type,options){this.type=type;this.detail=options?.detail}},Intl,Date:class extends Date{constructor(v){super(v===undefined?now:v)}static now(){return now}},setInterval:fn=>events.midnight=fn,Option:class{constructor(text,value){this.text=text;this.value=value}},AbortSignal,
 fetch:async(url,opts)=>{calls.push({url,opts});let data;
  if(url.endsWith('/me')){data={user:{id:account}};if(identityDelay)await identityDelay;}
  else if(url.endsWith('/csrf'))data={csrf_token:'test'};
  else if(url.startsWith('/api/workouts/'))data={record:row};
  else if(url.includes('assessment_context'))data={assessment_token:'context',observed_at:new Date(now).toISOString()};
  else if(opts.method==='POST'){
   if(delay)await delay;
   if(failure==='network')throw new Error('Failed to fetch');
   if(failure)return {ok:false,json:async()=>({error:{code:failure,message:'Test rejection',fields:failure==='missing_information'?{stress_level:'Choose stress'}:{}}})};
   const b=JSON.parse(opts.body);data=structuredClone(samples[`1:${b.sleep_hours}:${b.stress_level}`]);
   data.temporary_condition.mode=b.condition_mode;
   data.temporary_condition.observed_at=new Date(now).toISOString();
   data.reference={...row};
   data.persistence={state:persistence,saved:persistence==='saved',history_id:persistence==='saved'?'101':null,replayed:persistence==='saved'&&calls.filter(c=>c.opts.method==='POST').length>1};
   if(saveFailure){data.persistence={state:saveFailure,saved:saveFailure==='unknown'?null:false,history_id:null,retry_same_request:true};return {ok:false,status:503,json:async()=>({error:{code:'recommendation_save_failed',message:'Save failure'},data})};}
  }else data={items:[row],total:1,limit:20};
  return {ok:true,json:async()=>({data})};}};
 vm.createContext(ctx);
 vm.runInContext(fs.readFileSync(path.join(__dirname,'../public/assets/js/run-reference.js'),'utf8'),ctx);
 vm.runInContext(source,ctx);
 return {get,events,calls,row,ctx,signIn:()=>{ctx.window.strideAuth={getUser:()=>({id:account})};events['stride-user']();},account:v=>account=v,fail:v=>failure=v,persist:v=>persistence=v,saveFailure:v=>saveFailure=v,day:()=>now+=86400000,deferIdentity:()=>{let release;identityDelay=new Promise(r=>release=r);return release},defer:()=>{let release;delay=new Promise(r=>release=r);return release},ready:async(sleep='8',stress='2')=>{await tick();get('run').value='1';get('run').onchange();get('condition-mode').value='hypothetical';get('sleep').value=sleep;get('stress').value=stress;await get('prepare').onclick();get('ack').checked=true;get('ack').listeners.input();},submit:()=>get('test').onsubmit({preventDefault(){}})};
}
(async()=>{
 let f=setup();await tick();await f.get('prepare').onclick();assert.match(f.get('run-error').textContent,/Choose/);assert.match(f.get('sleep-error').textContent,/Enter/);assert.match(f.get('stress-error').textContent,/Choose/);assert.equal(f.calls.filter(c=>c.url.includes('assessment_context')).length,0);
 await f.ready('0','2');assert.equal(f.get('sleep-error').textContent,'');f.get('stress').value='2.5';await f.get('prepare').onclick();assert.match(f.get('stress-error').textContent,/whole/);console.log('PASS missing fields, zero sleep, invalid integer stress before requests');
 f=setup();await f.ready();await f.submit();const posted=JSON.parse(f.calls.find(c=>c.opts.method==='POST').opts.body);assert.deepEqual(posted,{workout_id:'1',expected_revision:2,expected_owner:'1',sleep_hours:8,stress_level:2,condition_mode:'hypothetical',assessment_token:'context',context_confirmed:true});assert.equal(f.get('heading').textContent,'Increase');assert.equal(f.get('duration-change').textContent,'Increase');assert.equal(f.get('intensity-change').textContent,'Unchanged');assert.match(f.get('timing').textContent,/1680.251/);assert.match(f.get('limitations').textContent,/not establish readiness/);assert.equal(f.get('result').hidden,false);assert.equal(f.get('submit').disabled,true);console.log('PASS actual backend fixture display, exact request, optional HR, consumed context');
 f.get('sleep').listeners.input();assert.equal(f.get('result').hidden,true);assert.equal(f.get('ack').checked,false);await f.submit();assert.match(f.get('cutoff-error').textContent,/fresh/);
 for(const event of ['visibilitychange','pageshow','midnight']){await f.ready();if(event==='midnight')f.day();f.events[event]({persisted:true});assert.equal(f.get('ack').checked,false);assert.equal(f.get('result').hidden,true);}console.log('PASS edits, resume, cached-page return and Malaysia midnight invalidate results');
 for(const error of ['network','stale_record','assessment_context_expired','csrf_failed','reference_context_limitation','missing_information']){f=setup();await f.ready();f.fail(error);await f.submit();assert.equal(f.get('result').hidden,true);assert.equal(f.get('sleep').value,'8');assert.equal(f.get('stress').value,'2');assert.equal(f.get('submit').disabled,true);assert.notEqual(f.get('message').textContent,'');}console.log('PASS service, stale, cutoff, CSRF, reference and field errors keep answers');
 f=setup();await f.ready();f.account('2');await f.submit();assert.equal(f.get('sleep').value,'');assert.equal(f.get('condition-mode').value,'');assert.equal(f.calls.filter(c=>c.opts.method==='POST').length,0);assert.equal(f.get('result').hidden,true);console.log('PASS account changes clear previous data and prevent submission');
 f=setup();await f.ready();let release=f.defer();const pending=f.submit();await tick();f.get('sleep').value='6';f.get('sleep').listeners.input();release();await pending;assert.equal(f.get('result').hidden,true);console.log('PASS edits during a request suppress its outdated result');
 f=setup();await tick();f.row.review_status='pending';await f.ready();assert.match(f.get('run-error').textContent,/confirm/);assert.equal(f.calls.filter(c=>c.url.includes('assessment_context')).length,0);console.log('PASS incomplete reference is distinct from condition answers');
 f=setup(true);await f.ready();f.get('condition-mode').value='current';await f.get('prepare').onclick();f.get('ack').checked=true;assert.equal(f.get('test').onsubmit,undefined,'workout forms must not bubble into recommendation submission');await f.get('submit').onclick({preventDefault(){}});assert.equal(f.get('result').hidden,false);assert.equal(JSON.parse(f.calls.find(c=>c.opts.method==='POST').opts.body).condition_mode,'current');f.events.hashchange();assert.equal(f.get('result').hidden,true);assert.equal(f.get('sleep').value,'8');f.events['stride-workout-changed']();assert.equal(f.get('ack').checked,false);console.log('PASS integrated IDs, current conditions, button submission, history navigation and workout changes');
 for(const mode of ['current','hypothetical']){
   f=setup();await f.ready();f.get('condition-mode').value=mode;
   await f.get('prepare').onclick();f.get('ack').checked=true;await f.submit();
   f.events.hashchange();
   assert.equal(f.get('today-recommendation-summary').textContent,mode==='current'?'Increase · Experimental':'No recommendation yet');
   if(mode==='current')assert.match(f.get('today-recommendation-reference').textContent,/Compared with Polar run #1/);
   f.day();f.events.midnight();
   assert.equal(f.get('today-recommendation-summary').textContent,'No recommendation yet');
 }
 console.log('PASS dashboard shows current recommendations across navigation and clears them at Malaysia midnight');
 const storage=new Map();
 f=setup(false,storage);await f.ready();f.get('condition-mode').value='current';
 await f.get('prepare').onclick();f.get('ack').checked=true;await f.submit();
 const refreshed=setup(false,storage);await tick();refreshed.signIn();await tick();
 assert.equal(refreshed.get('today-recommendation-summary').textContent,'Increase · Experimental');
 const changed=setup(false,storage);changed.row.revision++;await tick();changed.signIn();await tick();
 assert.equal(changed.get('today-recommendation-summary').textContent,'No recommendation yet');
 changed.events['stride-use-run']({detail:{...changed.row,id:'99'}});
 assert.equal(changed.get('run').value,'99');assert.equal(changed.get('sleep').focused,true);
 console.log('PASS dashboard restores a same-account result after refresh, drops stale revisions and carries a confirmed run to conditions');
 f=setup();await tick();f.row.source='manual';f.row.sport_type='running';
 await f.ready();await f.submit();
 assert.equal(f.get('result').hidden,false);
 assert.match(f.get('timing').textContent,/Manual run #1/);
 for(const sport of [null,'','   ','Running','cycling','TRIATHLON_RUNNING']){
   f=setup();await tick();f.row.source='manual';f.row.sport_type=sport;
   await f.ready();assert.notEqual(f.get('run-error').textContent,'');
   assert.equal(f.calls.filter(c=>c.url.includes('assessment_context')).length,0);
 }
 f=setup();await f.ready();f.fail('reference_activity_unclassified');await f.submit();
 assert.match(f.get('run-error').textContent,/Activity type not recorded/);
 assert.equal(f.get('sleep-error').textContent,'');
 console.log('PASS manual running references, unclassified/non-running guards and field-level backend errors');

 for(const state of ['unsaved','unknown']) {
   const pendingStorage=new Map();f=setup(true,pendingStorage);await f.ready();f.saveFailure(state);
   await f.get('submit').onclick({preventDefault(){}});
   assert.equal(f.get('result').hidden,false);assert.match(f.get('save-status').textContent,state==='unsaved'?/Not saved/:/unknown/);
   const original=f.calls.filter(c=>c.opts.method==='POST')[0].opts.body;
   assert.equal(f.get('prepare').disabled,true);assert.equal(f.get('retry').hidden,false);
   f.events.hashchange();f.day();f.events.midnight();
   const retry=setup(true,pendingStorage);await tick();retry.persist('saved');
   assert.equal(retry.get('retry').hidden,false);assert.equal(retry.get('prepare').disabled,true);
   await retry.get('retry').onclick();
   assert.equal(retry.calls.find(c=>c.opts.method==='POST').opts.body,original);
   assert.equal(retry.calls.filter(c=>c.url.includes('assessment_context')).length,0);
   assert.match(retry.get('save-status').textContent,/Saved assessment #101/);
   assert.equal(pendingStorage.has('stride:pending-assessment:1'),false);
 }
 console.log('PASS unsaved/unknown response data, reload recovery, exact-body retry without new cutoff and confirmed Saved state');
 const pendingStorage=new Map();f=setup(true,pendingStorage);await f.ready();f.fail('network');await f.get('submit').onclick({preventDefault(){}});
 assert.match(f.get('save-status').textContent,/unknown/);const original=f.calls.find(c=>c.opts.method==='POST').opts.body;
 f.account('2');await f.get('retry').onclick();assert.equal(f.calls.filter(c=>c.opts.method==='POST').length,1);assert.equal(f.get('save-panel').hidden,true);assert.ok(pendingStorage.has('stride:pending-assessment:1'));
 const sameOwner=setup(true,pendingStorage);await tick();sameOwner.persist('saved');await sameOwner.get('retry').onclick();assert.equal(sameOwner.calls.find(c=>c.opts.method==='POST').opts.body,original);
 console.log('PASS lost response recovery is owner-scoped; another account cannot replay or see it');
 f=setup(true);await f.ready();f.persist('saved');release=f.defer();const saving=f.get('submit').onclick({preventDefault(){}});await tick();assert.match(f.get('save-status').textContent,/saving/);assert.equal(f.get('retry').disabled,true);f.events.hashchange();release();await saving;assert.match(f.get('save-status').textContent,/Saved/);assert.equal(f.get('result').hidden,true);
 console.log('PASS saving progress and navigation resolve persistence without resurfacing an outdated result');

 f=setup(true);await f.ready();const releaseIdentity=f.deferIdentity();const oldAccountSubmission=f.get('submit').onclick({preventDefault(){}});await tick();f.account('2');f.signIn();releaseIdentity();await oldAccountSubmission;await tick();assert.equal(f.calls.filter(c=>c.opts.method==='POST').length,0);assert.equal(f.get('save-panel').hidden,true);assert.equal(f.get('sleep').value,'');
 console.log('PASS account switch during identity check cannot restore or send the previous owner request');

 f=setup(true,new Map(),true);await tick();assert.equal(f.calls.some(c=>c.url.includes('assessment_context')),false);assert.equal(f.get('sleep').value,'');assert.equal(f.get('stress').value,'');
 f.get('run-cards').options[0].onclick();await tick();assert.equal(f.calls.filter(c=>c.url.includes('assessment_context')).length,1);assert.match(f.get('cutoff').textContent,/Assessment time/);
 await f.get('submit').onclick({preventDefault(){}});assert.match(f.get('sleep-error').textContent,/Enter/);assert.match(f.get('stress-error').textContent,/Choose/);assert.equal(f.calls.filter(c=>c.opts.method==='POST').length,0);
 f.get('sleep').value='8';f.get('sleep').listeners.input();f.get('stress').value='2';f.get('stress').listeners.input();f.persist('saved');await f.get('submit').onclick({preventDefault(){}});
 assert.equal(f.calls.filter(c=>c.url.includes('assessment_context')).length,1);assert.equal(f.calls.filter(c=>c.opts.method==='POST').length,1);assert.equal(f.get('result').hidden,false);assert.equal(f.get('output').hidden,false);assert.match(f.get('save-status').textContent,/Saved/);
 console.log('PASS simple confirmed flow: one selection, blank required fields, displayed server cutoff, one deliberate result action');
 f=setup(true,new Map(),true);await tick();f.row.review_status='pending';f.events['stride-reference-review']({detail:f.row});assert.equal(f.get('submit').disabled,true);assert.equal(f.calls.some(c=>c.url.includes('assessment_context')),false);
 f.row.review_status='confirmed';f.events['stride-use-run']({detail:f.row});await tick();assert.equal(f.get('run').value,'1');assert.equal(f.get('picker').hidden,true);assert.match(f.get('cutoff').textContent,/Assessment time/);assert.equal(f.get('sleep').focused,true);
 console.log('PASS simple pending confirmation retains explicit reference and continues without reselection');
 f.get('sleep').value='8';f.get('stress').value='2';f.events.hashchange();await tick();assert.equal(f.get('sleep').value,'8');assert.equal(f.get('stress').value,'2');assert.equal(f.calls.filter(c=>c.opts.method==='POST').length,0);assert.match(f.get('cutoff').textContent,/Assessment time/);
 f.day();f.events.midnight();assert.equal(f.get('result').hidden,true);await f.get('submit').onclick({preventDefault(){}});assert.equal(f.calls.filter(c=>c.opts.method==='POST').length,0);assert.match(f.get('message').textContent,/new displayed time/);
 console.log('PASS return and midnight keep answers but require a deliberate action after fresh timing');
 const simpleStorage=new Map();f=setup(true,simpleStorage,true);await tick();f.get('run-cards').options[0].onclick();await tick();f.get('sleep').value='8';f.get('stress').value='2';f.saveFailure('unsaved');await f.get('submit').onclick({preventDefault(){}});const simpleBody=f.calls.find(c=>c.opts.method==='POST').opts.body;assert.match(f.get('save-status').textContent,/Not saved/);assert.equal(f.get('result').hidden,false);
 f=setup(true,simpleStorage,true);await tick();f.persist('saved');await f.get('retry').onclick();assert.equal(f.calls.find(c=>c.opts.method==='POST').opts.body,simpleBody);assert.equal(f.calls.some(c=>c.url.includes('assessment_context')),false);assert.match(f.get('save-status').textContent,/Saved/);
 console.log('PASS simple save-failure reload uses exact original body and never silently prepares or duplicates');
})().catch(e=>{console.error(e);process.exitCode=1});
