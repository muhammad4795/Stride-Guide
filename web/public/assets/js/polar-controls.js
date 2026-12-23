(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const service = window.stridePolar;
  let current = null, generation = 0, confirming = false, actionBusy = false;
  const formatTime = value => {
    const date = new Date(value);
    return value && !Number.isNaN(date.getTime()) ? new Intl.DateTimeFormat('en-GB', {timeZone:'Asia/Kuala_Lumpur',dateStyle:'medium',timeStyle:'short'}).format(date) + ' MYT' : '—';
  };
  function message(text, error = false) {
    $('polar-action-message').textContent = text;
    $('polar-action-message').hidden = !text;
    $('polar-action-message').className = `polar-message${error ? ' is-error' : ''}`;
  }
  function render() {
    const state = service.getState(), signedIn = !!window.strideAuth.getUser();
    const locked = state.busy || actionBusy || !signedIn;
    const connected = current?.available && current.state === 'connected';
    const canConnect = current?.available && ['not_connected','disconnected','reauthorize'].includes(current.state);
    const canDisconnect = current?.available && ['connected','reauthorize'].includes(current.state);
    $('polar-panel').setAttribute('aria-busy', String(state.busy || actionBusy));
    $('polar-consent-section').hidden = !canConnect;
    $('polar-consent').disabled = locked;
    $('polar-connect').hidden = !canConnect;
    $('polar-connect').textContent = current?.state === 'reauthorize' || current?.state === 'disconnected' ? 'Reconnect Polar' : 'Connect Polar';
    $('polar-connect').disabled = locked || !canConnect || !$('polar-consent').checked;
    $('polar-control-help').textContent = locked ? 'Please wait for the current request to finish.' : canConnect ? 'Select the consent checkbox, then continue on Polar’s website.' : connected ? 'Automatic checks run every five minutes. Use Import available runs for another check when available.' : 'Open Connection options and choose Refresh status to try loading your connection again.';
    $('polar-import').hidden = !connected;
    $('polar-import').disabled = locked || !connected || confirming || Date.now() < state.retryAt;
    $('polar-disconnect').hidden = !canDisconnect;
    $('polar-disconnect').disabled = locked || !canDisconnect || confirming;
    $('polar-refresh').disabled = locked;
    $('polar-disconnect-confirm').hidden = !confirming;
    $('polar-disconnect-yes').disabled = locked || !canDisconnect;
    $('polar-disconnect-cancel').disabled = locked;
    $('polar-last-import').textContent = `Last successful import: ${formatTime(current?.last_import_at)}`;
    $('polar-next-import').hidden = !connected || Date.now() >= state.retryAt;
    $('polar-next-import').textContent = `Next manual check: ${formatTime(state.retryAt)}.`;
  }
  async function action(kind) {
    if (actionBusy || service.getState().busy || !window.strideAuth.getUser()) return;
    if (kind === 'connect') {
      if (!current?.available || !['not_connected','disconnected','reauthorize'].includes(current.state) || !$('polar-consent').checked) return;
      if (window.strideRecords?.hasUnsavedChanges()) {
        message('Save your run and check-in drafts, and finish or cancel any recording step before connecting Polar. Connecting opens Polar in this tab.', true); return;
      }
    } else if (!confirming || !current?.available || !['connected','reauthorize'].includes(current.state)) return;
    const ticket = generation;
    actionBusy = true; render(); message(kind === 'connect' ? 'Opening Polar…' : 'Disconnecting Polar…');
    try {
      const data = await service.connectionAction(kind);
      if (ticket !== generation || !data) return;
      if (kind === 'connect') {
        const url = new URL(data.authorization_url);
        if (url.origin !== 'https://flow.polar.com' || url.pathname !== '/oauth2/authorization' || url.username || url.password) throw new Error();
        if (window.strideRecords?.hasUnsavedChanges()) { message('Your new edits are still here. Save them before selecting Connect Polar again.', true); return; }
        window.location.assign(url.href); return;
      }
      current = {...current,state:'disconnected'}; confirming = false; $('polar-consent').checked = false;
      message('Polar disconnected from Stride Guide. Saved runs and your edits are unchanged. Polar consent has not been revoked.');
    } catch (error) {
      if (ticket === generation) message(error.message || 'The request could not be completed. Refresh status and try again. Your entries are unchanged.', true);
    } finally {
      if (ticket === generation) { actionBusy = false; render(); window.stridePolarStatus?.refresh(); }
    }
  }
  $('polar-consent').addEventListener('change', render);
  $('polar-connect').addEventListener('click', () => action('connect'));
  $('polar-import').addEventListener('click', () => { message(''); return service.importNow(); });
  $('polar-refresh').addEventListener('click', () => window.stridePolarStatus?.refresh());
  $('polar-disconnect').addEventListener('click', () => { confirming = true; render(); $('polar-disconnect-yes').focus(); });
  $('polar-disconnect-yes').addEventListener('click', () => action('disconnect'));
  $('polar-disconnect-cancel').addEventListener('click', () => { confirming = false; render(); $('polar-disconnect').focus(); });
  window.addEventListener('stride-polar-activity', render);
  window.addEventListener('stride-polar-status', event => {
    current = event.detail;
    if (!current?.available || !['connected','reauthorize'].includes(current.state)) confirming = false;
    render();
  });
  function reset() {
    generation++; current = null; confirming = false; actionBusy = false; $('polar-consent').checked = false; message(''); render();
    if (window.strideAuth.getUser() && window.stridePolarReturn) {
      const reasons = new Map([
        ['session', 'Your connection session expired or could not be verified. Sign in again, then start Reconnect Polar in this tab and complete it within ten minutes.'],
        ['consent', 'Polar permission was declined or incomplete. Reconnect and approve the requested access on Polar.'],
        ['account', 'This Polar account does not match the existing Stride Guide account connection, or is already linked to another account. Use the same Polar account you originally connected.'],
        ['network', 'Stride Guide could not reach Polar securely. Try reconnecting again shortly.'],
        ['dns', 'The server could not find Polar’s network address. Check the computer’s internet or DNS connection, then reconnect.'],
        ['connection', 'The server could not open a connection to Polar. Check the computer’s internet connection or firewall, then reconnect.'],
        ['timeout', 'Polar’s connection request timed out. Start a fresh reconnect and try again.'],
        ['tls', 'The server could not establish a verified secure connection to Polar. The project owner needs to check the server’s certificate setup.'],
        ['rate_limit', 'Polar is limiting requests. Wait before reconnecting again.'],
        ['authorization', 'Polar did not accept the authorization. Start a fresh reconnect from this page.'],
        ['configuration', 'The Polar connection settings need attention. Contact the project owner.'],
        ['provider', 'Polar could not complete or verify the connection. Try again shortly; if it continues, contact the project owner.']
      ]);
      message(window.stridePolarReturn === 'connected' ? 'Returned from Polar. Checking your connection…' : (reasons.get(window.stridePolarReturnReason) || 'Polar connection was not completed. Check the connection status and try again.'), window.stridePolarReturn !== 'connected');
      window.stridePolarReturn = null;
      window.stridePolarReturnReason = null;
    }
  }
  window.addEventListener('stride-user', reset);
  // UI clock only: no second import/status polling loop.
  setInterval(() => { if (!document.hidden && window.strideAuth.getUser()) render(); }, 1000);
  reset();
})();
