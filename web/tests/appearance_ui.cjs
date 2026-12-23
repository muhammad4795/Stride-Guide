const assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs');
const source=fs.readFileSync('web/public/assets/js/appearance.js','utf8');
function setup({stored=null,systemDark=false,reduce=false,blocked=false}={}){
 const nodes={},dom={},media={},data={};let value=stored;
 const el=id=>nodes[id]??={listeners:{},addEventListener(k,f){this.listeners[k]=f;},querySelector(){return {focus:()=>this.focused=true};}};
 const context={document:{documentElement:{dataset:data},getElementById:el,addEventListener:(k,f)=>dom[k]=f},localStorage:{getItem:()=>{if(blocked)throw Error();return value;},setItem:(k,v)=>{if(blocked)throw Error();value=v;}},window:{matchMedia:q=>media[q]={matches:q.includes('color-scheme')?systemDark:reduce,addEventListener(k,f){this.change=f;}}}};
 vm.runInNewContext(source,context);dom.DOMContentLoaded();return {data,el,media,stored:()=>value};
}
let f=setup({systemDark:true});assert.equal(f.data.theme,'dark');assert.equal(f.el('appearance-theme').value,'system');
f.el('appearance-theme').listeners.change({target:{value:'light'}});assert.equal(f.data.theme,'light');assert.match(f.el('appearance-status').textContent,/Light theme applied/);f.media['(prefers-color-scheme: dark)'].change();assert.equal(f.data.theme,'light');
f=setup({stored:f.stored(),systemDark:true});assert.equal(f.data.theme,'light');console.log('PASS device default, explicit override, feedback and refresh persistence');
f.el('appearance-motion').listeners.change({target:{checked:false}});assert.equal(f.data.motion,'off');f=setup({stored:f.stored()});assert.equal(f.data.motion,'off');
f=setup({reduce:true});assert.equal(f.data.motion,'off');assert.equal(f.el('appearance-motion').disabled,true);console.log('PASS motion opt-out and device reduced-motion override');
f=setup({blocked:true});f.el('appearance-theme').listeners.change({target:{value:'dark'}});assert.equal(f.data.theme,'dark');assert.match(f.el('appearance-status').textContent,/could not save/);console.log('PASS storage failure applies preference with honest feedback');
f.el('appearance').open=true;f.el('appearance').listeners.keydown({key:'Escape'});assert.equal(f.el('appearance').open,false);assert.equal(f.el('appearance').focused,true);console.log('PASS Escape closes panel and restores summary focus');
// Representative foreground/background token pairs, not a full WCAG audit.
const luminance=hex=>{const rgb=hex.match(/\w\w/g).map(x=>parseInt(x,16)/255).map(c=>c<=.04045?c/12.92:((c+.055)/1.055)**2.4);return rgb[0]*.2126+rgb[1]*.7152+rgb[2]*.0722;};
for(const [a,b] of [['edf3e9','1a2b25'],['b5c8bc','233930'],['142c21','b3d9a0'],['ffb4a8','1a2b25'],['f0d59c','3b3425']]){const x=luminance(a),y=luminance(b);assert.ok((Math.max(x,y)+.05)/(Math.min(x,y)+.05)>=4.5);}
console.log('PASS main dark text, muted text, button, error and warning pairs exceed 4.5:1');
