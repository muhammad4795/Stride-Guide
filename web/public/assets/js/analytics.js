(() => {
  'use strict';
  const $ = id => document.getElementById('analytics-' + id);
  if (!$('page')) return;
  const active = () => location.hash === '#analytics' && (!window.strideAnalytics || window.strideAnalytics.section() === 'history');
  const directions = ['Increase', 'Maintain', 'Reduce'];
  let owner = '', generation = 0, page = 1, total = 0, limit = 10, filters = {}, busy = false, detailButton = null;
  const date = value => value && Number.isFinite(new Date(value).getTime()) ? new Intl.DateTimeFormat('en-GB', { timeZone:'Asia/Kuala_Lumpur', dateStyle:'medium', timeStyle:'medium' }).format(new Date(value)) + ' MYT' : 'Not recorded';
  const node = (tag, text, cls) => { const el = document.createElement(tag); if (text != null) el.textContent = text; if (cls) el.className = cls; return el; };
  function status(text, error = false) { $('status').textContent = text; $('status').className = error ? 'field-error' : 'field-help'; }
  function controls() { $('prev').disabled = busy || page <= 1; $('next').disabled = busy || page * limit >= total; $('refresh').disabled = busy; $('page').setAttribute('aria-busy', String(busy)); }
  function clear() { generation++; busy = false; page = 1; total = 0; filters = {}; detailButton=null; ['from','to'].forEach(id=>{$(id+'-error').textContent='';$(id).removeAttribute('aria-invalid');}); $('period').textContent=$('page-number').textContent=''; $('from').value = $('to').value = ''; $('results').hidden = $('detail').hidden = true; $('list').replaceChildren(); $('detail-content').replaceChildren(); $('bars').replaceChildren(); $('chart-text').textContent = ''; ['total',...directions.map(d=>d.toLowerCase())].forEach(id=>$(id).textContent='—'); controls(); }
  async function request(path) {
    const response = await fetch(path, { credentials:'same-origin', cache:'no-store', signal:AbortSignal.timeout(20000) });
    const payload = await response.json();
    if (!response.ok) throw Object.assign(new Error(payload.error?.message || 'Could not load assessments.'), { code:payload.error?.code, fields:payload.error?.fields });
    if (!payload.data) throw new Error('The history response was incomplete.');
    return payload.data;
  }
  async function identity() { const data = await request('/api/auth/me'); if (String(data.user?.id) !== owner) throw Object.assign(new Error('Your account changed. Reload the page to continue.'), { code:'account_changed' }); }
  function failure(error) {
    const messages = { history_not_enabled:'Saved assessment history is not enabled yet.', history_migration_pending:'Saved assessment history is not ready. Please try again later.', history_unavailable:'Saved assessment history is temporarily unavailable. Try refreshing.', unauthenticated:'Sign in again to view your saved assessments.', account_changed:'Your account changed. Reload the page to view its assessments.', not_found:'This saved assessment is unavailable or does not belong to your account. Return to the list and refresh.' };
    if (['unauthenticated','account_changed'].includes(error.code)) { clear(); owner = ''; }
    status(messages[error.code] || 'Could not load assessments. Your date choices are kept; please try again.', true);
    for (const [field, message] of Object.entries(error.fields || {})) { const id = { date_from:'from', date_to:'to' }[field]; if (id) { $(id+'-error').textContent = message; $(id).setAttribute('aria-invalid','true'); } }
  }
  function showList(data) {
    if (!Array.isArray(data.items) || !Number.isInteger(data.total) || !directions.every(d=>Number.isInteger(data.summary?.[d]) && data.summary[d]>=0) || directions.reduce((n,d)=>n+data.summary[d],0)!==data.total) throw new Error('Incomplete full-history summary.');
    total = data.total; page = data.page; limit = data.limit;
    $('total').textContent = String(total);
    $('period').textContent = `Assessment dates · ${data.filters.date_from || 'Beginning'} to ${data.filters.date_to || 'present'} · Malaysia time`;
    const max = Math.max(1,...directions.map(d=>data.summary[d])); $('bars').replaceChildren();
    for (const direction of directions) {
      const count = data.summary[direction]; $(direction.toLowerCase()).textContent = String(count);
      const row = node('div',null,'analytics-bar'); row.append(node('span',direction));
      const track = node('div',null,'analytics-bar-track'); const bar = node('div',null,'analytics-bar-fill '+direction.toLowerCase()); bar.style.width = (count / max * 100) + '%'; track.append(bar); row.append(track,node('strong',String(count))); $('bars').append(row);
    }
    $('chart-text').textContent = `${total} saved experimental assessments: ${directions.map(d=>`${d} ${data.summary[d]}`).join(', ')}. These are counts, not training outcomes.`;
    $('list').replaceChildren();
    if (!data.items.length) {
      $('list').append(node('p',total ? 'No assessments on this page. Return to the previous page or refresh.' : Object.keys(filters).length ? 'No saved assessments in these dates. Try All dates or choose another period.' : 'No saved assessments yet. Choose a confirmed run, enter current sleep and stress, then get an experimental recommendation. It appears here once saving succeeds.'));
      if (!total && !Object.keys(filters).length) { const link=node('a','Get an experimental recommendation','button button--secondary');link.href='#recommendation';$('list').append(link); }
    }
    data.items.forEach(item => {
      const article = node('article'); const text = node('div'); text.append(node('h3',item.direction),node('p','Assessed '+date(item.assessed_at)),node('p',`Reference run #${item.reference_workout_id} · ${item.affected_dimensions.length ? 'Changes: '+item.affected_dimensions.join(' and ') : 'Duration and intensity unchanged'}`,'field-help'));
      const button = node('button','View assessment '+item.id,'button button--secondary'); button.type='button'; button.addEventListener('click',()=>detail(item.id,button)); article.append(text,button); $('list').append(article);
    });
    $('page-number').textContent = `Page ${page} of ${Math.max(1,Math.ceil(total/limit))} · ${total} saved`;
    $('results').hidden = false; status(total ? 'Saved assessments are up to date.' : 'No saved assessments found.');
    if (data.items.length && active()) window.dispatchEvent?.(new CustomEvent('stride-assessments-viewed',{detail:{owner}}));
  }
  async function load(resetPage = false) {
    if (!owner || !active()) return;
    const ticket = ++generation; if (resetPage) page = 1;
    busy = true; $('results').hidden = $('detail').hidden = true; controls(); status('Loading saved assessments…');
    const query = new URLSearchParams({page:String(page),limit:String(limit),...filters});
    try { await identity(); if(ticket!==generation)return; const data = await request('/api/recommendation-history?'+query); await identity(); if(ticket!==generation)return; showList(data); }
    catch(error) { if(ticket===generation) failure(error); }
    finally { if(ticket===generation) { busy=false; controls(); } }
  }
  function entry(list, label, value) { const wrap=node('div'); wrap.append(node('dt',label),node('dd',value == null ? 'Not recorded' : String(value))); list.append(wrap); }
  async function detail(id, button) {
    const ticket=++generation; busy=true; detailButton=button; controls(); $('detail').hidden=false; $('detail-content').replaceChildren(node('p','Loading the recorded snapshot…')); $('detail').focus(); status('Loading assessment details…');
    try {
      await identity(); if(ticket!==generation)return;
      const data=await request('/api/recommendation-history/'+encodeURIComponent(id)); await identity(); if(ticket!==generation)return;
      if(data.persistence?.saved!==true || !data.reference || !data.temporary_condition) throw new Error('Incomplete snapshot');
      const r=data.reference,c=data.temporary_condition, content=$('detail-content'); content.replaceChildren();
      content.append(node('p','Experimental assessment · '+(c.mode==='hypothetical'?'Hypothetical conditions':'Current conditions'),'eyebrow'),node('h3',data.direction,'analytics-result'),node('p',data.action));
      window.strideInsights?.method(content,data);
      const list=node('dl',null,'analytics-snapshot');
      entry(list,'Assessment evaluated at',date(c.evaluated_at)); entry(list,'Condition observation cutoff',date(c.observed_at));
      entry(list,'Reference run happened at',date(r.started_at)); entry(list,'Reference source',r.source==='manual'?'Manual':r.source==='polar'?'Polar':r.source);
      entry(list,'Reference run / recorded revision',`#${r.id} / ${r.revision}`); entry(list,'Run duration',`${r.duration_seconds} seconds`);
      entry(list,'Run intensity',r.exercise_intensity); entry(list,'Average heart rate',r.average_heart_rate_bpm==null?'Not recorded · optional':`${r.average_heart_rate_bpm} bpm`);
      entry(list,'Sleep',`${c.sleep_hours} hours`); entry(list,'Stress',`${c.stress_level}/10`);
      entry(list,'Sleep period',c.sleep_period); entry(list,'Stress period',c.stress_period);
      entry(list,'Affected dimensions',data.affected_dimensions.length?data.affected_dimensions.join(' and '):'None');
      entry(list,'Duration adjustment',data.changes.duration); entry(list,'Intensity adjustment',data.changes.intensity);
      entry(list,'Policy version',data.policy_version); entry(list,'Matched rule',data.rule);
      content.append(list,node('h3','Recorded explanation'),node('p',data.explanation),node('p',data.warning+' '+data.context_limitations.join(' '),'experiment-note'));
      content.append(node('p','This is the stored snapshot, not a current run lookup. Editing a run leaves it unchanged. Referenced runs cannot currently be deleted while a saved assessment exists.','field-help'));
      status('Showing the saved snapshot.');$('detail').scrollIntoView?.({block:'start',behavior:'instant'});
    } catch(error) { if(ticket===generation) { $('detail-content').replaceChildren(node('p','The saved snapshot could not be loaded. Return to the list and try again.')); failure(error); } }
    finally { if(ticket===generation) { busy=false; controls(); } }
  }
  $('filter').addEventListener('submit',event=>{
    event.preventDefault(); let valid=true;
    for(const id of ['from','to']) { $(id+'-error').textContent=''; $(id).removeAttribute('aria-invalid'); if(!$(id).validity.valid) { $(id+'-error').textContent='Choose a valid date from year 1000 to 9998.'; $(id).setAttribute('aria-invalid','true'); valid=false; } }
    if($('from').value && $('to').value && $('from').value>$('to').value) { $('to-error').textContent='Choose an end date on or after the start date.'; $('to').setAttribute('aria-invalid','true'); valid=false; }
    if(!valid) { $('results').hidden=$('detail').hidden=true; generation++;busy=false;controls();status('Check the assessment dates.',true);return; }
    filters={};if($('from').value)filters.date_from=$('from').value;if($('to').value)filters.date_to=$('to').value;load(true);
  });
  ['from','to'].forEach(id=>$(id).addEventListener('input',()=>{ generation++; busy=false; $('results').hidden=$('detail').hidden=true;controls();status('Dates changed. Choose Apply dates to update the cards, chart and history together.'); }));
  $('reset').onclick=()=>{ $('from').value=$('to').value=''; ['from','to'].forEach(id=>{$(id+'-error').textContent='';$(id).removeAttribute('aria-invalid');}); filters={};load(true); };
  $('refresh').onclick=()=>{ $('from').value=filters.date_from||'';$('to').value=filters.date_to||'';load(true); };
  $('prev').onclick=()=>{if(!busy&&page>1){page--;load();}}; $('next').onclick=()=>{if(!busy&&page*limit<total){page++;load();}};
  $('close').onclick=()=>{generation++;busy=false;controls();$('detail').hidden=true;$('detail-content').replaceChildren();status('Showing saved assessments.');detailButton?.focus();};
  function resume() {
    if ($('from').value !== (filters.date_from || '') || $('to').value !== (filters.date_to || '')) { $('results').hidden=$('detail').hidden=true; status('Dates changed. Choose Apply dates to update the cards, chart and history together.'); return; }
    load();
  }
  window.addEventListener('stride-analytics-section',()=>{generation++;busy=false;controls();if(active())resume();});
  window.addEventListener('stride-user',()=>{clear(); owner=String(window.strideAuth?.getUser()?.id||'');status(owner?'Open Analytics to load saved assessments.':'Sign in to view saved assessments.');if(active()&&owner)load();});
  window.addEventListener('hashchange',()=>{if(active())resume();else{generation++;busy=false;controls();}});
  window.addEventListener('stride-assessment-saved',()=>{page=1;if(active())load(true);});
  owner=String(window.strideAuth?.getUser()?.id||'');if(owner&&active())load();
})();
