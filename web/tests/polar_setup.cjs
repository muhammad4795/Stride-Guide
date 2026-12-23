// Offline page-state checks: no browser credentials or live API requests.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(require('node:path').join(__dirname, '../public/assets/polar-setup.js'), 'utf8');
async function scenario(kind) {
  const elements = {};
  for (const id of ['status','result','consent','connect','import','disconnect','refresh']) {
    elements[id] = {checked:false, disabled:false, textContent:'', addEventListener(){}};
  }
  const context = {
    document: {getElementById: id => elements[id]}, AbortController, URL,
    setTimeout: fn => kind === 'timeout' ? setTimeout(fn, 0) : setTimeout(fn, 1000), clearTimeout,
    fetch: async (path, options) => {
      if(kind === 'timeout') return new Promise((resolve, reject) => options.signal.addEventListener('abort', () => reject(new Error('aborted'))));
      if(kind === 'network') throw new Error('fixture network failure');
      return {ok: kind !== 'signed-out', status: kind === 'signed-out' ? 401 : 200,
        json: async () => kind === 'signed-out' ? {error:{message:'fixture'}} : {data:{available:kind !== 'disabled',state:'connected'}}};
    }
  };
  vm.createContext(context); vm.runInContext(source, context);
  await new Promise(resolve => setTimeout(resolve, 30));
  if(kind === 'signed-out') assert.match(elements.status.textContent,/Sign in/);
  if(kind === 'disabled') assert.match(elements.status.textContent,/not ready/);
  if(kind === 'connected') {assert.match(elements.status.textContent,/connected/);assert.equal(elements.import.disabled,false);assert.equal(elements.connect.disabled,true);}
  if(kind === 'timeout') assert.match(elements.status.textContent,/too long/);
  if(kind === 'network') assert.match(elements.status.textContent,/server is running/);
  console.log('PASS '+kind);
}
(async () => {for(const kind of ['signed-out','disabled','connected','timeout','network']) await scenario(kind);})().catch(error => {console.error(error);process.exitCode=1;});
