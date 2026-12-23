// Optional local display only. No storage, telemetry or account information.
(() => {
  if (!new URLSearchParams(location.search).has('motion-check')) return;
  const box = document.createElement('div');
  box.style.cssText = 'position:fixed;z-index:9999;left:8px;top:8px;padding:10px 14px;background:#03281f;color:white;border-radius:12px;font:15px/1.5 system-ui;pointer-events:none;white-space:pre-line';
  document.body.append(box);
  const photo = document.querySelector('.aperture img');
  const pin = document.querySelector('.pin');
  function check() {
    box.hidden = document.querySelector('#home-view').hidden;
    if (box.hidden) return;
    const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const off = document.documentElement.dataset.motion === 'off';
    const override = pin.parentElement.classList.contains('zoom-opt-in');
    const status = override ? 'Photo zoom enabled' : off ?
      (reduced ? 'Device requests reduced motion' : 'Gentle motion is turned off') :
      !pin.style.getPropertyValue('--sz') ? 'Animation script inactive' : 'Motion on';
    const scale = photo.getBoundingClientRect().width / photo.offsetWidth;
    box.textContent = status + '\nScroll ' + Math.round(scrollY) + ' px · Zoom ' + scale.toFixed(2) + '×' +
      '\nFrame ' + Math.round(pin.getBoundingClientRect().top) + ' px · ' + getComputedStyle(pin).position;
  }
  check();
  setInterval(check, 200);
})();
