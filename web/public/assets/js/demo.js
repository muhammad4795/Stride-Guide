(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const actions = {
    Increase_duration: ['Increase', 'Increase duration; keep intensity unchanged relative to the selected run.'],
    Maintain_both: ['Maintain', 'Keep duration and intensity unchanged relative to the selected run.'],
    Reduce_duration: ['Reduce', 'Reduce duration; keep intensity unchanged relative to the selected run.'],
    Reduce_intensity: ['Reduce', 'Reduce intensity; keep duration unchanged relative to the selected run.'],
    Reduce_both: ['Reduce', 'Reduce both duration and intensity relative to the selected run.']
  };
  const messages = {
    invalid_input: 'Complete or correct the required inputs to run this demonstration. This fictional sample is intentionally incomplete; choose a complete sample to continue.',
    policy_withheld: 'No recommendation available. Your inputs fall outside the cases covered by the current experimental rules, so we can’t suggest a duration or intensity adjustment. This does not mean you should maintain your training or that exercising is safe or unsafe.',
    policy_disagreement: 'No recommendation is available because the model and experimental policy disagree.'
  };
  let samples = [], token, sequence = 0;
  function clearResult() { $('demo-result').hidden = true; $('result-title').textContent = ''; $('result-action').textContent = ''; $('result-reference').textContent = ''; }
  async function json(path, options = {}) {
    const response = await fetch(path, { credentials: 'same-origin', cache: 'no-store', ...options });
    const value = await response.json();
    if (!response.ok) throw new Error(response.status === 403 ? 'Your session changed. Reload samples and try again. No result was retained.' : 'The experimental model service is unavailable. No recommendation was produced.');
    return value.data;
  }
  function selection() {
    sequence++; clearResult();
    const s = samples.find(s => s.id === $('sample').value);
    $('run-demo').disabled = !s; $('sample-values').hidden = !s; $('sample-values').replaceChildren();
    $('demo-status').textContent = s ? 'Fictional sample ready. Run the simulation to see its guarded result.' : 'Choose a fictional sample.';
    if (!s) return;
    for (const [label, value] of [['Sleep', `${s.hours_sleep} hours`], ['Stress', `${s.stress_level} / 10`], ['Run duration', `${s.duration_seconds / 60} minutes`], ['Whole-run intensity', s.intensity], ['Average run heart rate', s.avg_heart_rate === null ? 'Missing' : `${s.avg_heart_rate} bpm`]]) {
      const dt = document.createElement('dt'), dd = document.createElement('dd'); dt.textContent = label; dd.textContent = value; $('sample-values').append(dt, dd);
    }
  }
  async function initialise() {
    sequence++; clearResult(); $('sample').disabled = true; $('run-demo').disabled = true; $('reload-demo').hidden = true;
    try {
      token = (await json('/api/auth/csrf')).csrf_token;
      samples = (await json('/api/experimental-demo')).samples;
      $('sample').replaceChildren(new Option('Choose a sample', ''));
      samples.forEach(s => $('sample').add(new Option(s.name, s.id)));
      $('sample').disabled = false; selection();
    } catch { $('demo-status').textContent = 'Demo unavailable. Check that the local server and sample-demo mode are enabled.'; $('reload-demo').hidden = false; }
  }
  $('sample').addEventListener('change', selection);
  $('reload-demo').addEventListener('click', initialise);
  $('run-demo').addEventListener('click', async () => {
    const sample = samples.find(s => s.id === $('sample').value); if (!sample) return;
    const current = ++sequence; clearResult(); $('run-demo').disabled = true; $('demo-status').textContent = 'Running the saved experimental model…';
    const controller = new AbortController(); const timer = setTimeout(() => controller.abort(), 20000);
    try {
      const r = await json('/api/experimental-demo', { method: 'POST', signal: controller.signal, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify({ sample_id: sample.id }) });
      if (current !== sequence) return;
      if (r.sample_id !== sample.id || r.model_version !== 'five_input_adjustment_v2') throw new Error('Invalid model response. No recommendation was produced.');
      if (r.status === 'simulation_only' && actions[r.action]?.[0] === r.direction) {
        $('result-title').textContent = r.direction; $('result-action').textContent = actions[r.action][1];
        $('result-reference').textContent = `${sample.name} · fictional completed run · ${sample.duration_seconds / 60} minutes · ${sample.intensity} intensity`;
        $('demo-result').hidden = false; $('demo-status').textContent = 'Experimental result ready below—not personalised advice.';
      } else if (messages[r.status] && r.direction === null && r.action === null) {
        $('demo-status').textContent = messages[r.status];
      } else throw new Error('Invalid model response. No recommendation was produced.');
    } catch (error) {
      if (current !== sequence) return;
      clearResult(); $('demo-status').textContent = error.name === 'AbortError' ? 'The experimental model timed out. No recommendation was produced.' : error.message?.startsWith('Your session changed.') ? error.message : 'The experimental model service is unavailable. No recommendation was produced.';
      $('reload-demo').hidden = false;
    } finally { clearTimeout(timer); if (current === sequence) $('run-demo').disabled = false; }
  });
  initialise();
})();
