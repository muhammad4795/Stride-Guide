'use strict';
(() => {
  const root = document.getElementById('recommendation-page');
  const simple = root?.dataset?.flow === 'simple';
  const $ = id => root?.querySelector ? root.querySelector('#rec-'+id) : document.getElementById(id);
  let page=1, total=0, limit=20, items=[], csrf='', owner='', generation=0, busy=false, assessment=null;
  let reloadRequested=false, pending=null, saveBusy=false, accountEpoch=0;
  let chosen=null, creating=false, listState='loading';
  const inRecommendation = () => !simple || location.hash==='#recommendation';
  function finish(){busy=false;render();if(reloadRequested){reloadRequested=false;load();}}
  const errors = {run:'run-error',sleep:'sleep-error',stress:'stress-error','condition-mode':'mode-error',ack:'ack-error',prepare:'cutoff-error'};

  const pendingKey = who => 'stride:pending-assessment:'+who;
  function saving(text,state='unknown') {
    if(simple)$('output').hidden=false;
    const panel=$('save-panel'), status=$('save-status');
    if(panel)panel.hidden=false;
    if(status){status.textContent=text;status.setAttribute('data-state',state);}
  }
  function recoverPending() {
    if(!owner||pending)return;
    try {
      const saved=JSON.parse(window.sessionStorage.getItem(pendingKey(owner)));
      if(saved?.body?.expected_owner===owner && typeof saved.body.assessment_token==='string') {
        pending=saved;
        saving('Save status unknown. An earlier assessment is waiting for confirmation. Retry its original request to check whether it was saved.');
      }
    } catch { saving('The pending assessment could not be read from this browser. Check Analytics before starting another assessment.'); }
  }
  function retainPending(body) {
    const saved={body};
    // Store before sending: a reload or lost response must not create a new identity.
    window.sessionStorage.setItem(pendingKey(body.expected_owner),JSON.stringify(saved));
    pending=saved;
  }
  function resolvePending(body) {
    const key=pendingKey(body.expected_owner);
    try { const saved=JSON.parse(window.sessionStorage.getItem(key)); if(saved?.body?.assessment_token===body.assessment_token)window.sessionStorage.removeItem(key); } catch { /* A resolved in-memory request remains authoritative. */ }
    if(pending?.body.assessment_token===body.assessment_token)pending=null;
  }
  function pendingControls() {
    const retry=$('retry'),fresh=$('new-assessment'),summary=$('pending-summary');
    if(retry){retry.hidden=!pending;retry.disabled=busy||saveBusy;}
    if(fresh){fresh.hidden=!pending;fresh.disabled=busy||saveBusy;}
    if(summary)summary.textContent=pending?'Original assessment: run #'+pending.body.workout_id+' (revision '+pending.body.expected_revision+'), '+pending.body.sleep_hours+' hours sleep, stress '+pending.body.stress_level+'/10, '+pending.body.condition_mode+' conditions. Retry uses these exact answers.':'';
    if(pending){$('prepare').disabled=$('submit').disabled=$('ack').disabled=true;$('submit-help').textContent='Resolve the earlier save below before starting another assessment.';}
    ['run','sleep','stress','condition-mode'].forEach(id=>$(id).disabled=busy||!!pending);
  }
  const date = value => value && !Number.isNaN(new Date(value).getTime()) ? new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Kuala_Lumpur',dateStyle:'medium',timeStyle:'medium'}).format(new Date(value))+' MYT' : 'Start not supplied';
  const malaysiaDay = (value = new Date()) => new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Kuala_Lumpur', year: 'numeric', month: '2-digit', day: '2-digit'
  }).format(value);
  const summaryKey = 'stride:today-recommendation';
  let summaryVersion = 0;
  function clearTodayRecommendation() {
    summaryVersion++;
    try { window.sessionStorage.removeItem(summaryKey); } catch { /* Storage may be unavailable. */ }
    showTodayRecommendation();
  }
  function rememberTodayRecommendation(result) {
    if (result.temporary_condition.mode !== 'current') return;
    summaryVersion++;
    const { id, revision, started_at, source } = result.reference;
    const summary = {
      owner, direction: result.direction, action: result.action,
      reference: { id, revision, started_at, source },
      temporary_condition: { mode: 'current', observed_at: result.temporary_condition.observed_at }
    };
    try { window.sessionStorage.setItem(summaryKey, JSON.stringify(summary)); } catch { /* The card still works in this view. */ }
    showTodayRecommendation(summary);
  }
  async function restoreTodayRecommendation(user) {
    let saved;
    try { saved = JSON.parse(window.sessionStorage.getItem(summaryKey)); } catch { return; }
    if (!saved) return;
    const at = new Date(saved.temporary_condition?.observed_at ?? NaN);
    if (saved.owner !== user?.id || !Number.isFinite(at.getTime()) || malaysiaDay(at) !== malaysiaDay()) {
      clearTodayRecommendation(); return;
    }
    const version = ++summaryVersion;
    try {
      const { record } = await api(`/api/workouts/${encodeURIComponent(saved.reference.id)}`);
      if (version !== summaryVersion || window.strideAuth?.getUser()?.id !== user.id) return;
      if (record.id !== saved.reference.id || record.revision !== saved.reference.revision || record.review_status !== 'confirmed') clearTodayRecommendation();
      else showTodayRecommendation(saved);
    } catch (error) {
      if (version !== summaryVersion) return;
      if (['unauthenticated','not_found'].includes(error.code)) clearTodayRecommendation();
      else showTodayRecommendation();
    }
  }
  function showTodayRecommendation(result) {
    const summary = document.getElementById('today-recommendation-summary');
    if (!summary) return;
    const observedAt = new Date(result?.temporary_condition?.observed_at ?? NaN);
    const today = result?.temporary_condition?.mode === 'current' &&
      Number.isFinite(observedAt.getTime()) && malaysiaDay(observedAt) === malaysiaDay();
    const action = document.getElementById('today-recommendation-action');
    const reference = document.getElementById('today-recommendation-reference');
    summary.textContent = today ? `${result.direction} · Experimental` : 'No recommendation yet';
    action.textContent = today ? result.action : '';
    reference.textContent = today ? `Compared with ${result.reference.source === 'manual' ? 'Manual' : 'Polar'} run #${result.reference.id} · ${date(result.reference.started_at)}. Assessed ${date(observedAt)}.` : '';
    action.hidden = reference.hidden = !today;
  }
  const selected = () => simple ? chosen : items.find(r => r.id === $('run').value);
  const snapshot = () => JSON.stringify([$('run').value,$('sleep').value,$('stress').value,$('condition-mode').value]);
  function message(text,error=false){$('message').textContent=text;$('message').className=error?'is-error':'';}
  function clearErrors(){Object.entries(errors).forEach(([id,error])=>{$(error).textContent='';$(id).removeAttribute('aria-invalid');});}
  function focusField(id){(simple&&id==='run'?$('reference'):simple&&id==='prepare'&&$('prepare').hidden?$('submit'):$(id)).focus();}
  function field(id,text){$(errors[id]).textContent=text;$(id).setAttribute('aria-invalid','true');}
  function cards() {
    if(!simple)return;
    const list=$('run-cards');list.replaceChildren();
    for(const r of [...items].sort((a,b)=>(b.started_at||'').localeCompare(a.started_at||''))) {
      const button=document.createElement('button');button.type='button';button.className='rec-run-card';button.disabled=busy||!!pending;
      const title=document.createElement('strong'),meta=document.createElement('span'),action=document.createElement('span');
      title.textContent=date(r.started_at);
      meta.textContent=`${r.duration_seconds==null?'Duration missing':new Intl.NumberFormat('en-MY',{maximumFractionDigits:3}).format(r.duration_seconds/60)+' min'} · ${r.exercise_intensity||'Effort not rated'} · ${r.source==='manual'?'Manual':'Polar'} · ${r.review_status==='confirmed'?'Confirmed':r.review_status==='pending'?'Needs review':'Rejected'}`;
      action.textContent=r.review_status==='confirmed'?'Choose this run':'Review this run';button.append(title,meta,action);
      button.onclick=()=>{
        if(busy||pending)return;
        if(r.review_status!=='confirmed') {window.strideRecords?.reviewForRecommendation(r.id);return;}
        window.strideRecords?.cancelRecommendationIntent();creating=false;chosen=r;$('run').value=r.id;
        reference();$('picker').hidden=true;
        if(validateReference(r))prepareContext();else document.getElementById('rec-editor').open=true;
      };
      list.append(button);
    }
    if(!items.length)list.textContent=listState==='loading'?'Loading saved runs…':listState==='error'?'Saved runs could not be loaded. Choose Refresh runs to try again.':'No saved runs on this page. Import from Polar or add a manual run.';
  }
  function simpleControls() {
    if(!simple)return;
    $('submit').disabled=busy||!!pending||!chosen||chosen.review_status!=='confirmed';
    const editing=chosen&&window.strideRecords?.workoutEditing(chosen.id);
    $('submit').disabled ||= !!editing;
    document.getElementById('start-manual').disabled=busy||!!pending;
    $('submit').textContent=saveBusy?'Getting and saving result…':assessment||!chosen||chosen.review_status!=='confirmed'?'Get recommendation':'Review conditions for a new assessment';
    $('submit').className='button button--primary';
    $('prepare').hidden=!assessment||!!pending||!chosen||chosen.review_status!=='confirmed';
    $('prepare').textContent=busy?'Preparing assessment time…':'Refresh assessment time';
    $('change-run').hidden=!chosen&&!creating;$('change-run').disabled=busy||!!pending;
    $('submit-help').textContent=pending?'Resolve the earlier save below before starting another assessment.':busy?'Please wait for the current check to finish.':!chosen?'Choose a run above to continue.':chosen.review_status!=='confirmed'?'Save any edits and confirm the selected run above.':assessment?'Review your answers for the displayed time, then Get recommendation.':'Prepare a fresh assessment time, then review your answers before getting another result.';
    if(editing)$('submit-help').textContent='Finish saving and confirming your edits to this run before continuing.';
    $('output').hidden=$('result').hidden&&$('save-panel').hidden;
    cards();
  }
  function render(){
    ['reload','prepare','submit','prev','next'].forEach(id=>$(id).disabled=busy);
    $('prev').disabled ||= page<=1; $('next').disabled ||= page*limit>=total;
    $('run').disabled=busy; $('ack').disabled=busy||!assessment;
    $('submit').disabled ||= !assessment || !$('ack').checked;
    $('prepare').textContent=busy?'Checking…':assessment?'Refresh assessment time':'Check inputs & review assessment time';
    $('prepare').className='button '+(assessment?'button--secondary':'button--primary');
    $('submit').className='button '+(assessment?'button--primary':'button--secondary');
    $('test').setAttribute('aria-busy',String(busy));
    $('submit-help').textContent=busy?'Please wait for the current check to finish.':!assessment?'Check your inputs in step 3 before viewing a result.':!$('ack').checked?'Review the displayed time and answers, then select the acknowledgement in step 3.':'Your inputs have been checked. View the experimental comparison; readiness remains unverified.';
    pendingControls();
    simpleControls();
  }
  function invalidate(text='Answers changed or resumed. Check the inputs again for a fresh assessment time.'){
    generation++; assessment=null; hideResult(); if(!pending && !saveBusy && $('save-panel'))$('save-panel').hidden=true; $('ack').checked=false; $('cutoff').textContent=text;$('input-summary').textContent='';render();
  }
  async function api(path,body){
    const response=await fetch(path,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(20000),...(body?{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)}:{})});
    let payload;try{payload=await response.json();}catch{throw new Error('The service returned an unreadable response. Try again.');}
    if(!response.ok){const e=new Error(payload.error?.message||'The service could not complete this request.');e.code=payload.error?.code;e.fields=payload.error?.fields||{};e.data=payload.data;e.status=response.status;throw e;}
    if(!payload.data)throw new Error('The service returned an incomplete response. Try again.');return payload.data;
  }
  function clearAccount(){chosen=null;creating=false;if(simple){$('picker').hidden=false;$('output').hidden=true;}pending=null;if($('save-panel'))$('save-panel').hidden=true;items=[];assessment=null;$('run').replaceChildren(new Option('Choose a run',''));['sleep','stress','condition-mode'].forEach(id=>$(id).value='');if($('condition-mode').type==='hidden')$('condition-mode').value='current';$('reference').textContent='Choose a run after reloading your account.';total=0;page=1;invalidate();}
  async function identity(){
    const epoch=accountEpoch; const me=await api('/api/auth/me'), next=me.user.id;
    if(epoch!==accountEpoch)throw Object.assign(new Error('Account request superseded.'),{code:'superseded_request'});
    if(owner && owner!==next){clearTodayRecommendation();clearAccount();owner=next;throw Object.assign(new Error('Your account changed. Reload runs to start a new comparison.'),{code:'account_changed'});}
    owner=next;recoverPending();$('sign-in').hidden=true;
  }
  function showError(e){
    if(e.code==='superseded_request')return;
    hideResult();
    if (['unauthenticated','account_changed','stale_record','not_found'].includes(e.code)) clearTodayRecommendation();
    if(e.code==='unauthenticated'||e.code==='account_changed'){clearAccount();if(e.code==='unauthenticated'){$('sign-in').hidden=false;owner='';}}
    const descriptions={unauthenticated:'Sign in to continue, then reload your runs.',account_changed:'Your account changed. Previous answers were cleared. Reload runs to continue.',stale_record:'This run changed elsewhere. Reload runs, select it again and check the updated details.',assessment_context_expired:'The assessment time expired or was replaced. Check your inputs again and acknowledge the new time.',csrf_failed:'Your secure session changed. Check inputs again, then deliberately retry.',reference_context_limitation:'Reference limitation: '+e.message,reference_information_missing:'Reference details missing: '+e.message,reference_information_invalid:'Reference details invalid: '+e.message,missing_information:'Some answers are missing. Check the highlighted fields.',invalid_information:'Some answers are invalid. Check the highlighted fields.',not_found:'This run is no longer available. Reload runs and choose another.'};
    descriptions.reference_activity_unclassified = 'Activity type not recorded. Open this entry for review and confirm whether it was a run, then save and confirm it again.';
    message(descriptions[e.code]||'Service error: '+(e.message==='Failed to fetch'?'Could not connect. Your answers are kept; try again.':e.message),true);
    const map={sleep_hours:'sleep',stress_level:'stress',condition_mode:'condition-mode',context_confirmed:'ack',workout_id:'run',duration_seconds:'run',exercise_intensity:'run',average_heart_rate_bpm:'run',sport_type:'run'};
    Object.entries(e.fields||{}).forEach(([key,value])=>{if(map[key])field(map[key],value);});
    if(['reference_activity_unclassified','reference_context_limitation','reference_information_missing','reference_information_invalid','stale_record','not_found'].includes(e.code))field('run',descriptions[e.code]);
    if(e.code==='assessment_context_expired')field('prepare',descriptions[e.code]);
    const first=Object.keys(errors).find(id=>$(errors[id]).textContent);
    if(first)focusField(first);else{$('message').setAttribute('tabindex','-1');$('message').focus();}
  }
  function reference(){clearTodayRecommendation();invalidate();clearErrors();const r=selected();
    $('reference').textContent=r?`${r.source === 'manual' ? 'Manual' : 'Polar'} run #${r.id} · ${date(r.started_at)}\nDuration: ${r.duration_seconds??'Missing'} seconds (comparison only)\nManual intensity: ${r.exercise_intensity??'Not rated'} · ${r.review_status==='confirmed'?'Confirmed':'Needs review'}\nAverage heart rate: ${r.average_heart_rate_bpm==null?'Not supplied — optional':r.average_heart_rate_bpm+' bpm — optional context'}`:'Select a run to review its date, duration and effort.';
    if(r)validateReference(r);message('Review the selected run, then enter the conditions you want to explore.');
    if(simple){$('picker').hidden=!!r||creating;if(r)$('reference').textContent=`${r.source==='manual'?'Manual':'Polar'} · ${date(r.started_at)}\n${r.duration_seconds==null?'Duration missing':new Intl.NumberFormat('en-MY',{maximumFractionDigits:3}).format(r.duration_seconds/60)+' min'} · Effort: ${r.exercise_intensity||'Not rated'} · ${r.review_status==='confirmed'?'Confirmed':'Needs review'}`;simpleControls();}
  }
  function validateReference(r){
    const missing=[];
    if (window.strideRunReference.unclassified(r)) missing.push('Activity type not recorded. Review this entry and explicitly save it as a run if accurate, then review its effort and confirm again.');
    else if (!window.strideRunReference.isRunning(r)) missing.push('This saved activity is not classified as a supported run. Choose a running entry.');
    if(r.review_status!=='confirmed')missing.push(simple?'Review and confirm this run in the inline editor above.':'Review and confirm this run in Run History first.');
    if(!r.started_at||new Date(r.started_at)>new Date())missing.push('A known, past run start is required.');
    if(r.duration_seconds==null||!Number.isFinite(Number(r.duration_seconds))||Number(r.duration_seconds)<=0)missing.push('Save a positive duration for this run.');
    if(!['Low','Medium','High'].includes(r.exercise_intensity))missing.push('Save your manual intensity rating for this run.');
    if(missing.length)field('run','Reference needs review: '+missing.join(' '));return !missing.length;
  }
  function validate(){
    clearErrors();let valid=true;const r=selected();
    if(!r){field('run','Choose a saved reference run.');valid=false;}else valid=validateReference(r);
    if(!['current','hypothetical'].includes($('condition-mode').value)){field('condition-mode','Choose current or hypothetical conditions.');valid=false;}
    for(const [id,max] of [['sleep',24],['stress',10]]){
      const raw=$(id).value, n=Number(raw), min=id==='sleep'?0:1;
      if(raw===''&&!$(id).validity?.badInput){field(id,id==='sleep'?'Enter your sleep hours. Leave the test unevaluated if unknown.':'Choose a stress number from 1 to 10.');valid=false;}
      else if($(id).validity?.badInput||!Number.isFinite(n)||n<min||n>max||(id==='stress'&&!Number.isInteger(n))){field(id,id==='sleep'?'Enter a number from 0 to 24 hours.':'Use a whole number from 1 to 10.');valid=false;}
    }
    if(!valid){message('Check the highlighted requirements before continuing.',true);Object.keys(errors).find(id=>{if($(errors[id]).textContent){focusField(id);return true;}return false;});}return valid;
  }
  async function load(){
    if(busy)return;listState='loading';invalidate(simple?'Choose a confirmed run to prepare the assessment time.':'Choose a run and enter conditions, then check your inputs.');clearErrors();busy=true;render();const ticket=generation;message('Loading your saved runs…');
    try{await identity();csrf=(await api('/api/auth/csrf')).csrf_token;const data=await api('/api/rule-test?page='+page+'&limit='+(simple?6:20));if(ticket!==generation)return;
      listState='ready';items=data.items;limit=data.limit;total=data.total;$('run').replaceChildren(new Option('Choose a run',''));items.forEach(r=>$('run').add(new Option(`${date(r.started_at)} · ${r.source === 'manual' ? 'Manual' : 'Polar'} · ${r.review_status==='confirmed'?'Confirmed':'Needs review'} · Run #${r.id}`,r.id)));
      $('reference').textContent='Select a run to review its date, duration and effort.';$('page').textContent=`Page ${page}`;message(pending?'An earlier assessment save needs confirmation. Go to step 4 to retry its original request.':items.length?'Start by choosing a reference run.':'No saved entries on this page. Try another page, import from Polar or add a manual run.');
      if(simple&&chosen){const fresh=(await api('/api/workouts/'+encodeURIComponent(chosen.id))).record;if(ticket!==generation)return;if(fresh.revision!==chosen.revision){chosen=null;$('picker').hidden=false;message('Your chosen run changed. Review its latest details and choose it again.',true);}else{$('run').value=chosen.id;reference();}}
      if(simple){cards();if(pending)message('An earlier assessment save needs confirmation. Retry its original request below.');}
    }catch(e){if(ticket===generation||e.code==='account_changed'){listState='error';items=[];$('run').replaceChildren(new Option('Reload runs to try again',''));$('reference').textContent='Saved runs could not be loaded.';showError(e);}}finally{finish();}
    if(simple&&chosen?.review_status==='confirmed'&&!pending&&inRecommendation())prepareContext();
  }
  $('reload').onclick=load;$('prev').onclick=()=>{if(!busy&&page>1){page--;load();}};$('next').onclick=()=>{if(!busy&&page*limit<total){page++;load();}};
  $('run').onchange=reference;
  ['sleep','stress','condition-mode'].forEach(id=>$(id).addEventListener('input',()=>{clearTodayRecommendation();if(simple){hideResult();if(!pending&&!saveBusy)$('save-panel').hidden=true;$('ack').checked=false;render();}else invalidate();clearErrors();}));
  $('ack').addEventListener('input',()=>{hideResult();render();});
  async function prepareContext(){
    if(simple&&selected()&&window.strideRecords?.workoutEditing(selected().id))return;
    if(busy||pending)return;invalidate();if(simple?(!selected()||!validateReference(selected())):!validate())return;const r=selected(), ticket=generation, values=snapshot();busy=true;render();message('Checking the reference and preparing your assessment time…');
    try{await identity();if(ticket!==generation)return;csrf=(await api('/api/auth/csrf')).csrf_token;const data=await api(`/api/rule-test?assessment_context=1&workout_id=${encodeURIComponent(r.id)}&expected_revision=${r.revision}`);if(ticket!==generation)return;
      assessment={...data,values};$('cutoff').textContent=`Assessment time: ${date(data.observed_at)}. Review these answers for this time.`;$('input-summary').textContent=`${$('condition-mode').value==='hypothetical'?'Hypothetical':'Current'} conditions · Sleep: ${$('sleep').value} hours · Stress: ${$('stress').value}/10 · Run #${r.id}.`;
      message(simple?'Reference selected. Enter or review your sleep and stress for the displayed time.':'Inputs checked. Read the comparison assumptions and acknowledge your answers in step 3.');
      if(simple)$('input-summary').textContent='';
    }catch(e){if(ticket===generation||e.code==='account_changed')showError(e);}finally{finish();}
    if(simple&&assessment&&ticket===generation&&inRecommendation())$('sleep').focus();
  }
  $('prepare').onclick=prepareContext;
  function hideResult() {
    $('result').hidden=true;
    window.strideInsights?.clear('rec-hr');
    if (window.strideInsights) $('method').replaceChildren();
  }
  function displayResult(data) {
      hideResult();
      if(data.policy_version!=='experimental-heuristic-v0.4'||data.status!=='demonstration_only'||data.readiness_established!==false||!['Increase','Maintain','Reduce'].includes(data.direction)||!data.changes||!Array.isArray(data.context_limitations))throw new Error('The result format was unexpected. No comparison is displayed.');
      $('heading').textContent=data.direction;$('action').textContent=data.action;$('explanation').textContent=data.explanation;
      const words={increase:'Increase',reduce:'Reduce',unchanged:'Unchanged'};$('duration-change').textContent=words[data.changes.duration]||'Not supplied';$('intensity-change').textContent=words[data.changes.intensity]||'Not supplied';
      $('dimensions').textContent=data.affected_dimensions.length?'Changes: '+data.affected_dimensions.join(' and ')+'.':'Both dimensions stay unchanged in this demonstration.';
      $('timing').textContent=`${data.reference.source === 'manual' ? 'Manual' : 'Polar'} run #${data.reference.id} · ${date(data.reference.started_at)}\nBaseline duration: ${data.comparison.duration_seconds} seconds · Manual intensity: ${data.comparison.exercise_intensity}. This is the saved comparison, not a new target.`;
      $('result-conditions').textContent=`${data.temporary_condition.mode==='hypothetical'?'Hypothetical':'Current'} conditions: sleep ${data.temporary_condition.sleep_hours} hours · stress ${data.temporary_condition.stress_level}/10\nAssessment evaluated: ${date(data.temporary_condition.evaluated_at)}\nCondition observation cutoff: ${date(data.temporary_condition.observed_at)}`;
      $('limitations').textContent=data.warning+' '+data.context_limitations.join(' ');$('trace').textContent=JSON.stringify({policy:data.policy_version,rule:data.rule,reference_revision:data.reference.revision,optional_context:data.optional_context,context_state:data.context_state,readiness_established:data.readiness_established},null,2);

      window.strideInsights?.method($('method'),data);
      if(simple)$('output').hidden=false;$('result').hidden=false;(simple?$('output'):$('result')).focus();
  }
  async function sendAssessment(body,ticket,retry=false) {
    const requestOwner=body.expected_owner, requestEpoch=accountEpoch;
    busy=true;saveBusy=true;render();saving('Evaluating and saving your experimental assessment…','saving');message('Evaluating and saving…');
    try {
      await identity();if(owner!==requestOwner||requestEpoch!==accountEpoch)return;
      csrf=(await api('/api/auth/csrf')).csrf_token;
      if(owner!==requestOwner||requestEpoch!==accountEpoch)return;
      const data=await api('/api/rule-test',body);
      // Resolve a committed request even when navigation invalidated the visible comparison.
      const saved=data.persistence?.saved===true && data.persistence?.state==='saved' && typeof data.persistence.history_id==='string';
      const disabled=data.persistence?.state==='not_enabled';
      if(saved||disabled)resolvePending(body);
      if(owner!==requestOwner||requestEpoch!==accountEpoch)return;
      if(saved){saving('Saved assessment #'+data.persistence.history_id+(data.persistence.replayed?' · original save recovered.':'.'),'saved');window.dispatchEvent?.(new CustomEvent('stride-assessment-saved',{detail:{id:data.persistence.history_id}}));}
      else if(disabled)saving('Not saved. Permanent assessment saving is not enabled.','not_enabled');
      else saving('Save status unknown. Retry the original assessment to confirm persistence.');
      if(ticket!==generation)return;
      displayResult(data);
      window.strideInsights?.recommendation(data,body,owner,retry);
      if(saved||disabled)rememberTodayRecommendation(data);
      message(saved?'Experimental assessment saved. Open Analytics to revisit its original snapshot.':'Experimental comparison complete. See its saving status below.');
    } catch(e) {
      const definite=['missing_information','invalid_information','invalid_input','reference_information_missing','reference_information_invalid','reference_activity_unclassified','reference_context_limitation','stale_record','not_found','assessment_context_expired'];
      if(definite.includes(e.code))resolvePending(body);
      if(owner!==requestOwner||requestEpoch!==accountEpoch)return;
      if(e.data?.persistence && e.code==='recommendation_save_failed') {
        const state=e.data.persistence.state;
        saving(state==='unsaved'?'Not saved. Retry the original assessment to save it.':'Save status unknown. It may already be saved; retry the original assessment to confirm.',state);
        if(ticket===generation){displayResult(e.data);message('The comparison is available, but saving is not confirmed.',true);}
      } else {
        saving(definite.includes(e.code)?'Not saved. Review the reported issue before starting a new assessment.':e.code==='assessment_retry_conflict'?'The original request conflicts with a saved assessment. Check Analytics before deliberately starting a new one.':'Save status unknown. Retry the original request after the service or sign-in is restored.',definite.includes(e.code)?'unsaved':'unknown');
        if(ticket===generation||e.code==='account_changed')showError(e);
      }
    } finally {
      saveBusy=false;assessment=null;$('ack').checked=false;$('cutoff').textContent='For a new assessment, check inputs again and review a fresh assessment time.';finish();
    }
  }
  const submit=async e=>{
    if(simple&&selected()&&window.strideRecords?.workoutEditing(selected().id)){message('Save and confirm the edited run first.',true);return;}
    e.preventDefault();if(busy||pending)return;hideResult();if(!validate())return;
    if(simple) {
      if(!assessment){await prepareContext();message('Review your answers for the new displayed time, then choose Get recommendation.');return;}
      // This deliberate click acknowledges the already displayed cutoff, answers and assumptions.
      assessment.values=snapshot();$('ack').checked=true;
    }
    if(!assessment||assessment.values!==snapshot()){invalidate();field('prepare','Check inputs again to prepare a fresh assessment time.');message('Check your inputs in step 3 first.',true);return;}
    if(!$('ack').checked){field('ack','Review the displayed answers and acknowledge the comparison.');return;}
    const r=selected(),context=assessment,ticket=generation;
    const body={workout_id:r.id,expected_revision:r.revision,expected_owner:owner,sleep_hours:Number($('sleep').value),stress_level:Number($('stress').value),condition_mode:$('condition-mode').value,assessment_token:context.assessment_token,context_confirmed:true};
    try{retainPending(body);}catch{saving('Not sent. This browser could not retain the recovery request. Allow session storage before trying again.','unsaved');return;}
    await sendAssessment(body,ticket);
  };
  if($('retry'))$('retry').onclick=async()=>{if(!pending||busy)return;clearErrors();await sendAssessment(pending.body,generation,true);};
  if($('new-assessment'))$('new-assessment').onclick=()=>{
    if(!pending||busy)return;
    if(!window.confirm('The earlier assessment may already be saved. Check Analytics or retry it first. Starting a new assessment abandons this recovery request and can create a separate history entry. Start a new assessment?'))return;
    resolvePending(pending.body);invalidate();saving('Prepare a fresh assessment time for your new answers. The earlier result, if saved, remains in Analytics.','new');
  };
  const resume=()=>{invalidate('This page was resumed. Review current conditions for a fresh assessment time.');if(!document.hidden&&!busy&&owner)identity().then(()=>{restoreTodayRecommendation(window.strideAuth?.getUser());if(simple&&inRecommendation()&&chosen?.review_status==='confirmed'&&!pending)prepareContext();}).catch(showError);};
  document.addEventListener('visibilitychange',resume);window.addEventListener('pageshow',event=>{if(event.persisted)resume();});
  let day=malaysiaDay();
  setInterval(()=>{const next=malaysiaDay();if(day!==next){day=next;clearTodayRecommendation();invalidate('A new Malaysia day has started. Review today’s conditions and check inputs again.');}},1000);
  if ($('test').tagName !== 'DIV') $('test').onsubmit=submit;
  if ($('submit').type === 'button') $('submit').onclick=submit;
  window.addEventListener('stride-user',()=>{
    accountEpoch++;
    const user = window.strideAuth?.getUser();
    if (user) restoreTodayRecommendation(user); else clearTodayRecommendation();
    clearAccount();owner='';reloadRequested=!!user&&busy;if(user&&!busy)load();
  });
  window.addEventListener('hashchange',()=>{invalidate('Review your answers for a fresh assessment time before getting a recommendation.');if(simple&&inRecommendation()&&chosen?.review_status==='confirmed'&&!busy&&!pending)prepareContext();});
  window.addEventListener('stride-workout-changed',()=>{clearTodayRecommendation();invalidate('Run details changed. Reload runs or choose Use this run before continuing.');});
  // Explicit calendar choice, including records outside the paginated picker.
  // Route change invokes the existing context validation; never submit here.
  if(simple) window.strideCalendarReference=(run,expectedOwner)=>{
    if(busy||pending||saveBusy||!owner||String(owner)!==expectedOwner)
      return 'Open Recommendation and finish the current request or retry before changing runs.';
    if(window.strideRecords?.hasUnsavedChanges())
      return 'Save or finish your open edits in Recommendation before switching runs.';
    if(($('sleep').value||$('stress').value)&&!window.confirm('Start a fresh check-in for this run? This clears the sleep and stress entries in Recommendation.'))return 'Your check-in is unchanged.';
    window.strideRecords?.cancelRecommendationIntent();
    document.getElementById('rec-editor').open=false;
    $('sleep').value=$('stress').value='';
    $('condition-mode').value='current';
    creating=false; chosen=run;
    items=[...items.filter(item=>item.id!==run.id),run];
    const select=$('run');
    if(!Array.from(select.options).some(o=>o.value===run.id))select.add(new Option('Run #'+run.id,run.id));
    select.value=run.id;
    reference();
    location.hash='recommendation';
    return '';
  };
  window.addEventListener('stride-use-run', event => {
    if (busy||pending) { message('Resolve the current assessment save first. Wait for the current request to finish, then choose Use this run again.',true); return; }
    const record = event.detail;
    if(simple){creating=false;chosen=record;}
    const select = $('run');
    items = [...items.filter(item => item.id !== record.id), record];
    const label = `${date(record.started_at)} · ${record.source === 'manual' ? 'Manual' : 'Polar'} · Confirmed · Run #${record.id}`;
    const option = Array.from(select.options).find(item => item.value === record.id);
    if (option) option.text = label; else select.add(new Option(label, record.id));
    select.value = record.id;
    reference();
    if (validateReference(record)) {if(simple&&inRecommendation())prepareContext();else $('sleep').focus();} else {if(simple)document.getElementById('rec-editor').open=true;select.focus();}
  });
  if(simple) {
    document.getElementById('rec-editor').addEventListener('toggle',()=>{
      if(!document.getElementById('rec-editor').open||!chosen||busy||pending)return;
      if(window.strideRecords?.currentWorkout()?.id!==chosen.id)window.strideRecords?.reviewForRecommendation(chosen.id);
      else window.strideRecords?.continueWithWorkout(chosen.id);
    });
    $('change-run').onclick=()=>{if(busy||pending)return;$('picker').hidden=false;$('run-cards').querySelector('button')?.focus();};
    window.addEventListener('stride-reference-review',event=>{if(pending)return;creating=false;chosen=event.detail;reference();});
    window.addEventListener('stride-reference-new',()=>{if(pending)return;creating=true;chosen=null;$('run').value='';reference();});
    window.addEventListener('stride-workout-edit',event=>{if(chosen&&chosen.id===event.detail.id)invalidate('Run edits are not saved yet. Save and confirm the edited run before continuing.');});
    window.addEventListener('stride-polar-imported',()=>{if(inRecommendation()&&!busy&&!chosen&&!pending)load();});
  }
  if (!window.strideAuth || window.strideAuth.getUser()) load(); else render();
})();
