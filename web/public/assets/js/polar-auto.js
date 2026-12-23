(() => {
  'use strict';
  const message = document.getElementById('polar-auto-message');
  const interval = 5 * 60 * 1000;
  let owner = window.strideAuth.getUser()?.id ?? null;
  let generation = 0, nextAttempt = 0, retryAt = 0, busy = false, status = null, active = null, suspended = false;
  const changed = () => window.dispatchEvent(new CustomEvent('stride-polar-activity', {detail:{busy,retryAt,nextAttempt}}));
  const retryTime = header => {
    const seconds = Number(header);
    return header && Number.isFinite(seconds) ? Date.now() + Math.max(0, seconds) * 1000 : Date.parse(header || '') || Date.now() + 900000;
  };
  async function json(path, options = {}) {
    const controller = new AbortController(); active = controller;
    const timer = setTimeout(() => controller.abort(), 45000);
    try {
      const response = await fetch(path, {credentials:'same-origin',cache:'no-store',...options,signal:controller.signal});
      return {response,payload:await response.json()};
    } finally { clearTimeout(timer); if (active === controller) active = null; }
  }
  function errorMessage(response, payload) {
    const code = payload.error?.code;
    if (response.status === 401) return 'Your session ended. Sign in again to manage Polar.';
    if (response.status === 403) return 'Your session changed. Refresh status, then try again.';
    if (code === 'polar_reauthorize') return 'Polar access has expired. Reconnect Polar to resume imports.';
    if (code === 'polar_not_connected') return 'Polar is not connected. Refresh status before trying again.';
    if (code === 'polar_account_conflict') return 'This Polar account cannot be connected to this Stride Guide account. Existing connections are unchanged.';
    if (code === 'polar_connection_changed') return 'The connection changed during this request. Refresh status before trying again.';
    if (response.status === 429) return 'Polar needs more time before another import. Try again after the time shown below.';
    return 'Polar could not complete the request. Refresh status and try again later. Your form entries are unchanged.';
  }
  async function perform(kind) {
    if (!owner || busy) return null;
    const current = generation;
    if (kind !== 'import') window.stridePolarStatus?.invalidate();
    busy = true; changed();
    try {
      const csrf = await json('/api/auth/csrf');
      if (current !== generation) return null;
      if (!csrf.response.ok || !csrf.payload.data?.csrf_token) throw new Error('Your session could not be checked. Refresh status and try again.');
      const {response,payload} = await json(`/api/polar/${kind}`, {method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf.payload.data.csrf_token},body:kind === 'connect' ? '{"consent":true}' : '{}'});
      if (current !== generation) return null;
      if (response.status === 429) { retryAt = Math.max(retryAt,retryTime(response.headers.get('Retry-After'))); nextAttempt = Math.max(nextAttempt,retryAt); }
      if (!response.ok) {
        if ([401,403,409].includes(response.status)) suspended = true;
        throw new Error(errorMessage(response,payload));
      }
      if (!payload.data) throw new Error('Polar returned an incomplete response. Refresh status before trying again.');
      if (kind === 'disconnect') { status = {available:true,state:'disconnected'}; suspended = true; }
      return payload.data;
    } catch (error) {
      if (current !== generation) return null;
      if (error instanceof TypeError || error.name === 'AbortError') throw new Error('The connection was interrupted. Refresh status before trying again; your form entries are unchanged.');
      throw error;
    } finally { if (current === generation) { busy = false; changed(); } }
  }
  async function sync(manual = false) {
    if (!owner || busy || document.hidden || suspended || !status?.available || status.state !== 'connected') return;
    const providerWait = Date.parse(status.next_import_at || '') || 0;
    if (Date.now() < Math.max(retryAt,providerWait,manual ? 0 : nextAttempt)) return;
    const current = generation, requestedOwner = owner;
    nextAttempt = Date.now() + interval;
    retryAt = Date.now() + 60000;
    message.textContent = 'Checking Polar for new runs…';
    try {
      const data = await perform('import');
      if (current !== generation || !data) return;
      const keys = ['imported','duplicates','skipped_invalid','imported_with_missing_measurements','skipped_not_running'];
      if (!keys.every(key => Number.isInteger(data[key]) && data[key] >= 0)) throw new Error('Polar returned an incomplete summary. Refresh saved records to check your runs.');
      message.textContent = `${data.imported ? `${data.imported} new run(s) imported, ready for review.` : 'No new runs imported.'} ${data.duplicates} already saved. ${data.skipped_not_running} other or unrecognized activities excluded. ${data.skipped_invalid} invalid records skipped. ${data.imported_with_missing_measurements} new run(s) have missing measurements.`;
      window.dispatchEvent(new CustomEvent('stride-polar-imported', {detail:{owner:requestedOwner,imported:data.imported}}));
      window.stridePolarStatus?.refresh();
    } catch (error) {
      if (current !== generation) return;
      message.textContent = error.message && error.name !== 'AbortError' && error.message !== 'Failed to fetch' ? error.message : 'Import was interrupted. Refresh status before trying again. Repeat imports will not duplicate saved runs.';
      window.stridePolarStatus?.refresh();
    } finally { if (current === generation) changed(); }
  }
  window.stridePolar = {
    getState: () => ({busy,retryAt:Math.max(retryAt,Date.parse(status?.next_import_at || '') || 0),nextAttempt}),
    importNow: () => sync(true),
    connectionAction: kind => {
      if (!['connect','disconnect'].includes(kind)) throw new Error('Unsupported action');
      return perform(kind);
    }
  };
  window.addEventListener('stride-user', event => {
    owner = event.detail?.id ?? null; generation++; active?.abort(); active = null;
    nextAttempt = 0; retryAt = 0; busy = false; status = null; suspended = false;
    message.textContent = ''; changed();
  });
  window.addEventListener('stride-polar-status', event => {
    status = event.detail; suspended = false; changed();
    if (status?.state !== 'connected' && !busy) message.textContent = '';
    return sync();
  });
})();
