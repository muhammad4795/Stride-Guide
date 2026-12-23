const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const read = name => fs.readFileSync(path.join(__dirname, '../public/assets/js', name), 'utf8');
const tick = () => new Promise(resolve => setImmediate(resolve));

function setup(pending) {
  const nodes = new Map(), listeners = {}, calls = [];
  let user = null, record = null, allowConfirmation = true;
  const storage = new Map();
  if (pending) storage.set('stride-create:1:workout', JSON.stringify(pending));
  function node(selector) {
    if (selector.includes(':checked')) return null;
    if (!nodes.has(selector)) nodes.set(selector, {
      value: '', checked: false, disabled: false, hidden: false, textContent: '',
      options: [], events: {}, validity: {badInput:false}, classList: {toggle(){},remove(){},add(){}},
      addEventListener(name,fn){this.events[name]=fn;}, setAttribute(){}, removeAttribute(){},
      querySelector: child => node(selector+' '+child), querySelectorAll:()=>[],
      replaceChildren(...children){this.options=children;}, append(){}, add(option){this.options.push(option);}, focus(){}
    });
    return nodes.get(selector);
  }
  const auth = {getUser:()=>user,prepareCsrf:async()=>{},requestSignIn(){},request:async(url,options)=>{
    const body = options.body && JSON.parse(options.body);
    calls.push({url,method:options.method,body});
    let data;
    if (url.includes('?')) data={items:[],total:0,page:1,limit:20};
    else if(options.method==='POST' && url==='/api/workouts') {
      record={...body,id:'7',source:'manual',review_status:'pending',revision:1};data={record};
    } else if(options.method==='PATCH') {
      record={...record,...body,revision:record.revision+1,review_status:'pending',exercise_intensity:null};data={record};
    } else data={record};
    return {ok:true,status:200,result:{data}};
  }};
  const context = {document:{querySelector:node,querySelectorAll:()=>[],createElement:()=>node('created')},
    window:{strideAuth:auth,confirm:()=>allowConfirmation,addEventListener:(name,fn)=>listeners[name]=fn,dispatchEvent:event=>listeners[event.type]?.(event)},
    sessionStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value),removeItem:key=>storage.delete(key)},
    location:{hash:'#recommendation'},Intl,Date,crypto:{randomUUID:()=> 'original-request-uuid'},Option:class{constructor(text,value){this.value=value}},
    Event:class{constructor(type){this.type=type}},CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail}}};
  vm.createContext(context);
  vm.runInContext(read('run-reference.js'),context);
  context.window.strideWorkoutGroups=()=>[];
  vm.runInContext(read('records.js'),context);
  user={id:'1'};listeners['stride-user']({detail:user});
  return {node,calls,setRecord:value=>record=value,allow:value=>allowConfirmation=value,
    load:async value=>{record=value;node('#workout-select').value=value.id;node('#workout-load').events.click();await tick();},
    click:async id=>{node('#'+id).events.click();await tick();},
    save:async()=>{node('#workout-review-form').events.submit({preventDefault(){}});await tick();}};
}
(async()=>{
  let f=setup();await tick();f.node('#duration').value='25';await f.save();
  assert.equal(f.calls.find(call=>call.method==='POST').body.sport_type,'running');
  const original={sport_type:null,started_at:null,duration_seconds:null,average_heart_rate_bpm:null,exercise_intensity:null,client_request_id:'old-uuid'};
  f=setup(original);await tick();await f.save();
  assert.deepEqual(f.calls.find(call=>call.method==='POST').body,original);
  const old={id:'7',source:'manual',sport_type:null,revision:4,review_status:'confirmed',started_at:'2026-01-01T08:00:00+08:00',duration_seconds:1500,exercise_intensity:'Medium',average_heart_rate_bpm:null};
  f=setup();await tick();await f.load(old);
  assert.equal(f.node('#manual-run-classification').hidden,false);assert.equal(f.node('#workout-use').hidden,true);
  assert.equal(f.calls.filter(call=>call.method==='PATCH').length,0);
  f.allow(false);await f.click('classify-manual-run');assert.equal(f.calls.filter(call=>call.method==='PATCH').length,0);
  f.allow(true);
  f.node('#workout-review-form').events.input({target:{tagName:'INPUT',id:'average-heart-rate'}});
  await f.click('classify-manual-run');assert.equal(f.calls.filter(call=>call.method==='PATCH').length,0,'unsaved edits prevent classification');
  await f.load(old);
  f.allow(true);await f.click('classify-manual-run');
  assert.deepEqual(f.calls.find(call=>call.method==='PATCH').body,{expected_revision:4,sport_type:'running'});
  assert.match(f.node('#workout-state').textContent,/Needs review/);assert.equal(f.node('#workout-use').hidden,true);
  await f.load({...old,sport_type:'running',revision:7});assert.equal(f.node('#workout-use').hidden,false);
  await f.load({...old,sport_type:'cycling'});assert.equal(f.node('#workout-use').hidden,true);assert.equal(f.node('#manual-run-classification').hidden,true);
  console.log('PASS new manual-run body, original pending UUID/body, deliberate per-record classification and confirmed/non-running controls');
})().catch(error=>{console.error(error);process.exitCode=1;});
