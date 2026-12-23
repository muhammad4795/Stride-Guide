const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(require('node:path').join(__dirname,'../public/assets/js/polar-status.js'),'utf8');
async function test(state, expected) {
  const nodes = Object.fromEntries(['polar-status-title','polar-status-description','polar-status-badge'].map(id=>[id,{textContent:''}]));
  const events = {}; let user = {id:'fixture'};
  const context = {document:{getElementById:id=>nodes[id],addEventListener(){}},window:{strideAuth:{getUser:()=>user},addEventListener:(name,fn)=>events[name]=fn,dispatchEvent(){}},CustomEvent:class {constructor(name,options){this.detail=options.detail;}},AbortController,setTimeout,clearTimeout,setInterval(){},
    fetch:async()=>{if(state==='failure')throw new Error('offline');return {ok:true,status:200,json:async()=>({data:{available:state!=='disabled',state}})};}};
  vm.runInNewContext(source,context);
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(nodes['polar-status-title'].textContent,expected);
  user=null; await events['stride-user']();
  assert.equal(nodes['polar-status-badge'].textContent,'Signed out');
  console.log('PASS '+state+' and logout reset');
}
(async()=>{for(const [state,title] of [['connected','Connected'],['not_connected','Not connected'],['reauthorize','Reconnect Polar'],['disabled','Setup unavailable'],['failure','Status unavailable']])await test(state,title);})().catch(e=>{console.error(e);process.exitCode=1;});
