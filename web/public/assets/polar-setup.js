'use strict';
// No credentials, callback parameters or provider payloads stored or logged here.
const statusText = document.getElementById('status');
const resultText = document.getElementById('result');
const consent = document.getElementById('consent');
let current = null;
let busy = false;
async function fetchJson(path, options) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 45000);
  try {
    const response = await fetch(path, {...options, signal: controller.signal});
    const payload = await response.json();
    return {response, payload};
  } catch (error) {
    if (controller.signal.aborted) throw new Error('The server took too long to respond. Refresh status and try again.');
    throw new Error('Could not reach the application. Check that the local server is running, then refresh status.');
  } finally { clearTimeout(timer); }
}
function controls() {
  document.getElementById('connect').disabled = busy || !current?.available || !consent.checked;
  document.getElementById('import').disabled = busy || current?.state !== 'connected';
  document.getElementById('disconnect').disabled = busy || !['connected', 'reauthorize'].includes(current?.state);
  document.getElementById('refresh').disabled = busy;
}
async function request(path, body) {
  const options = {credentials: 'same-origin', cache: 'no-store'};
  if (body !== undefined) {
    const {response: csrfResponse, payload: csrf} = await fetchJson('/api/auth/csrf', options);
    if (!csrfResponse.ok || !csrf.data?.csrf_token) throw new Error('Sign in and try again.');
    options.method = 'POST';
    options.headers = {'Content-Type': 'application/json', 'X-CSRF-Token': csrf.data.csrf_token};
    options.body = JSON.stringify(body);
  }
  const {response, payload} = await fetchJson(path, options);
  if (!response.ok) throw new Error(response.status === 401 ? 'Sign in to Stride Guide first, then return here.' : payload.error?.message || 'Request failed. Try again later.');
  return payload.data;
}
async function refresh() {
  current = null;
  controls();
  try {
    current = await request('/api/polar/status');
    statusText.textContent = current.available ? `Polar: ${current.state.replaceAll('_', ' ')}.` : 'Polar setup is not ready yet. Complete the local configuration first.';
  } catch (error) { statusText.textContent = error.message; }
  controls();
}
async function action(kind) {
  busy = true; controls(); resultText.textContent = '';
  try {
    const data = await request(`/api/polar/${kind}`, kind === 'connect' ? {consent: consent.checked} : {});
    if (kind === 'connect') {
      const url = new URL(data.authorization_url);
      if (url.origin !== 'https://flow.polar.com' || url.pathname !== '/oauth2/authorization') throw new Error('Unexpected authorization destination.');
      window.location.assign(url.href); return;
    }
    resultText.textContent = kind === 'import' ? `Imported runs: ${data.imported}. Already saved runs: ${data.duplicates}. Other or unrecognized activities skipped: ${data.skipped_not_running ?? 0}. Invalid records skipped: ${data.skipped_invalid}. New runs with missing measurements: ${data.imported_with_missing_measurements}. Review your workouts in Stride Guide.` : 'Disconnected locally. Saved workouts remain available.';
    await refresh();
  } catch (error) { resultText.textContent = error.message; }
  finally { busy = false; controls(); }
}
consent.addEventListener('change', controls);
for (const kind of ['connect', 'import', 'disconnect']) document.getElementById(kind).addEventListener('click', () => action(kind));
document.getElementById('refresh').addEventListener('click', refresh);
refresh();
