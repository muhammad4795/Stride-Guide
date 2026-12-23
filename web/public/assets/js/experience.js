// Presentation only: never changes inputs, record state or recommendation policy.
(() => {
  'use strict';
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  if ('IntersectionObserver' in window && !reducedMotion.matches) {
    const reveal = new IntersectionObserver(entries => {
      for (const entry of entries) if (entry.isIntersecting) {
        entry.target.classList.add('is-visible');
        reveal.unobserve(entry.target);
      }
    }, { threshold: 0.08 });
    document.querySelectorAll('[data-reveal]').forEach(node => {
      node.classList.add('reveal-ready');
      reveal.observe(node);
    });
  }
  // In-page buttons deliberately avoid hash navigation, which resets assessment context.
  document.querySelectorAll('[data-scroll-step]').forEach(button => {
    button.addEventListener('click', () => {
      const heading = document.getElementById(button.dataset.scrollStep);
      if (!heading) return;
      heading.closest('.rule-step').scrollIntoView({ behavior: reducedMotion.matches || document.documentElement.dataset.motion === 'off' ? 'instant' : 'smooth', block: 'start' });
      heading.setAttribute('tabindex', '-1');
      heading.focus({ preventScroll: true });
      document.querySelectorAll('.step-nav button').forEach(item => {
        if (item.dataset.scrollStep === heading.id) item.setAttribute('aria-current', 'step');
        else item.removeAttribute('aria-current');
      });
    });
  });
  window.addEventListener('hashchange', () => {
    document.querySelectorAll('.step-nav button').forEach(button => button.removeAttribute('aria-current'));
  });
})();
