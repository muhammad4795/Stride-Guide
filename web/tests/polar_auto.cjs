const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const path=require('node:path');
const read=name=>fs.readFileSync(path.join(__dirname,'../public/assets/js',name),'utf8');
const groupContext={window:{},Intl,Date};vm.runInNewContext(read('workout-days.js'),groupContext);
const groups=groupContext.window.strideWorkoutGroups([
  {id:1,started_at:'2026-11-11T16:00:00Z'},
  {id:2,started_at:'2026-11-11T15:59:59Z'},
  {id:3,started_at:null},{id:4,started_at:'invalid'},
  {id:5,started_at:'2026-11-13T00:00:00+08:00'}
],new Date('2026-11-12T12:00:00+08:00'));
assert.equal(JSON.stringify(groups.map(g=>g.items.map(r=>r.id))),'[[1],[2],[5],[3,4]]');
console.log('PASS Malaysia midnight, previous, unknown and future grouping');
async function fixture(mode='ok') {
  const events={},emitted=[],calls=[];const message={textContent:''};let user={id:'1'};let now=1000000;
  const context={window:{strideAuth:{getUser:()=>user},addEventListener:(name,fn)=>events[name]=fn,dispatchEvent:event=>emitted.push(event)},document:{hidden:false,getElementById:()=>message},
    AbortController,Date:{now:()=>now,parse:Date.parse},setTimeout:()=>1,clearTimeout(){},CustomEvent:class {constructor(name,options){this.type=name;this.detail=options.detail;}},
    fetch:async(url,options)=>{
      calls.push({url,options});
      if(url.endsWith('/csrf'))return {ok:true,json:async()=>({data:{csrf_token:'test-csrf'}})};
      if(mode==='network')throw new Error('network');
      return {ok:mode==='ok',status:mode==='rate'?429:mode==='unauthorized'?401:200,headers:{get:()=> '900'},json:async()=>({data:{imported:2,duplicates:1,skipped_invalid:0,skipped_not_running:3,imported_with_missing_measurements:1}})};
    }};
  vm.runInNewContext(read('polar-auto.js'),context);
  const status={available:true,state:'connected',next_import_at:null};
  const send=async value=>{await events['stride-polar-status']({detail:value});await new Promise(resolve=>setImmediate(resolve));};
  await send({available:true,state:'not_connected'});assert.equal(calls.length,0);
  context.document.hidden=true;await send(status);assert.equal(calls.length,0);context.document.hidden=false;
  await send({...status,next_import_at:new Date(now+60000).toISOString()});assert.equal(calls.length,0);
  await send(status);assert.equal(calls.length,2);assert.equal(calls[1].options.headers['X-CSRF-Token'],'test-csrf');assert.equal(calls[1].options.body,'{}');
  await send(status);assert.equal(calls.length,2,'no immediate repeat');
  if(mode==='ok')assert.equal(emitted.find(e=>e.type==='stride-polar-imported').detail.owner,'1');
  else assert.equal(emitted.filter(e=>e.type==='stride-polar-imported').length,0,'failure does not refresh as successful import');
  now+=300001;await send(status);assert.equal(calls.length,mode==='rate'?2:4);
  user=null;events['stride-user']({detail:null});now+=1000000;const count=calls.length;await send(status);assert.equal(calls.length,count);
  assert.equal(message.textContent,'');
  console.log('PASS automatic import '+mode+': visibility, connection, cooldown, CSRF, logout');
}
(async()=>{for(const mode of ['ok','rate','network','unauthorized'])await fixture(mode);})().catch(error=>{console.error(error);process.exitCode=1;});
