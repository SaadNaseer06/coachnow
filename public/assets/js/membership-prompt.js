// "Become a member" pop-up for Open Group Sessions (partials/membership-prompt).
// Links/buttons with data-member-only open it instead of going on. Other scripts can open it
// with window.CoachNowMemberPrompt.open(returnUrl).
(() => {
  const dialog = document.querySelector('[data-member-prompt]');
  if (!dialog) return;

  const returnInput = dialog.querySelector('[data-member-prompt-return]');
  const title = dialog.querySelector('.cn-member-dialog__title');

  // Only paths on this site, so checkout can't be used to bounce people elsewhere.
  const localPath = (url) => {
    try {
      const parsed = new URL(url || window.location.href, window.location.origin);
      return parsed.origin === window.location.origin ? parsed.pathname + parsed.search : '';
    } catch {
      return '';
    }
  };

  const open = (returnUrl) => {
    if (returnInput) returnInput.value = localPath(returnUrl);
    if (typeof dialog.showModal === 'function') {
      if (!dialog.open) dialog.showModal();
    } else {
      dialog.setAttribute('open', '');
    }
    title?.focus();
  };

  const close = () => {
    if (typeof dialog.close === 'function') dialog.close();
    else dialog.removeAttribute('open');
  };

  dialog.querySelectorAll('[data-member-prompt-close]').forEach((btn) => btn.addEventListener('click', close));
  // A click on the dark backdrop closes it.
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) close();
  });

  document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-member-only]');
    if (!trigger) return;
    event.preventDefault();
    open(trigger.getAttribute('data-member-return') || trigger.getAttribute('href') || window.location.href);
  });

  window.CoachNowMemberPrompt = { open, close };

  // Arriving from Book Now as a non-member (e.g. after signing in): ask straight away.
  const auto = document.querySelector('[data-member-prompt-auto]');
  if (auto) open(auto.getAttribute('data-member-prompt-auto') || window.location.href);
})();
