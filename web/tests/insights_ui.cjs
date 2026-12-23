const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const e=require('../../docs/OPTION2_BACKEND_EXAMPLES.json');
const nodes={}, events={}, calls=[];
class Element {
  constructor(){this.children=[];this.textContent='';}
  append(...children){this.children.push(...children);if(!this.value)this.value=children[0]?.value;}
  replaceChildren(...children){this.children=[];this.textContent='';this.value='';this.append(...children);}
  setAttribute(){}
  get text(){return [this.textContent,...this.children.map(c=>c.text)].join(' ');}
}
let owner='1',response;
const get=id=>nodes[id]??=new Element();
const window={addEventListener:(name,fn)=>events[name]=fn,strideAuth:{
  getUser:()=>({id:owner}),request:async(path,opts)=>{calls.push(path);assert.equal(opts.cache,'no-store');assert.equal(opts.method,undefined);return response;}
}};
vm.runInNewContext(fs.readFileSync('web/public/assets/js/insights.js','utf8'),{document:{getElementById:get,createElement:()=>new Element()},window,AbortController,setTimeout,clearTimeout,Option:class{constructor(text,value){this.value=value;this.text=text;}}});
const ui=window.strideInsights, rec=get('rec-hr'),act=get('activity-hr'),run=e.replay.data.reference;
const body={workout_id:run.id,expected_revision:run.revision};
const fresh={...e.replay.data,persistence:{...e.replay.data.persistence,replayed:false}};
const ok=data=>({ok:true,result:{data}});
const show=()=>ui.recommendation(fresh,body,owner,false);
(async()=>{
  for(const [key,pattern] of [['success',/Random Forest.*flags_rf_v1/],['fallback',/Fallback.*timeout/],['direct',/Project rules · Model off/],['legacy_detail',/^$/]]){
    const host=new Element();ui.method(host,e[key].data);assert.match(host.text,pattern);
  }
  const mismatch=new Element();ui.method(mismatch,{decision:{source:'rules_fallback',check:'mismatch'}});assert.match(mismatch.text,/discarded/);
  console.log('PASS model, disabled, fallback, mismatch and legacy');
  for(const key of ['replay','unknown','save_error'])await ui.recommendation(e[key].data,body,owner,false);
  await ui.recommendation(fresh,body,owner,true);
  await ui.recommendation(fresh,{...body,expected_revision:99},owner,false);
  assert.equal(calls.length,0);
  console.log('PASS replay, unresolved save, retry and changed reference skip HR');
  for(const [key,pattern] of [['ready',/155 bpm.*145 bpm.*\+10.0 bpm \(\+6.9%\).*140–160.*32 min.*48 min/],['limited',/Only 2 comparable/],['no_matches',/No earlier runs/],['missing_hr',/no usable average/],['insufficient_reference',/usable run date/]]){
    const data=e[key].data;
    response=ok(data);
    const reference={id:data.workout_id,revision:data.revision};
    await ui.recommendation({...fresh,reference},{workout_id:reference.id,expected_revision:reference.revision},owner,false);
    ui.activity([reference],owner,()=>key);await new Promise(r=>setImmediate(r));
    for(const node of [rec,act]){assert.match(node.text,pattern);if(key!=='ready')assert.doesNotMatch(node.text,/Personal median|Difference|NaN/);}
    assert.equal(calls.at(-1),'/api/workouts/'+reference.id+'/hr-comparison?revision='+reference.revision);
  }
  console.log('PASS five server examples on both surfaces and exact GET contract');
  for(const [signed_bpm,signed_pct,match] of [[0,0,/0.0 bpm \(0.0%\)/],[-2.5,-1.69,/-2.5 bpm \(-1.7%\)/]]){
    response=ok({...e.ready.data,baseline_bpm:147.5,signed_bpm,signed_pct});await show();assert.match(rec.text,match);
  }
  for(const status of [401,404,409,422,503]){response={ok:false,status};await show();assert.doesNotMatch(rec.text,/No earlier|Personal median/);assert.match(rec.text,/unavailable|no longer available|Sign in|changed/);}
  response=ok({...e.ready.data,revision:5});await show();assert.match(rec.text,/unavailable/);
  console.log('PASS zero, negative, fractional, service errors and stale revision');
  let resolve;response=new Promise(r=>resolve=r);const late=show();response=ok(e.limited.data);await show();resolve(ok(e.ready.data));await late;assert.match(rec.text,/Only 2/);
  response=new Promise(r=>resolve=r);const old=show();owner='2';events['stride-user']();resolve(ok(e.ready.data));await old;
  assert.equal(rec.text,'');assert.equal(act.text,'');assert.equal(get('activity-hr-run').children.length,0);
  console.log('PASS superseded comparison and account change discard late responses');
})().catch(error=>{console.error(error);process.exitCode=1;});
