const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.join(__dirname,'../public/assets/js/analytics.js'),'utf8');
const sample=JSON.parse(fs.readFileSync(path.join(__dirname,'rule_preview_results.json'),'utf8').replace(/^\uFEFF/,''))['1:8:2'];
const tick=()=>new Promise(r=>setImmediate(r));
function setup(){
  const nodes={},events={},calls=[];let account='one',failure='',hold=null;
  const element=()=>({children:[],value:'',textContent:'',hidden:false,disabled:false,style:{},attrs:{},validity:{valid:true},listeners:{},append(...n){this.children.push(...n);},replaceChildren(...n){this.children=n;},setAttribute(k,v){this.attrs[k]=v;},removeAttribute(k){delete this.attrs[k];},addEventListener(n,f){this.listeners[n]=f;},focus(){this.focused=true;}});
  const get=id=>nodes[id]??=(element());
  const detail={...structuredClone(sample),persistence:{saved:true,history_id:'19'},temporary_condition:{...sample.temporary_condition,mode:'hypothetical',evaluated_at:'2026-11-20T16:00:00+08:00'}};
  const row={id:'19',direction:'Increase',assessed_at:'2026-11-20T16:00:00+08:00',reference_workout_id:'1',affected_dimensions:['duration']};
  const context={document:{getElementById:id=>get(id.slice(10)),createElement:element},window:{strideAuth:{getUser:()=>account?{id:account}:null},addEventListener:(n,f)=>events[n]=f},location:{hash:'#analytics'},AbortSignal,URLSearchParams,Intl,Date,
    fetch:async url=>{calls.push(url);if(url==='/api/auth/me')return {ok:true,json:async()=>({data:{user:{id:account}}})};if(hold)await hold;
      if(failure==='network')throw new Error('Failed to fetch');
      if(failure)return {ok:false,json:async()=>({error:{code:failure,message:'Test error'}})};
      if(url==='/api/recommendation-history/19')return {ok:true,json:async()=>({data:detail})};
      const query=new URL(url,'http://test').searchParams,filtered=query.has('date_from');
      return {ok:true,json:async()=>({data:{items:[row],page:Number(query.get('page')),limit:10,total:filtered?3:21,summary:filtered?{Increase:1,Maintain:1,Reduce:1}:{Increase:12,Maintain:5,Reduce:4},filters:filtered?{date_from:query.get('date_from')}:{},timezone:'Asia/Kuala_Lumpur'}})};
    }};
  vm.createContext(context);vm.runInContext(source,context);
  return {get,events,calls,context,detail,fail:v=>failure=v,account:v=>{account=v;events['stride-user']();},defer:()=>{let release;hold=new Promise(r=>release=r);return release;}};
}
const text=node=>[node.textContent,...node.children.map(text)].join(' ');
(async()=>{
  let f=setup();await tick();assert.equal(f.get('total').textContent,'21');assert.equal(f.get('list').children.length,1);assert.match(f.get('chart-text').textContent,/Increase 12/);f.get('next').onclick();await tick();assert.match(f.get('page-number').textContent,/Page 2/);assert.equal(f.get('total').textContent,'21');assert.match(f.calls.at(-2),/page=2/);
  console.log('PASS full filtered server totals are independent of current-page items');
  f.get('from').value='2026-11-20';f.get('from').listeners.input();assert.equal(f.get('results').hidden,true);f.get('filter').listeners.submit({preventDefault(){}});await tick();assert.equal(f.get('total').textContent,'3');assert.match(f.get('page-number').textContent,/Page 1/);assert.match(f.get('period').textContent,/2026-11-20/);assert.match(f.get('chart-text').textContent,/3 saved/);
  f.get('to').value='2026-11-19';const count=f.calls.length;f.get('filter').listeners.submit({preventDefault(){}});assert.match(f.get('to-error').textContent,/on or after/);assert.equal(f.calls.length,count);assert.equal(f.get('results').hidden,true);
  console.log('PASS dates update cards/chart/list together; invalid bounds cannot submit');
  f.get('reset').onclick();await tick();const button=f.get('list').children[0].children[1];button.listeners.click();await tick();assert.match(text(f.get('detail-content')),/Hypothetical conditions/);assert.match(text(f.get('detail-content')),/Assessment evaluated at/);assert.match(text(f.get('detail-content')),/Reference run happened at/);assert.match(text(f.get('detail-content')),/1680.251/);assert.equal(f.calls.some(p=>p.startsWith('/api/workouts')),false);
  f.fail('not_found');button.listeners.click();await tick();assert.match(f.get('status').textContent,/unavailable/);assert.doesNotMatch(text(f.get('detail-content')),/1680.251/);
  console.log('PASS detail uses original snapshot and clears it on unavailable-detail errors');
  f=setup();await tick();f.fail('network');f.get('refresh').onclick();await tick();assert.equal(f.get('results').hidden,true);assert.match(f.get('status').textContent,/Could not load/);assert.equal(f.get('refresh').disabled,false);
  console.log('PASS failed history reads hide stale counts and allow recovery');
  f=setup();await tick();const release=f.defer();f.get('refresh').onclick();await tick();f.account(null);release();await tick();assert.equal(f.get('results').hidden,true);assert.equal(f.get('list').children.length,0);assert.equal(f.get('total').textContent,'—');assert.equal(f.get('from').value,'');
  console.log('PASS account changes clear snapshots, filters and counts and suppress late responses');
})().catch(e=>{console.error(e);process.exitCode=1;});
