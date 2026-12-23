// Run from repository root with node web/tests/training_ui.cjs. No network.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const examples=require('../../docs/TRAINING_API_EXAMPLES.json');
class Node {
  constructor(tag){this.tag=tag;this.children=[];this.style={};this.attrs={};this.textContent='';this.isConnected=true;}
  setAttribute(k,v){this.attrs[k]=v;}
  append(...values){this.children.push(...values);}
  replaceChildren(...values){this.children=values;this.textContent='';}
  addEventListener(){}
  focus(){}
  scrollIntoView(){}
  get childElementCount(){return this.children.length;}
  get text(){return [this.textContent,...this.children.map(n=>n instanceof Node?n.text:n)].join(' ');}
  get nodes(){return [this,...this.children.flatMap(n=>n instanceof Node?n.nodes:[])];}
}
const ids={},get=id=>ids[id]??=new Node('section');
get('training-analysis').parentElement=new Node('details');
let owner='',reply=null,calls=[],submitted=0,stale=false;
const auth={getUser:()=>({id:owner}),request:async(path,opts)=>{
  assert(!opts.method||opts.method==='GET');calls.push(path);
  const data=path==='/api/auth/me'?{user:{id:owner}}:await reply(path);
  return {ok:true,result:{data}};
}};
const context={window:{strideAuth:auth,addEventListener(){},strideRunReference:{isRunning:()=>true},
  strideCalendarReference:r=>{submitted++;assert.equal(r.id,'2');return '';}},
  document:{getElementById:get,querySelectorAll:()=>[],createElement:t=>new Node(t),addEventListener(){}},
  location:{hash:'#dashboard'},AbortSignal,queueMicrotask};
const src=fs.readFileSync('web/public/assets/js/training.js','utf8');
vm.runInNewContext(src.replace(/  route\(\);\s*\}\)\(\);\s*$/,'  window.test={calendar,weekly,shift,insight,load,reset};\n})();'),context);
const {calendar,weekly,shift,insight,load,reset}=context.window.test;
const draw=(name,detail=true)=>{const host=new Node();weekly(host,examples[name].data,detail);return host;};
const partial=draw('partial_week');
assert.match(partial.text,/same elapsed period/);
assert.match(partial.text,/100.0%/);
assert.match(partial.text,/66.7%/);
assert.match(partial.text,/Increase 1 Maintain 1 Reduce 1/);
assert.equal(partial.nodes.filter(n=>n.attrs['aria-label']?.includes('Outside elapsed')).length,4);
assert.equal(partial.nodes.find(n=>n.attrs['aria-label']==='Next week').disabled,true);
assert.equal(draw('complete_week').nodes.find(n=>n.attrs['aria-label']==='Next week').disabled,false);
assert.match(draw('complete_week').text,/Completed week/);
assert.match(draw('incomplete_measurements').text,/Known duration/);
assert.match(draw('incomplete_measurements').text,/2 of 4/);
assert.match(draw('new_user').text,/No confirmed runs/);
for(const name of ['new_user','partial_week','incomplete_measurements','complete_week']){
  assert.doesNotMatch(draw(name).text,/NaN|Infinity|undefined|null/);
}
assert.equal(shift('2024-12-30',7),'2025-01-06');
assert.equal(shift('2024-03-01',-1),'2024-02-29');
assert.equal(insight({id:'unknown'},false),undefined);
assert.match(insight({id:'run_count_difference',count:-2},false),/2 fewer runs/);
assert.match(insight({id:'duration_change',pct:-12.145},true),/decreased by 12.1%/);
const host=new Node(),month=examples.populated_month.data;
const todayHost=new Node();
calendar(todayHost,{...month,computed_at:'2024-02-14T12:30:00+08:00'});
const today=todayHost.nodes.find(n=>n.attrs['aria-current']==='date');
assert.equal(today.value,'2024-02-14');
todayHost.nodes.find(n=>n.value==='2024-02-29').onclick();
assert.equal(today.attrs['aria-pressed'],'false');
assert.equal(today.attrs['aria-current'],'date');
reset();
calendar(host,month);
const buttons=label=>host.nodes.filter(n=>n.textContent===label);
assert.equal(buttons('View Workout').length,3);
assert.equal(buttons('Get Recommendation').length,3);
assert.equal(buttons('29')[0].attrs['aria-pressed'],'true');
buttons('28')[0].onclick();assert.match(host.text,/No confirmed runs recorded/);
buttons('29')[0].onclick();assert.equal(calls.length,0);
owner='fixture';
const tick=()=>new Promise(resolve=>setImmediate(resolve));
(async()=>{
  reply=path=>{const item=month.days.at(-1).items.find(r=>path==='/api/workouts/'+r.id);return {record:{...item,revision:stale?2:item.revision}};};
  stale=true;buttons('Get Recommendation')[1].onclick();await tick();
  assert.equal(submitted,0);assert.match(host.text,/run changed/);
  stale=false;buttons('Get Recommendation')[2].onclick();await tick();assert.equal(submitted,0);
  buttons('Get Recommendation')[1].onclick();await tick();assert.equal(submitted,1);
  buttons('View Workout')[0].onclick();await tick();assert.equal(context.location.hash,'workout-history');
  assert(!calls.some(p=>p.includes('rule-test')));
  let release;reply=()=>new Promise(r=>release=r);
  load('calendar','2024-02');await tick();owner='other';reset();release(month);await tick();
  assert.equal(get('training-calendar').text,'');
  reply=()=>{throw Error('offline');};load('week');await tick();
  assert.match(get('training-week').text,/unavailable/);
  console.log('Training summary, calendar, shortcut and delayed-account checks passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
