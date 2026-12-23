// Isolated UI preview: loopback 8196, synthetic data only, no database/provider access.
// Run explicitly with node web/tests/polar_preview.cjs. Never loaded by the main app.
const http=require('node:http'), fs=require('node:fs'), path=require('node:path');
const root=path.resolve(__dirname,'../public');
http.createServer((req,res)=>{
  const url=new URL(req.url,'http://127.0.0.1:8196');
  res.setHeader('Cache-Control','no-store');
  if(url.pathname==='/' || url.pathname==='/rule-test') {
    res.setHeader('Content-Type','text/html; charset=utf-8');
    res.end(fs.readFileSync(url.pathname==='/'?path.join(root,'index.html'):path.join(__dirname,'../demo/rule-test.html'),'utf8').replace('<head>','<head><script src="/fixture.js"></script>'+(url.searchParams.has('training')?'<script src="/training-fixture.js"></script>':'')).replace('<body>','<body><p style="margin:0;padding:8px;background:#ffedb0;text-align:center">Stride Guide demo | Fictional data | No Polar or database access</p>'));return;
  }
  if(url.pathname==='/training-fixture.js'){
    res.setHeader('Content-Type','text/javascript');
    const examples=fs.readFileSync(path.join(__dirname,'../../docs/TRAINING_API_EXAMPLES.json'),'utf8').replace(/^\uFEFF/,'');
    return res.end('const trainingExamples='+examples+';\n'+fs.readFileSync(path.join(__dirname,'training_fixture.js'),'utf8'));
  }
  if(url.pathname==='/insights.json' && fs.existsSync(path.join(__dirname,'insights_fixture.json'))){res.setHeader('Content-Type','application/json');res.end(fs.readFileSync(path.join(__dirname,'insights_fixture.json')));return;}
  if(url.pathname==='/fixture-results.json'){res.setHeader('Content-Type','application/json');res.end(fs.readFileSync(path.join(__dirname,'rule_preview_results.json')));return;}
  if(url.pathname==='/fixture.js') {res.setHeader('Content-Type','text/javascript');res.end(fs.readFileSync(path.join(__dirname,'polar_preview_fixture.js')));return;}
  if(/^\/assets\/[\w./-]+\.(css|js|jpg|png|svg)$/.test(url.pathname)) {
    const file=path.resolve(root,'.'+url.pathname);
    if(file.startsWith(root+path.sep)&&fs.existsSync(file)) {res.setHeader('Content-Type',file.endsWith('.js')?'text/javascript':file.endsWith('.css')?'text/css':file.endsWith('.svg')?'image/svg+xml':'image/jpeg');res.end(fs.readFileSync(file));return;}
  }
  res.writeHead(404);res.end('Test preview route not found');
}).listen(8196,'127.0.0.1',()=>console.log('Fictional UI preview: http://127.0.0.1:8196/#dashboard'));
