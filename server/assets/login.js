(() => {
  'use strict';
  const form = document.getElementById('login');
  const msg = document.getElementById('login-msg');
  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    msg.textContent = '';
    const btn = form.querySelector('button');
    btn.disabled = true;
    try {
      const res = await fetch('/admin/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ password: form.password.value, code: form.code ? form.code.value : '' }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(data.error || `Fehler ${res.status}`);
      location.reload();
    } catch (e) {
      msg.textContent = e.message;
      form.password.select();
    } finally {
      btn.disabled = false;
    }
  });
})();
