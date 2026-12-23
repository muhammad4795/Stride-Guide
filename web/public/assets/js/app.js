(() => {
  'use strict';

  const state = { csrfToken: null, user: null };
  const $ = (selector, parent = document) => parent.querySelector(selector);
  const $$ = (selector, parent = document) => [...parent.querySelectorAll(selector)];

  const bootScreen = $('#boot-screen');
  const authView = $('#auth-view');
  const appView = $('#app-view');
  const authAlert = $('#auth-alert');
  const homeView = $('#home-view');

  async function request(path, options = {}) {
    const response = await fetch(path, {
      credentials: 'same-origin',
      ...options,
      headers: {
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(['POST', 'PATCH'].includes(options.method) && state.csrfToken ? { 'X-CSRF-Token': state.csrfToken } : {}),
        ...options.headers
      }
    });
    let result;
    try {
      result = await response.json();
    } catch {
      result = { error: { message: 'The server returned an unreadable response.', fields: {} } };
    }
    if (result.data?.csrf_token) state.csrfToken = result.data.csrf_token;
    return { ok: response.ok, status: response.status, result };
  }

  async function prepareCsrf() {
    const response = await request('/api/auth/csrf');
    if (!response.ok) throw new Error(response.result.error?.message || 'Could not prepare a secure session.');
    state.csrfToken = response.result.data.csrf_token;
  }

  function showView(view) {
    bootScreen.hidden = true;
    homeView.hidden = view !== 'home';
    authView.hidden = view !== 'auth';
    appView.hidden = view !== 'app';
    $('.skip-link').href = view === 'home' ? '#home-content' : view === 'auth' ? '#auth-view' : '#main-content';
  }

  function navigate() {
    const route = window.location.hash;
    if (['#workout-form','#check-in'].includes(route)) {
      history.replaceState(null,'','#recommendation');
      const target = route === '#check-in' ? $('#recommendation-conditions') : $('#recommendation-editor');
      if (target) target.closest('details').open = true;
      navigate(); return;
    }
    if (route === '#recommendation' && state.user) { showView('app'); showTask(route); return; }
    if (route === '#recommendation' && !state.user) { showView('auth'); switchAuthTab('login'); return; }
    if (route === '#login' || route === '#register') {
      showView(state.user ? 'app' : 'auth');
      if (!state.user) switchAuthTab(route.slice(1));
      window.scrollTo(0, 0);
    } else if (state.user && ['#dashboard', '#workout-form', '#workout-history', '#polar', '#check-in', '#analytics', '#profile'].includes(route)) {
      showView('app');
      showTask(route);
    } else if (!state.user && ['#dashboard', '#workout-form', '#workout-history', '#polar', '#check-in', '#analytics', '#profile'].includes(route)) {
      showView('auth'); switchAuthTab('login');
    } else {
      showView('home');
      if (route === '#home' || !route) window.scrollTo(0, 0);
      if (route === '#about') $('#about').scrollIntoView();
    }
  }

  function showTask(route) {
    const polar = document.querySelector('.status-grid[data-page="polar"]');
    const editor = $('#workout-form');
    const conditions = $('#saved-conditions-panel');
    for (const [node, target] of [[polar, $('#recommendation-polar')], [editor, $('#recommendation-editor')], [conditions, $('#recommendation-conditions')]]) {
      if (!node || !target) continue;
      if (!node.taskHome) { node.taskHome = document.createComment('task home'); node.before(node.taskHome); }
      if (route === '#recommendation') target.append(node); else node.taskHome.after(node);
    }
    $$('[data-page]').forEach(node => { node.hidden = node.dataset.page !== route.slice(1); });
    if (route === '#recommendation') { polar.hidden = false; editor.hidden = false; conditions.hidden = false; }
    $$('.sidebar .nav-link').forEach(link => {
      const active = link.getAttribute('href') === route;
      link.classList.toggle('is-active', active);
      if (active) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
    });
    document.title = `Stride Guide · ${{'#profile':'Profile','#recommendation':'Get recommendation','#dashboard':'Dashboard','#analytics':'Analytics','#polar':'Polar Connection','#workout-form':'Run editor','#check-in':'Check-in','#workout-history':'Run history'}[route]}`;
    window.scrollTo({top:0,left:0,behavior:'instant'});
    $('#main-content').focus({preventScroll:true});
  }

  function showAuthAlert(message) {
    authAlert.textContent = message;
    authAlert.hidden = !message;
  }

  function setUser(user) {
    const previous = state.user;
    state.user = user;
    if (previous?.id !== user?.id) window.dispatchEvent(new CustomEvent('stride-user', { detail: user }));
    $('#user-name').textContent = user?.display_name || 'Runner';
  }

  function switchAuthTab(tabName) {
    const isLogin = tabName === 'login';
    $('#login-panel').hidden = !isLogin;
    $('#register-panel').hidden = isLogin;
    $('#login-tab').classList.toggle('is-active', isLogin);
    $('#register-tab').classList.toggle('is-active', !isLogin);
    $('#login-tab').setAttribute('aria-selected', String(isLogin));
    $('#register-tab').setAttribute('aria-selected', String(!isLogin));
    showAuthAlert('');
    clearFormErrors(isLogin ? $('#login-form') : $('#register-form'));
    requestAnimationFrame(() => $(isLogin ? '#login-email' : '#register-name').focus());
  }

  function clearFormErrors(form) {
    $$('.field', form).forEach((field) => {
      field.classList.remove('has-error');
      $$('input', field).forEach(input => input.removeAttribute('aria-invalid'));
      const error = $('.field-error', field);
      if (error) error.textContent = '';
    });
  }

  function setFieldError(form, name, message) {
    const field = $(`.field[data-field="${name}"]`, form);
    if (!field) return;
    field.classList.add('has-error');
    $$('input', field).forEach(input => input.setAttribute('aria-invalid', 'true'));
    const error = $('.field-error', field);
    if (error) error.textContent = message;
  }

  function setButtonLoading(button, loading) {
    button.disabled = loading;
    button.classList.toggle('is-loading', loading);
    button.setAttribute('aria-busy', String(loading));
  }

  function focusFirstError(form) {
    const first = $('.field.has-error input', form);
    if (first) first.focus();
  }

  async function submitAuth(form, action) {
    clearFormErrors(form);
    showAuthAlert('');
    const button = $('button[type="submit"]', form);
    const values = Object.fromEntries(new FormData(form));
    const body = action === 'register'
      ? { ...values, timezone: 'Asia/Kuala_Lumpur' }
      : values;
    if (action === 'register') {
      try { body.age=window.strideAge.parse(values.age ?? ''); }
      catch(error) { setFieldError(form,'age',error.message);focusFirstError(form);return; }
    }

    if (!form.checkValidity()) {
      $$('input:invalid', form).forEach((input) => setFieldError(form, input.name, input.validationMessage));
      focusFirstError(form);
      return;
    }

    setButtonLoading(button, true);
    try {
      let response = await request(`/api/auth/${action}`, { method: 'POST', body: JSON.stringify(body) });
      if (response.status === 403) {
        await prepareCsrf();
        showAuthAlert('Your secure form session expired. Please submit the form again.');
        return;
      }
      if (!response.ok) {
        const fields = response.result.error?.fields || {};
        Object.entries(fields).forEach(([name, message]) => setFieldError(form, name, message));
        showAuthAlert(response.result.error?.message || 'We could not complete that request.');
        focusFirstError(form);
        return;
      }
      setUser(response.result.data.user);
      form.reset();
      if (window.location.hash !== '#polar') history.replaceState(null, '', '#dashboard');
      navigate();
    } catch {
      showAuthAlert('The local service could not be reached. Check that the PHP server and database are running.');
    } finally {
      setButtonLoading(button, false);
    }
  }

  async function logout() {
    const button = $('#logout-button');
    setButtonLoading(button, true);
    try {
      const response = await request('/api/auth/logout', { method: 'POST', body: '{}' });
      if (response.status === 403) {
        await prepareCsrf();
        showToast('Your secure session changed. Select Log out again.');
        return;
      }
      if (!response.ok) throw new Error();
      setUser(null);

      window.location.hash = 'home';
      navigate();
    } catch {
      showToast('Could not log out. Please try again.');
    } finally {
      setButtonLoading(button, false);
    }
  }

  let toastTimer;
  function showToast(message) {
    const toast = $('#toast');
    toast.textContent = message;
    toast.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { toast.hidden = true; }, 4500);
  }

  async function initialise() {
    const polarReturn = new URLSearchParams(window.location.search).get('polar');
    if (['connected', 'connection_failed'].includes(polarReturn)) {
      window.stridePolarReturn = polarReturn;
      window.stridePolarReturnReason = new URLSearchParams(window.location.search).get('reason');
      history.replaceState(null, '', '/#polar');
    }
    window.addEventListener('hashchange', navigate);
    $('#login-tab').addEventListener('click', () => switchAuthTab('login'));
    $('#register-tab').addEventListener('click', () => switchAuthTab('register'));
    $('#login-form').addEventListener('submit', (event) => { event.preventDefault(); submitAuth(event.currentTarget, 'login'); });
    $('#register-form').addEventListener('submit', (event) => { event.preventDefault(); submitAuth(event.currentTarget, 'register'); });
    $('#logout-button').addEventListener('click', logout);
    navigate();

    try {
      await prepareCsrf();
      const me = await request('/api/auth/me');
      if (me.ok) {
        setUser(me.result.data.user);
        navigate();
      }
    } catch {
      showAuthAlert('The local service is unavailable. Start the PHP server and database, then refresh this page.');
    }
  }

  window.strideAuth = { request, prepareCsrf, getUser: () => state.user, updateProfile: user => {
    if (state.user && String(state.user.id) === String(user.id)) { state.user = {...state.user,...user}; $('#user-name').textContent=user.display_name; }
  }, requestSignIn: () => {
    history.replaceState(null, '', '#login');
    showView('auth'); switchAuthTab('login');
    showAuthAlert('Your session ended. Log in with the same account to continue your unsaved edits.');
  } };
  initialise();
})();
