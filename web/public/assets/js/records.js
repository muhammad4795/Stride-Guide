(() => {
  'use strict';
  const $ = selector => document.querySelector(selector);
  const all = selector => [...document.querySelectorAll(selector)];
  const api = window.strideAuth;
  const sections = {
    workout: { path: '/api/workouts', form: $('#workout-review-form') },
    condition: { path: '/api/condition-assessments', form: $('#condition-form') }
  };
  let owner = null;
  let generation = 0;
  let listGeneration = 0;
  let recommendationIntent = null;
  const simpleFlow = () => $('#recommendation-page')?.dataset?.flow === 'simple';
  function editor(open=true) { const panel=document.getElementById('rec-editor'); if(panel)panel.open=open; }
  const duration = seconds => seconds == null ? 'Duration missing' : `${new Intl.NumberFormat('en-MY', { maximumFractionDigits: 2 }).format(seconds / 60)} min`;
  function journalEntry(record) {
    const dateBlock=document.createElement('div');dateBlock.className='journal-date';
    const dateValue=new Date(record.started_at ?? NaN),valid=Number.isFinite(dateValue.getTime());
    const day=document.createElement('strong');day.textContent=valid?new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Kuala_Lumpur',day:'numeric',month:'short'}).format(dateValue):'No date';
    const clock=document.createElement('span');clock.textContent=valid?new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Kuala_Lumpur',year:'numeric',hour:'2-digit',minute:'2-digit'}).format(dateValue)+' MYT':'Start not recorded';dateBlock.append(day,clock);
    const details=document.createElement('div');details.className='journal-details';
    const length=document.createElement('strong');length.textContent=duration(record.duration_seconds);
    const source=document.createElement('span');source.className='journal-source';source.textContent=record.source==='polar'?'Polar':'Manual';
    const meta=document.createElement('span');meta.className='journal-meta';meta.textContent=`${record.exercise_intensity?record.exercise_intensity+' effort':'Effort not recorded'} · ${record.average_heart_rate_bpm==null?'Average HR not recorded':record.average_heart_rate_bpm+' bpm average'}`;
    details.append(length,source,statusBadge(record),meta);return [dateBlock,details];
  }
  function statusBadge(record) {
    const badge = document.createElement('span');
    badge.className = `pill ${record.review_status === 'pending' ? 'pill--draft' : 'pill--muted'}`;
    badge.textContent = { pending: 'Needs review', confirmed: 'Confirmed', rejected: 'Rejected' }[record.review_status] ?? record.review_status;
    return badge;
  }
  const fieldMap = { duration_seconds: 'duration', average_heart_rate_bpm: 'average_heart_rate' };
  const time = value => value ? new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Kuala_Lumpur', dateStyle: 'medium', timeStyle: 'medium' }).format(new Date(value)) + ' (Malaysia time)' : 'Not supplied';
  const radio = name => $(`input[name="${name}"]:checked`)?.value ?? null;
  const selectRadio = (name, value) => all(`input[name="${name}"]`).forEach(input => { input.checked = value !== null && input.value === String(value); });
  const storageKey = kind => `stride-create:${owner}:${kind}`;
  function message(kind, text, error = false) {
    const node = $(`#${kind}-message`);
    node.textContent = text;
    node.hidden = !text;
    node.className = `alert ${error ? 'alert--error' : 'alert--success'}`;
  }
  function clearErrors(kind) {
    sections[kind].form.querySelectorAll('.has-error').forEach(node => node.classList.remove('has-error'));
    sections[kind].form.querySelectorAll('.field-error').forEach(node => { node.textContent = ''; });
    sections[kind].form.querySelectorAll('[aria-invalid]').forEach(node => node.removeAttribute('aria-invalid'));
  }
  function fieldError(kind, key, text) {
    const field = sections[kind].form.querySelector(`[data-field="${fieldMap[key] || key}"]`);
    if (!field) return;
    field.classList.add('has-error');
    field.querySelector('.field-error').textContent = text;
    field.querySelectorAll('input').forEach(input => input.setAttribute('aria-invalid', 'true'));
  }
  function persistPending(kind) {
    const pending = sections[kind].pending;
    // Only an unresolved create body/UUID is kept, scoped to this account and tab.
    // Never persist passwords, CSRF or observation tokens.
    if (pending) sessionStorage.setItem(storageKey(kind), JSON.stringify(pending));
    else sessionStorage.removeItem(storageKey(kind));
  }
  function render(kind) {
    const s = sections[kind];
    const r = s.record;
    $(`#${kind}-state`).textContent = r ? `${kind === 'workout' ? 'Run' : 'Check-in'} ${r.id} · ${r.review_status === 'pending' ? 'Needs review' : r.review_status || r.assessment_status}${s.dirty ? ' · unsaved edits' : ''}` : `New unsaved ${kind === 'workout' ? 'run' : 'conditions'}`;
    const locked = s.busy || !!s.pending;
    s.form.querySelectorAll('input, select, button').forEach(el => { el.disabled = locked; });
    s.form.querySelectorAll('[data-unavailable]').forEach(el => { el.disabled = true; });
    $(`#${kind}-save`).disabled = !!s.busy || !!s.latest;
    $(`#${kind}-save`).textContent = s.pending ? 'Retry original create' : kind === 'workout' ? 'Save run' : r?.assessment_status === 'recorded' ? 'Save correction' : 'Save conditions';
    s.form.setAttribute('aria-busy', String(!!s.busy));
    if (kind === 'workout') {
      $('#workout-source-title').textContent = r?.source === 'polar' ? 'Polar import' : r ? 'Saved manual run' : 'New manual run';
      $('#workout-source-description').textContent = r?.source === 'polar'
        ? `Imported from Polar${r.sport_type ? ' · ' + r.sport_type : ''}. Current values are shown below; original imported measurements are retained. Review and confirmation are separate from importing.`
        : 'Enter a manual run or load an imported run from your saved records. Missing measurements can stay blank.';
      $('#workout-confirm').disabled = locked || !!s.latest || !r || r.review_status !== 'pending' || s.dirty;
      const canConfirm = !$('#workout-confirm').disabled;
      const useRun = $('#workout-use');
      useRun.hidden = locked || !!s.latest || s.dirty || r?.review_status !== 'confirmed' || !window.strideRunReference.isRunning(r);
      if(simpleFlow() && recommendationIntent && r?.id===recommendationIntent) useRun.hidden=true;
      if(simpleFlow()) {
        $('#workout-confirm').hidden=!r || r.review_status!=='pending' || s.dirty || !!s.pending;
        $('#workout-save').hidden=!!r && !s.dirty && !s.pending && !s.latest;
      }
      $('#manual-run-classification').hidden = !window.strideRunReference.unclassified(r);
      $('#classify-manual-run').disabled = locked || !!s.latest || s.dirty;
      if (r?.source === 'manual' && !window.strideRunReference.unclassified(r) && !window.strideRunReference.isRunning(r)) {
        $('#workout-source-description').textContent = `Saved activity type: ${r.sport_type}. Recommendations require a running entry. Review the saved activity accurately.`;
      }
      $('#workout-save').classList.toggle('button--primary', !canConfirm && useRun.hidden);
      $('#workout-save').classList.toggle('button--secondary', canConfirm || !useRun.hidden);
      $('#workout-confirm').classList.toggle('button--primary', canConfirm);
      $('#workout-confirm').classList.toggle('button--secondary', !canConfirm);
      $('#workout-next-help').textContent = s.busy ? 'Saving your changes…' : s.pending ? 'Retry the original save to check whether it completed. Your entries are kept.' : s.latest ? 'Compare the newer saved version with your edits above before saving.' : s.dirty || !r ? 'Save your entries first. You can save incomplete details as a draft. A check-in is not required.' : r.review_status === 'confirmed' ? 'This run is confirmed. You can return to history or edit its details.' : 'Review the saved details, then choose Confirm saved run. Conditions may be incomplete.';
      $('#run-context').textContent = `${r ? 'Run ' + r.id : 'New manual run'} · Start: ${$('#started-at').value.replace('T', ' ') || 'not entered'} (Malaysia time) · Duration: ${$('#duration').value || 'not entered'} minutes.`;
    } else {
      const recorded = r?.assessment_status === 'recorded';
      $('#correction-field').hidden = !recorded;
      $('#condition-prepare').disabled = locked || !!s.latest || !r || recorded || (s.dirty && !s.context);
      $('#condition-record').disabled = locked || !!s.latest || !s.context || recorded;
      $('#condition-cancel').hidden = !s.context;
      $('#condition-save').disabled ||= !!s.context;
      $('#condition-next-help').textContent = recorded ? 'This check-in is recorded. Correct the original observation or start a new observation for how you feel now.' : s.context ? 'Review the time above and choose stress again (or skip), then Record conditions. Cancel recording to edit sleep.' : !r || s.dirty ? 'Save your draft first, then review its assessment time. Recording is unavailable until that time is prepared.' : 'Choose Review assessment time, then select stress again or skip before recording.';
      ['save','prepare','record'].forEach(action => {
        const primary = s.context ? action === 'record' : r && !s.dirty && !recorded ? action === 'prepare' : action === 'save';
        $(`#condition-${action}`).classList.toggle('button--primary', primary);
        $(`#condition-${action}`).classList.toggle('button--secondary', !primary);
      });
      // During finalisation only stress may change; PATCH would invalidate the token.
      $('#sleep-hours').disabled ||= !!s.context;
      $('#condition-select').disabled ||= !!s.context;
      $('#condition-load').disabled ||= !!s.context;
      $('#stress-question').textContent = recorded ? 'Correction: how stressed had you felt during the original displayed period?' : 'Overall, how stressed have you felt today so far?';
      $('#stress-assessment-time').textContent = s.context ? `Assessment as of ${time(s.context.stress_observed_at)}` : recorded ? `Original assessment time: ${time(r.stress_observed_at)}. Recorded: ${time(r.finalized_at)}.` : 'Assessment time will appear when you prepare to record.';
      $('#stress-period-note').textContent = recorded ? 'Corrections apply to the original day and time shown above. For a new stress rating, choose New observation. If this check-in only recorded sleep, start a new observation to add stress.' : s.context ? 'Rate your stress up to the time shown above. Select your answer again or choose Not sure / skip for now. To use a later time, refresh and select again. To edit sleep, cancel recording first.' : 'Save or resume a draft, then choose Prepare to record to review the assessment time.';
    }
  }
  function fill(kind, record) {
    const s = sections[kind];
    s.record = record; s.dirty = false; s.latest = null; s.context = null; s.confirmedStress = false;
    $(`#${kind}-select`).value = record?.id ?? '';
    clearErrors(kind);
    $(`#${kind}-conflict`).hidden = true;
    if (kind === 'workout') {
      // datetime-local supports milliseconds, whereas the API returns microseconds.
      // Preserve the exact original timestamp when the displayed control is unchanged.
      $('#started-at').value = record?.started_at?.slice(0, 19) || '';
      s.originalStartText = $('#started-at').value;
      s.originalStartValue = record?.started_at ?? null;
      $('#duration').value = record?.duration_seconds == null ? '' : record.duration_seconds / 60;
      s.originalDurationText = $('#duration').value;
      s.originalDurationValue = record?.duration_seconds ?? null;
      $('#average-heart-rate').value = record?.average_heart_rate_bpm ?? '';
      selectRadio('exercise_intensity', record?.exercise_intensity ?? null);
      $('#session-completed').checked = false;
    } else {
      $('#sleep-hours').value = record?.sleep_hours ?? '';
      selectRadio('stress_level', record?.stress_level ?? null);
      $('#condition-correction').checked = false;
    }
    render(kind);
  }
  function reset(kind) {
    const s = sections[kind];
    if (s.busy || s.pending) return false;
    if ((s.dirty || s.context) && !window.confirm('Discard unsaved changes in this section and start a new record?')) return false;
    fill(kind, null); message(kind, '');
    return true;
  }
  function numeric(kind, selector, field, multiplier = 1, max = 99999.999) {
    const input = $(selector);
    if (input.validity.badInput) throw { field, message: 'Enter a valid number, or leave blank.' };
    if (!input.value.trim()) return null;
    const value = Number(input.value) * multiplier;
    if (!Number.isFinite(value) || value < 0 || value > max || Math.abs(value * 1000 - Math.round(value * 1000)) > 0.0001) throw { field, message: multiplier === 60 ? 'Enter non-negative minutes convertible to seconds with at most three decimal places, or leave blank.' : 'Enter a non-negative number with up to three decimal places, or leave blank.' };
    return Math.round(value * 1000) / 1000;
  }
  function values(kind) {
    if (kind === 'condition') return { sleep_hours: numeric(kind, '#sleep-hours', 'sleep_hours'), stress_level: radio('stress_level') === null ? null : Number(radio('stress_level')) };
    const intensity = radio('exercise_intensity');
    let start = $('#started-at').value || null;
    const originalStart = sections.workout.record && $('#started-at').value === sections.workout.originalStartText;
    if (start) {
      if (start.length === 16) start += ':00';
      if (start.includes('.')) start = start.split('.')[0] + '.' + start.split('.')[1].padEnd(6, '0');
      start += '+08:00';
    }
    if (originalStart) start = sections.workout.originalStartValue;
    if (intensity && !start) throw { field: 'started_at', message: 'Enter the selected run’s start time before rating intensity, or leave intensity unanswered.' };
    if (intensity && !$('#session-completed').checked) throw { field: 'session_completed', message: 'Review the intensity rating and confirm the run has finished, or leave intensity unanswered.' };
    const s = sections.workout;
    const duration = s.record && $('#duration').value === s.originalDurationText ? s.originalDurationValue : numeric(kind, '#duration', 'duration_seconds', 60, 999999999.999);
    // Existing entries keep their saved type. Pending creates retry their original body.
    return { ...(!s.record ? { sport_type: 'running' } : {}), started_at: start, duration_seconds: duration, average_heart_rate_bpm: numeric(kind, '#average-heart-rate', 'average_heart_rate_bpm'), exercise_intensity: intensity, ...(intensity ? { session_completed: true } : {}) };
  }
  async function call(path, method = 'GET', body) {
    const response = await api.request(path, { method, ...(body === undefined ? {} : { body: JSON.stringify(body) }) });
    if (!response.ok) throw { ...response.result.error, status: response.status };
    if (!response.result.data) throw new Error('Uncertain response');
    return response.result.data;
  }
  async function showConflict(kind) {
    const s = sections[kind];
    s.context = null; s.confirmedStress = false;
    const latest = (await call(`${s.path}/${s.record.id}`)).record;
    s.latest = latest;
    const box = $(`#${kind}-conflict`);
    box.hidden = false;
    // Show server data beside the unchanged editor; choosing a baseline never writes.
    box.querySelector('pre').textContent = kind === 'workout' ? `Saved revision ${latest.revision} · ${latest.review_status}\nStart: ${time(latest.started_at)}\nDuration: ${latest.duration_seconds ?? 'missing'} seconds\nAverage HR: ${latest.average_heart_rate_bpm ?? 'missing'}\nIntensity: ${latest.exercise_intensity ?? 'missing'}` : `Saved revision ${latest.revision} · ${latest.assessment_status}\nSleep: ${latest.sleep_hours ?? 'missing'}\nStress: ${latest.stress_level ?? 'missing'}\nOriginal cutoff: ${time(latest.stress_observed_at)}`;
  }
  async function handleError(kind, error) {
    const s = sections[kind];
    if (error.field) fieldError(kind, error.field, error.message);
    Object.entries(error.fields || {}).forEach(([key, value]) => fieldError(kind, key, value));
    let text = error.message || 'Connection interrupted. Your entries are preserved. Retry an unresolved create with the original request; reload an existing record before retrying an uncertain edit.';
    if (error.fields?.body) text = error.fields.body;
    if (error.status === 403) {
      await api.prepareCsrf();
      text = 'Your session changed. Please try again. Your entries are still here.';
    }
    if (error.status === 401) {
      s.context = null; s.confirmedStress = false;
      api.requestSignIn();
      text = 'Your session ended. Log in with the same account to continue. Entries are still on this page; unresolved create requests are retained for this account.';
    }
    if (s.record && (error.code === 'revision_conflict' || error.code === 'invalid_transition' || (!error.status && !error.field) || error.status >= 500)) {
      await showConflict(kind);
      text = 'Review the latest saved version before continuing. Your entered values are preserved below; compare them with the saved version. Nothing will be overwritten automatically.';
    }
    if (error.code === 'observation_context_expired') {
      s.context = null; s.confirmedStress = false;
      s.context = await call(`${s.path}/${s.record.id}/observation-context`);
      s.confirmedStress = false;
      text = 'The assessment time expired. Review the updated time, then select your stress rating again or skip. Your other entries are unchanged.';
    }
    message(kind, text, true);
    s.form.querySelector('.has-error input')?.focus();
  }
  async function run(kind, operation) {
    const s = sections[kind];
    if (!owner || s.busy) return;
    const current = generation;
    s.busy = true; clearErrors(kind); message(kind, 'Working…'); render(kind);
    try { await operation(current); }
    catch (error) {
      if (current === generation) {
        try { await handleError(kind, error); }
        catch { message(kind, 'Could not refresh the saved record or cutoff. Your entries remain; retry loading when the connection returns.', true); }
      }
    } finally { if (current === generation) { s.busy = false; render(kind); s.form.querySelector('.has-error input')?.focus(); } }
  }
  function save(kind) {
    run(kind, async current => {
      const s = sections[kind];
      if (s.latest || s.context) return;
      let body;
      if (s.pending) body = s.pending;
      else {
        body = values(kind);
        if (s.record) {
          body.expected_revision = s.record.revision;
          if (kind === 'condition' && s.record.assessment_status === 'recorded') {
            if (!$('#condition-correction').checked) throw { field: 'correction', message: 'Confirm that this corrects the original observation, or create a new observation.' };
            body.correction = true;
          }
        } else {
          body.client_request_id = crypto.randomUUID();
          s.pending = body;
          // If persistence fails, do not issue a create we cannot recover after reload.
          try { persistPending(kind); } catch { s.pending = null; throw new Error('Retry storage unavailable'); }
        }
      }
      let data;
      try { data = await call(s.record ? `${s.path}/${s.record.id}` : s.path, s.record ? 'PATCH' : 'POST', body); }
      catch (error) {
        // A definite validation rejection creates nothing; allow edits/new UUID next time.
        if (s.pending && [400, 404, 413, 415, 422].includes(error.status)) { s.pending = null; persistPending(kind); }
        throw error;
      }
      if (current !== generation) return;
      s.pending = null; persistPending(kind);
      fill(kind, data.record); if(kind === 'workout') {
        if(recommendationIntent==='new')recommendationIntent=data.record.id;
        window.dispatchEvent(new Event('stride-workout-changed'));
        if(simpleFlow() && recommendationIntent===data.record.id)window.dispatchEvent(new CustomEvent('stride-reference-review',{detail:data.record}));
      }
      message(kind, data.replayed ? 'Original create recovered. The latest saved record is shown; review it before editing.' : kind === 'workout' ? 'Run saved as pending. Confirm it separately when reviewed.' : data.record.assessment_status === 'recorded' ? 'Correction saved. Original observation timing was preserved.' : 'Conditions saved as a draft. Prepare to record when ready.');
      await refreshLists();
    });
  }
  function load(kind, id, forRecommendation=false) {
    const s = sections[kind];
    if (!id) { message(kind,'Choose a saved record first.',true); return; }
    if (s.pending || s.busy) { if (location.hash !== '#recommendation') location.hash = kind === 'workout' ? 'workout-form' : 'check-in'; message(kind,'Finish or retry the current save before opening another record.',true); return; }
    if ((s.dirty || s.context) && !window.confirm('Replace unsaved changes in this section with the selected saved record?')) return;
    if (location.hash !== '#recommendation') location.hash = kind === 'workout' ? 'workout-form' : 'check-in';
    return run(kind, async current => {
      const data = await call(`${s.path}/${encodeURIComponent(id)}`);
      if (current !== generation) return;
      fill(kind, data.record); message(kind, 'Saved record loaded. The other section has not changed.');
      if(kind==='workout' && simpleFlow()) {
        editor();
        recommendationIntent=forRecommendation?data.record.id:null;
        if(forRecommendation)window.dispatchEvent(new CustomEvent('stride-reference-review',{detail:data.record}));
      }
      if (location.hash !== '#recommendation') location.hash = kind === 'workout' ? 'workout-form' : 'check-in';
    });
  }
  function confirmWorkout() {
    run('workout', async current => {
      const s = sections.workout;
      if (!s.record || s.dirty) throw { message: 'Save run edits before confirming the saved version.' };
      const data = await call(`${s.path}/${s.record.id}/confirm`, 'POST', { expected_revision: s.record.revision });
      if (current !== generation) return;
      fill('workout', data.record); window.dispatchEvent(new Event('stride-workout-changed')); message('workout', 'Run confirmed. Your check-in is unchanged.');
      if(simpleFlow() && recommendationIntent===data.record.id) {
        recommendationIntent=null;editor(false);
        window.dispatchEvent(new CustomEvent('stride-use-run',{detail:data.record}));
      }
      await refreshLists();
    });
  }
  function prepare() {
    run('condition', async current => {
      const s = sections.condition;
      if (!s.record || (s.dirty && !s.context)) throw { message: 'Save the condition draft before preparing to record.' };
      const context = await call(`${s.path}/${s.record.id}/observation-context`);
      if (current !== generation) return;
      s.context = context; s.confirmedStress = false;
      message('condition', 'Review the assessment time, select your stress rating again or skip, then choose Record conditions.');
    });
  }
  function finalize() {
    run('condition', async current => {
      const s = sections.condition;
      if (!s.context || !s.confirmedStress) throw { field: 'stress_level', message: 'Select a stress number again for the displayed cutoff, or explicitly use Not sure / skip for now.' };
      const data = await call(`${s.path}/${s.record.id}/finalize`, 'POST', { expected_revision: s.record.revision, stress_level: radio('stress_level') === null ? null : Number(radio('stress_level')), observation_token: s.context.observation_token });
      if (current !== generation) return;
      fill('condition', data.record); message('condition', 'Conditions recorded for the accepted period. Use New observation for a later assessment.');
      await refreshLists();
    });
  }
  async function refreshLists() {
    if (!owner) return;
    const current = generation;
    const listTicket = ++listGeneration;
    $('#list-message').textContent = 'Loading saved records…';
    const results = await Promise.allSettled(Object.entries(sections).map(async ([kind, s]) => {
      const filtering = kind === 'workout' && $('#run-review-filter').checked;
      const data = await call(`${s.path}?page=${s.page}&limit=20${filtering ? '&review_status=pending' : ''}`);
      if (current !== generation || listTicket !== listGeneration) return;
      const select = $(`#${kind}-select`);
      const selected = select.value || s.record?.id || '';
      select.replaceChildren(new Option(kind === 'workout' ? 'Choose a run' : 'Choose a saved check-in', ''));
      if (kind === 'workout') {
        for (const group of window.strideWorkoutGroups(data.items)) {
          if (!group.items.length) continue;
          const options = document.createElement('optgroup'); options.label = group.label;
          group.items.forEach(record => options.append(new Option(`${record.id} · ${record.source === 'polar' ? 'Polar' : 'Manual'} · ${time(record.started_at)} · ${record.review_status}`,record.id)));
          select.append(options);
        }
      } else data.items.forEach(record => select.add(new Option(`${record.id} · entry ${time(record.recorded_at)} · ${record.assessment_status}`, record.id)));
      if ([...select.options].some(option => option.value === selected)) select.value = selected;
      $(`#${kind}-page`).textContent = `Page ${data.page} · ${data.total} saved`;
      $(`#${kind}-prev`).disabled = data.page <= 1;
      $(`#${kind}-next`).disabled = data.page * data.limit >= data.total;
      if (kind === 'workout') {
        const list = $('#workout-list'); list.replaceChildren();
        if (!data.items.length) list.textContent = filtering && !data.total ? 'No runs need review.' : data.total ? 'No runs on this page.' : 'No saved runs yet. Polar runs appear after the first import. You can also add a run manually.';
        for (const group of window.strideWorkoutGroups(data.items)) {
          if (!group.items.length) continue;
          const section = document.createElement('section');
          const heading = document.createElement('h3'); heading.textContent = group.label; section.append(heading);
          if (!group.items.length) { const empty = document.createElement('p'); empty.textContent = 'No runs in this group on this page.'; section.append(empty); }
          list.append(section);
          group.items.forEach(record => {
          const article = document.createElement('article');
          article.className='journal-entry';
          const button = document.createElement('button'); button.type = 'button'; button.className = 'button button--secondary'; button.textContent = `Review run ${record.id}`;
          button.addEventListener('click', () => { load('workout', record.id); });
          article.append(...journalEntry(record), button); section.append(article);
        });
        }
      }
      if (kind === 'workout') {
        const recent = s.page === 1 && !filtering ? data : await call('/api/workouts?page=1&limit=20');
        if (current !== generation || listTicket !== listGeneration) return;
        const container = $('#recent-workouts'); container.replaceChildren();
        const primary = $('#dashboard-primary');
        const latest = recent.items[0];
        const needsReview = latest?.review_status === 'pending';
        primary.textContent = !latest ? 'Add a run' : needsReview ? 'Review your latest run' : 'Get recommendation';
        primary.href = '#recommendation';
        primary.onclick = needsReview ? event => { event.preventDefault(); load('workout', latest.id); } : null;
        if (!latest) container.textContent = 'No saved runs yet. Import from Polar or add a run manually in Get Recommendation.';
        recent.items.slice(0,3).forEach(record => {
          const article = document.createElement('article'), text = document.createElement('p'), button = document.createElement('button');
          text.textContent = `${time(record.started_at)} · ${record.source === 'polar' ? 'Polar' : 'Manual'} · ${duration(record.duration_seconds)} `;
          text.append(statusBadge(record));
          button.type = 'button'; button.className = 'button button--secondary'; button.textContent = `Review run ${record.id}`;
          button.addEventListener('click', () => load('workout',record.id)); article.append(text,button); container.append(article);
        });
      }
    }));
    if (current === generation && listTicket === listGeneration) {
      const failed = results.some(r => r.status === 'rejected');
      $('#list-message').textContent = failed ? 'Some records could not be loaded. Your entries are unchanged. Select Refresh saved records to try again.' : 'Your saved records are up to date.';
      if (failed) $('#recent-workouts').textContent = 'Could not refresh recent runs. Open Run history and select Refresh saved records to try again.';
    }
  }
  function setOwner(user) {
    if (owner === (user?.id ?? null)) return;
    generation++; owner = user?.id ?? null; recommendationIntent=null;
    Object.entries(sections).forEach(([kind, s]) => {
      Object.assign(s, { record: null, busy: false, pending: null, latest: null, page: 1, context: null, dirty: false });
      fill(kind, null); message(kind, '');
      $(`#${kind}-select`).replaceChildren(new Option('Choose a saved record', ''));
      if (owner) {
        try { s.pending = JSON.parse(sessionStorage.getItem(storageKey(kind)) || 'null'); } catch { s.pending = null; }
        if (s.pending) {
          // Restore exactly the submitted body for visible review; retry identity is unchanged.
          const p = s.pending;
          fill(kind, kind === 'workout' ? { ...p, id: 'unresolved', revision: 0, review_status: 'pending' } : { ...p, id: 'unresolved', revision: 0, assessment_status: 'draft' });
          s.record = null;
          message(kind, 'An earlier create has an unresolved outcome. Retry original create to recover it before starting another record.', true);
        }
      }
      render(kind);
    });
    $('#workout-list').replaceChildren();
    $('#recent-workouts').replaceChildren();
    $('#run-review-filter').checked = false;
    const primary = $('#dashboard-primary');
    primary.onclick = null;
    primary.href = '#recommendation';
    primary.textContent = 'Get recommendation';
    $('#list-message').textContent = '';
    if (owner) refreshLists();
  }
  Object.entries(sections).forEach(([kind, s]) => {
    s.form.addEventListener('submit', event => { event.preventDefault(); save(kind); });
    s.form.addEventListener('input', event => {
      if (event.target.tagName !== 'INPUT') return;
      s.dirty = true;
      if(kind==='workout')window.dispatchEvent(new CustomEvent('stride-workout-edit',{detail:{id:s.record?.id}}));
      if (kind === 'workout' && ['started-at', 'duration'].includes(event.target.id)) $('#session-completed').checked = false;
      render(kind);
    });
    $(`#${kind}-new`).addEventListener('click', () => reset(kind));
    $(`#${kind}-load`).addEventListener('click', () => load(kind, $(`#${kind}-select`).value));
    $(`[data-conflict="${kind}"]`).addEventListener('click', () => { const latest = s.latest; if (latest) { fill(kind, latest); message(kind, 'Latest saved version loaded.'); } });
    $(`[data-reconcile="${kind}"]`).addEventListener('click', () => {
      if (!s.latest) return;
      s.record = s.latest; s.latest = null; s.dirty = true; s.context = null;
      if (kind === 'workout') $('#session-completed').checked = false;
      else $('#condition-correction').checked = false;
      $(`#${kind}-conflict`).hidden = true;
      message(kind, 'Your edits remain. Review them against the latest saved revision, then Save deliberately. Nothing has been overwritten.'); render(kind);
    });
    ['prev', 'next'].forEach(direction => $(`#${kind}-${direction}`).addEventListener('click', () => { s.page += direction === 'next' ? 1 : -1; refreshLists(); }));
  });
  all('input[name="stress_level"]').forEach(input => input.addEventListener('click', () => {
    if (sections.condition.context) sections.condition.confirmedStress = true;
    sections.condition.dirty = true;
    render('condition');
  }));
  all('[data-clear-choice]').forEach(button => button.addEventListener('click', () => {
    const name = button.dataset.clearChoice;
    const kind = name === 'stress_level' ? 'condition' : 'workout';
    selectRadio(name, null); sections[kind].dirty = true;
    if (kind === 'condition' && sections.condition.context) sections.condition.confirmedStress = true;
    clearErrors(kind); render(kind);
  }));
  $('#workout-confirm').addEventListener('click', confirmWorkout);
  $('#classify-manual-run').addEventListener('click', () => {
    const s = sections.workout;
    if (!window.strideRunReference.unclassified(s.record) || s.busy || s.pending || s.latest || s.dirty) return;
    if (!window.confirm('Confirm this specific entry was a run? Its old intensity rating will be cleared. Review and confirm the run again after saving your rating.')) return;
    run('workout', async current => {
      const data = await call(`${s.path}/${s.record.id}`, 'PATCH', {
        expected_revision: s.record.revision,
        sport_type: 'running'
      });
      if (current !== generation) return;
      fill('workout', data.record);
      window.dispatchEvent(new Event('stride-workout-changed'));
      message('workout', 'Entry saved as a run. Review its effort, save your rating, then confirm the run again.');
      await refreshLists();
    });
  });
  $('#condition-prepare').addEventListener('click', prepare);
  $('#condition-record').addEventListener('click', finalize);
  $('#condition-cancel').addEventListener('click', () => {
    sections.condition.context = null; sections.condition.confirmedStress = false;
    clearErrors('condition');
    message('condition', 'Recording cancelled. Your values and saved draft remain. Save any edits, then prepare a fresh cutoff when ready.');
    render('condition');
  });
  $('#refresh-records').addEventListener('click', refreshLists);
  $('#run-review-filter').addEventListener('change', () => {
    sections.workout.page = 1;
    refreshLists();
  });
  $('#workout-use').addEventListener('click', () => {
    if ($('#workout-use').hidden) return;
    window.dispatchEvent(new CustomEvent('stride-use-run', { detail: sections.workout.record }));
  });
  window.addEventListener('stride-polar-imported', event => {
    if (owner === event.detail.owner) refreshLists(); // Lists only: never replace either form or choose a run.
  });
  $('#start-manual').addEventListener('click', () => {
    if (reset('workout')) {
      if(simpleFlow()) { recommendationIntent='new';editor();window.dispatchEvent(new Event('stride-reference-new'));$('#started-at').focus(); }
      else location.hash = 'workout-form';
    }
    else if (sections.workout.pending || sections.workout.busy) { location.hash = 'workout-form'; message('workout','Finish or retry the current save before adding another run.',true); }
  });
  window.addEventListener('stride-user', event => setOwner(event.detail));
  window.addEventListener('beforeunload', event => {
    if (owner && Object.values(sections).some(s => s.dirty || s.context)) { event.preventDefault(); event.returnValue = ''; }
  });
  setOwner(api.getUser());
  // Connecting leaves this document; never abandon edits, in-flight saves or a recording cutoff.
  window.strideRecords = {
    openManualEntry: () => {
      // Reopen the existing entry without resetting unsaved values or pending requests.
      const s=sections.workout;
      if (!s.record && !s.pending && !s.busy) recommendationIntent='new';
      location.hash='recommendation'; editor();
      setTimeout(()=>$('#started-at').focus(),0);
    },
    hasUnsavedChanges: () => Object.values(sections).some(s => s.dirty || s.context || s.pending || s.busy),
    currentWorkout: () => sections.workout.record,
    continueWithWorkout: id => {if(sections.workout.record?.id===id)recommendationIntent=id;},
    reviewForRecommendation: id => load('workout',id,true),
    cancelRecommendationIntent: () => {recommendationIntent=null;},
    workoutEditing: id => sections.workout.record?.id === id && !!(sections.workout.dirty || sections.workout.pending)
  };
})();

