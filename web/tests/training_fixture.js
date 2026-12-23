// Isolated browser scenarios for polar_preview.cjs?training=... only.
(() => {
  const original=window.fetch, mode=new URLSearchParams(location.search).get('training');
  const reply=(data,status=200)=>new Response(JSON.stringify({data}),{status});
  const records=trainingExamples.populated_month.data.days.at(-1).items;
  let contexts=0,posts=0,switched=false;
  function log(){
    const output=document.getElementById('training-test');
    if(output)output.textContent='Test only · contexts '+contexts+' · submissions '+posts;
  }
  document.addEventListener('DOMContentLoaded',()=>{
    const output=document.createElement('output');output.id='training-test';document.body.append(output);log();
    const b=document.createElement('button');b.textContent='Switch fixture account';b.onclick=()=>{
      switched=true;
      window.dispatchEvent(new CustomEvent('stride-user',{detail:{id:'other'}}));
    };document.body.append(b);
  });
  window.fetch=async(input,opts={})=>{
    const u=new URL(input,location.origin),path=u.pathname;
    if(switched&&path==='/api/auth/me')return reply({user:{id:'other'}});
    if(path==='/api/training-calendar'){
      if(mode==='calendar-error')return reply(null,503);
      if(mode==='slow')await new Promise(r=>setTimeout(r,1500));
      const month=u.searchParams.get('month')||'2024-02';
      const d=structuredClone(trainingExamples[mode==='empty'?'empty_month':'populated_month'].data);
      if(month!==d.month){
        const start=new Date(month+'-01T00:00:00Z');
        const adj=i=>new Date(Date.UTC(start.getUTCFullYear(),start.getUTCMonth()+i,1)).toISOString().slice(0,7);
        d.month=month;d.previous_month=adj(-1);d.next_month=adj(1);d.total_runs=0;
        d.days=Array.from({length:new Date(adj(1)+'-01T00:00:00Z').getTime()/86400000-start.getTime()/86400000},(_,i)=>({...d.days[0],date:month+'-'+String(i+1).padStart(2,'0')}));
      }
      return reply(d);
    }
    if(path==='/api/weekly-summary'){
      if(mode==='week-error')return reply(null,503);
      const key=mode==='empty'?'new_user':mode==='missing'?'incomplete_measurements':u.searchParams.get('date')==='2024-12-23'?'complete_week':'partial_week';
      return reply(trainingExamples[key].data);
    }
    const r=records.find(x=>path==='/api/workouts/'+x.id);
    if(r)return reply({record:{...r,revision:mode==='stale'?r.revision+1:r.revision}});
    if(path==='/api/rule-test'){
      if(opts.method==='POST')posts++;
      if(u.searchParams.has('assessment_context'))contexts++;
      log();
    }
    return original(input,opts);
  };
})();
