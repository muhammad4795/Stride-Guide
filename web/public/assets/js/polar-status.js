(() => {
  'use strict';
  const title = document.getElementById('polar-status-title');
  const description = document.getElementById('polar-status-description');
  const badge = document.getElementById('polar-status-badge');
  let generation = 0;
  let pending = null;
  function show(heading, text, label) {
    title.textContent = heading; description.textContent = text; badge.textContent = label;
  }
  async function refresh() {
    const current = ++generation;
    pending?.abort();
    if (!window.strideAuth.getUser()) { window.dispatchEvent(new CustomEvent('stride-polar-status', {detail:null})); show('Sign in to check', 'Your Polar connection belongs to your signed-in account.', 'Signed out'); return; }
    show('Checking connection…', 'Loading your Polar connection status.', 'Checking');
    const controller = new AbortController(); pending = controller;
    const timer = setTimeout(() => controller.abort(), 15000);
    try {
      const response = await fetch('/api/polar/status', {credentials:'same-origin',cache:'no-store',signal:controller.signal});
      const payload = await response.json();
      if (current !== generation) return;
      if (response.status === 401) { window.dispatchEvent(new CustomEvent('stride-polar-status', {detail:null})); show('Sign in to check', 'Sign in again to check your Polar connection.', 'Signed out'); return; }
      if (!response.ok) throw new Error('status unavailable');
      const data = payload.data;
      window.dispatchEvent(new CustomEvent('stride-polar-status', {detail:data}));
      if (!data?.available) { show('Setup unavailable', 'Polar setup needs attention. Saved runs and manual entry remain available.', 'Unavailable'); return; }
      if (data.state === 'connected') show('Connected', 'New runs are imported automatically while this website is open and visible. Sync your watch to Polar Flow first.', 'Connected');
      else if (data.state === 'reauthorize') show('Reconnect Polar', 'Polar access needs renewal. Saved runs remain available.', 'Reconnect');
      else show('Not connected', 'Connect your Polar account to import runs. Existing saved runs remain available.', 'Not connected');
    } catch {
      if (current === generation) { window.dispatchEvent(new CustomEvent('stride-polar-status', {detail:null})); show('Status unavailable', 'Could not check Polar right now. Select Refresh status to try again.', 'Unknown'); }
    } finally { clearTimeout(timer); if (current === generation) pending = null; }
  }
  window.addEventListener('stride-user', refresh);
  window.stridePolarStatus = {refresh, invalidate: () => { generation++; pending?.abort(); pending = null; }};
  window.addEventListener('focus', refresh);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  setInterval(() => { if (!document.hidden && window.strideAuth.getUser()) refresh(); }, 5 * 60 * 1000);
  refresh();
})();
