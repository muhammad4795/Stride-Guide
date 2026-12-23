// Test-only fetch transport served exclusively by polar_preview.cjs, not the app.
(() => {
  let state=new URLSearchParams(location.search).get('state') || 'connected';
  let imports=0, importedAt=null, next=null;
  let profileAge=null,profileConfirmed=null,profileName='Preview Runner';
  const now=new Date();
  const day=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Kuala_Lumpur',year:'numeric',month:'2-digit',day:'2-digit'}).format(now);
  const records=[
    {id:'fixture-run',source:'polar',sport_type:'RUNNING',started_at:day+'T07:00:00+08:00',duration_seconds:2400,average_heart_rate_bpm:145,exercise_intensity:null,review_status:'pending',revision:1},
    {id:'fixture-legacy',source:'polar',sport_type:'OTHER',started_at:'2026-01-01T08:00:00+08:00',duration_seconds:120,average_heart_rate_bpm:null,exercise_intensity:null,review_status:'pending',revision:1},
    {id:'fixture-manual',source:'manual',sport_type:null,started_at:null,duration_seconds:null,average_heart_rate_bpm:null,exercise_intensity:null,review_status:'pending',revision:1}
  ];
  const creates=new Map();
  const reply=(data,status=200)=>new Response(JSON.stringify(status===200?{data}:{error:{code:'test_error',message:'Simulated failure'}}),{status,headers:{'Content-Type':'application/json'}});
  const nativeFetch=window.fetch.bind(window);
  const ruleRows=['Low','Medium','High'].map((effort,i)=>({id:String(i+1),revision:2,source:'polar',sport_type:'RUNNING',started_at:'2026-01-01T08:00:00+08:00',duration_seconds:1680.251,exercise_intensity:effort,average_heart_rate_bpm:null,review_status:'confirmed'}));
  ruleRows.push({id:'4',revision:1,source:'polar',sport_type:'RUNNING',started_at:null,duration_seconds:null,exercise_intensity:null,average_heart_rate_bpm:null,review_status:'pending'});
  if(new URLSearchParams(location.search).get('guide')==='new'){records.length=0;ruleRows.length=0;state='not_connected';}
  const scenario=new URLSearchParams(location.search).get('insights');
  const fixture=scenario && nativeFetch('/insights.json').then(r=>r.json());
  window.fetch=async(input,options={})=>{
    const url=new URL(input,location.origin), body=options.body?JSON.parse(options.body):null;
    if(url.origin!==location.origin)throw new Error('External requests prohibited in fixture');
    if(fixture){
      const {rows,examples}=await fixture;
      const runs=[rows['30:7:5'].reference,rows['3:7:5'].reference];
      if(url.pathname==='/api/rule-test'&&!url.searchParams.has('assessment_context')){
        if(!body)return reply({items:runs,page:1,total:2,limit:6});
        const sample=rows[[body.workout_id,body.sleep_hours,body.stress_level].join(':')];
        return sample?reply(sample):reply(null,422);
      }
      if(url.pathname.endsWith('/hr-comparison')){
        const id=url.pathname.split('/')[3];
        if(scenario==='error')return reply(null,503);
        const hr=structuredClone((examples[scenario]||examples.ready).data);
        if(id==='30')Object.assign(hr,{workout_id:id,source:'polar',selected_bpm:150,subtype:'TREADMILL_RUNNING',state:'no_matches',observations:[],count:0,baseline_bpm:null,signed_bpm:null,signed_pct:null,range_bpm:null});
        return reply(hr);
      }
      if(url.pathname==='/api/recommendation-history')return reply({items:[{id:'9',direction:'Maintain',reference_workout_id:'3',affected_dimensions:[],assessed_at:now.toISOString()}],summary:{Maintain:1,Reduce:0,Increase:0},page:1,limit:10,total:1,filters:{}});
      if(url.pathname==='/api/recommendation-history/9')return reply(examples.legacy_detail.data);
      if(url.pathname==='/api/running-activity'){
        const summary={total_runs:2,runs_with_duration:2,runs_without_duration:0,total_duration_seconds:4800,duration_status:'complete',sources:{manual:1,polar:1}};
        return reply({status:'available',timezone:'Asia/Kuala_Lumpur',date_basis:'run_start',week_definition:'Monday-Sunday',filters:Object.fromEntries(url.searchParams),summary,weeks:[{...summary,week_start:'2025-03-31',week_end:'2025-04-06'}],items:runs.map(r=>({...r,run_date:'2025-04-01'}))});
      }
    }
    if(url.pathname==='/api/profile') {if(options.method==='PATCH'){if('display_name' in body)profileName=body.display_name;if('age' in body){profileAge=body.age;profileConfirmed=profileAge===null?null:'2026-12-08T13:14:15.123456+08:00';}}return reply({user:{id:'fictional-owner',email:'preview@example.test',display_name:profileName,age:profileAge,age_confirmed_at:profileConfirmed}});}
    if(url.pathname==='/api/auth/register') {profileAge=body.age??null;profileConfirmed=profileAge===null?null:'2026-12-08T13:14:15.123456+08:00';return reply({csrf_token:'fictional-csrf',user:{id:'fictional-owner',display_name:body.display_name,age:profileAge,age_confirmed_at:profileConfirmed}});}
    if(url.pathname==='/api/recommendation-history')return reply({items:[],page:1,limit:10,total:0,summary:{Increase:0,Maintain:0,Reduce:0},filters:{}});
    if(url.pathname==='/api/running-activity') {
      const from=url.searchParams.get('date_from'),to=url.searchParams.get('date_to'),cursor=new Date(from+'T00:00:00Z');cursor.setUTCDate(cursor.getUTCDate()-((cursor.getUTCDay()+6)%7));
      const weeks=[];const empty=new URLSearchParams(location.search).get('guide')==='new';
      while(cursor.toISOString().slice(0,10)<=to){const start=cursor.toISOString().slice(0,10),end=new Date(cursor);end.setUTCDate(end.getUTCDate()+6);const last=end.toISOString().slice(0,10);const seconds=empty?0:[1200,null,0,1800][weeks.length%4];const count=empty?0:seconds===0?0:1;weeks.push({week_start:start,week_end:last,included_from:start<from?from:start,included_to:last>to?to:last,partial_week:start<from||last>to,total_runs:count,total_duration_seconds:seconds,duration_status:seconds===null?'unavailable':'complete',runs_without_duration:seconds===null?1:0,runs_with_duration:seconds===null?0:count,sources:{manual:count,polar:0}});cursor.setUTCDate(cursor.getUTCDate()+7);}
      const total=weeks.reduce((n,w)=>n+w.total_runs,0),missing=weeks.reduce((n,w)=>n+w.runs_without_duration,0);return reply({status:'available',timezone:'Asia/Kuala_Lumpur',date_basis:'run_start',week_definition:'Monday-Sunday',filters:{date_from:from,date_to:to},weeks,items:[],summary:{total_runs:total,total_duration_seconds:weeks.reduce((n,w)=>n+(w.total_duration_seconds??0),0),duration_status:missing?'partial':'complete',runs_with_duration:total-missing,runs_without_duration:missing,sources:{manual:total,polar:0}}});
    }
    if(url.pathname==='/api/rule-test') {
      const failure=new URLSearchParams(location.search).get('failure');
      if(options.method==='POST') {
        if(failure==='network')throw new Error('Failed to fetch');
        if(failure)return new Response(JSON.stringify({error:{code:failure,message:'Simulated service rejection; check the reference or assessment time.',fields:{}}}),{status:409});
        const reference=[...ruleRows,...records].find(record=>record.id===body.workout_id);
        const fixtureIndex=['Low','Medium','High'].indexOf(reference?.exercise_intensity)+1;
        const samples=await (await nativeFetch('/fixture-results.json')).json(), sample=samples[`${fixtureIndex}:${body.sleep_hours}:${body.stress_level}`];
        if(!sample)return reply(null,422);
        sample.reference=reference;
        sample.comparison={duration_seconds:reference.duration_seconds,exercise_intensity:reference.exercise_intensity};
        sample.temporary_condition.mode=body.condition_mode;sample.temporary_condition.observed_at=new Date().toISOString();return reply(sample);
      }
      if(url.searchParams.has('assessment_context'))return reply({assessment_token:'fictional-context',observed_at:new Date().toISOString(),timezone:'Asia/Kuala_Lumpur'});
      return reply({items:[...ruleRows,...records],page:1,total:ruleRows.length+records.length,limit:20});
    }
    if(url.pathname==='/api/auth/csrf')return reply({csrf_token:'fictional-test-token'});
    if(url.pathname==='/api/auth/me')return reply({user:{id:'fictional-owner',display_name:'Preview Runner'}});
    if(url.pathname==='/api/polar/status')return reply({available:state!=='unavailable',state,last_import_at:importedAt,next_import_at:next});
    if(url.pathname==='/api/polar/import'){
      imports++;importedAt=new Date().toISOString();next=new Date(Date.now()+60000).toISOString();
      return reply({imported:imports===1?1:0,duplicates:2,skipped_invalid:0,skipped_not_running:6,imported_with_missing_measurements:0});
    }
    if(url.pathname==='/api/polar/disconnect'){state='disconnected';return reply({state,saved_workouts_retained:true,polar_consent_revoked:false});}
    if(url.pathname==='/api/polar/connect')return reply(null,503); // Never redirect a tester to actual Polar.
    if(url.pathname==='/api/workouts'){
      if(options.method==='POST'){
        if(creates.has(body.client_request_id))return reply({record:creates.get(body.client_request_id),replayed:true});
        const record={...body,id:'fixture-created-'+records.length,revision:1,source:'manual',review_status:'pending'};
        records.push(record);creates.set(body.client_request_id,record);return reply({record});
      }
      return reply({items:records,page:1,limit:20,total:records.length});
    }
    const match=url.pathname.match(/^\/api\/workouts\/([^/]+)(\/confirm)?$/);
    if(match) {
      const record=records.find(r=>r.id===match[1]);if(!record)return reply(null,404);
      if(match[2]){record.review_status='confirmed';record.revision++;}
      else if(options.method==='PATCH'){
        if(body.sport_type && body.sport_type!==record.sport_type && !Object.hasOwn(body,'exercise_intensity'))record.exercise_intensity=null;
        Object.assign(record,body,{revision:record.revision+1,review_status:'pending'});
      }
      return reply({record});
    }
    if(url.pathname==='/api/condition-assessments')return reply({items:[],page:1,limit:20,total:0});
    if(url.pathname==='/api/auth/logout')return reply({user:null,csrf_token:'fictional-logout'});
    return reply(null,404);
  };
})();
