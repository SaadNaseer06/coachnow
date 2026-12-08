(() => {
  const root = document.querySelector('[data-player-notify]');
  if (root) {
    const btn = document.getElementById('playerNotifyBtn');
    const panel = document.getElementById('playerNotifyPanel');
    const badge = root.querySelector('[data-notify-badge]');
    const markBtn = root.querySelector('[data-notify-mark]');

    if (btn && panel) {
      document.body.appendChild(panel);

      const unreadCount = () => panel.querySelectorAll('.player-notify__item.is-unread').length;

      const syncBadge = () => {
        const count = unreadCount();
        if (!badge) return;

        if (count > 0) {
          badge.hidden = false;
          badge.textContent = String(count);
        } else {
          badge.hidden = true;
        }
      };

      const placePanel = () => {
        const rect = btn.getBoundingClientRect();
        const gap = 10;
        const width = Math.min(360, window.innerWidth - 48);
        let left = rect.right - width;
        left = Math.max(24, Math.min(left, window.innerWidth - width - 24));

        panel.style.width = `${width}px`;
        panel.style.left = `${left}px`;
        panel.style.right = 'auto';
        panel.style.top = `${rect.bottom + gap}px`;
      };

      const setOpen = (open) => {
        root.classList.toggle('is-open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        panel.hidden = !open;

        if (open) {
          placePanel();
        }
      };

      btn.addEventListener('click', (event) => {
        event.stopPropagation();
        setOpen(panel.hidden);
      });

      markBtn?.addEventListener('click', (event) => {
        event.stopPropagation();
        panel.querySelectorAll('.player-notify__item.is-unread').forEach((item) => {
          item.classList.remove('is-unread');
          const dot = item.querySelector('.player-notify__dot');
          if (dot) dot.classList.add('is-muted');
        });
        syncBadge();
      });

      panel.addEventListener('click', (event) => {
        event.stopPropagation();
      });

      document.addEventListener('click', () => {
        setOpen(false);
      });

      document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') setOpen(false);
      });

      window.addEventListener(
        'resize',
        () => {
          if (!panel.hidden) placePanel();
        },
        { passive: true }
      );

      window.addEventListener(
        'scroll',
        () => {
          if (!panel.hidden) placePanel();
        },
        { passive: true, capture: true }
      );

      syncBadge();
    }
  }

  const requestsRoot = document.querySelector('[data-player-requests]');
  if (!requestsRoot) return;

  const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

  // Leave a session you asked to join (only while the coach hasn't confirmed you).
  requestsRoot.addEventListener('click', async (event) => {
    const btn = event.target.closest('[data-leave-request]');
    if (!btn) return;
    const ok = window.CoachNowDialog?.confirm
      ? await window.CoachNowDialog.confirm({
          title: 'Leave this session?',
          message: 'The coach will no longer see you on this session. You can ask to join again while there’s space.',
          confirmLabel: 'Leave session',
          cancelLabel: 'Stay',
        })
      : window.confirm('Leave this session?');
    if (!ok) return;

    window.CoachNowBusy?.setBusy(btn, { label: 'Leaving…' });
    try {
      const res = await fetch(`/api/session-requests/${encodeURIComponent(btn.dataset.reference)}/leave`, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
      });
      const payload = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(payload.message || 'Could not leave this session.');

      const card = btn.closest('[data-request-card]');
      const badgeEl = card?.querySelector('[data-request-status]');
      if (badgeEl) {
        badgeEl.textContent = 'Left';
        badgeEl.className = 'player-req-badge player-req-badge--zinc';
      }
      card?.querySelector('.msg-coach')?.remove();
      btn.remove();
    } catch (error) {
      window.CoachNowBusy?.clearBusy(btn);
      if (window.CoachNowDialog?.alert) {
        await window.CoachNowDialog.alert({ title: 'Could not leave', message: error.message });
      } else {
        window.alert(error.message);
      }
    }
  });

  requestsRoot.addEventListener('click', async (event) => {
    const btn = event.target.closest('[data-cancel-request]');
    if (!btn) return;

    const reference = btn.getAttribute('data-reference');
    if (!reference) return;

    const confirmed = window.CoachNowDialog?.confirm
      ? await window.CoachNowDialog.confirm({
          title: 'Cancel request?',
          message: 'Cancel this session request? Coaches will no longer see it.',
          confirmLabel: 'Cancel request',
          cancelLabel: 'Keep request',
        })
      : false;

    if (!confirmed) {
      return;
    }

    btn.disabled = true;
    window.CoachNowBusy?.setBusy(btn, { label: 'Cancelling…' });

    try {
      const res = await fetch(`/api/session-requests/${encodeURIComponent(reference)}/cancel`, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'X-CSRF-TOKEN': csrf,
          'X-Requested-With': 'XMLHttpRequest',
        },
      });

      const payload = await res.json().catch(() => ({}));
      if (!res.ok) {
        throw new Error(payload.message || 'Could not cancel this request.');
      }

      const card = btn.closest('[data-request-card]');
      if (!card) return;

      card.classList.add('is-cancelled');
      card.dataset.status = 'cancelled';

      const badgeEl = card.querySelector('[data-request-status]');
      if (badgeEl) {
        badgeEl.textContent = 'Cancelled';
        badgeEl.className = 'player-req-badge player-req-badge--zinc';
      }

      const sub = card.querySelector('.player-req-card__sub');
      if (sub) {
        sub.textContent = `${(sub.textContent || '').replace(/\s·\sWaiting for a coach/, '')} · Cancelled`;
      }

      btn.remove();
    } catch (error) {
      window.CoachNowBusy?.clearBusy(btn);
      btn.disabled = false;
      btn.textContent = 'Cancel';
      if (window.CoachNowDialog?.alert) {
        await window.CoachNowDialog.alert({
          title: 'Cancel failed',
          message: error.message || 'Could not cancel this request.',
        });
      } else {
        window.alert(error.message || 'Could not cancel this request.');
      }
    }
  });
})();

// Cancel an upcoming booking (or one child on a family card). The coach handles any session money.
(() => {
  const root = document.querySelector('[data-player-bookings]');
  if (!root) return;

  const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

  const money = (value) => `$${Number.isInteger(value) ? value : value.toFixed(2)}`;
  const joinNames = (names) => (names.length > 1 ? `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}` : (names[0] || ''));

  // After one child is cancelled: players, price and total show only who is still booked.
  function refreshFamilyCard(card) {
    const rows = [...card.querySelectorAll('[data-booking-player]')];
    const active = rows.filter((row) => row.dataset.cancelled !== '1');
    const amounts = active.map((row) => Number(row.dataset.amount || 0));
    const badge = card.querySelector('[data-booking-status]');

    if (!active.length) {
      card.classList.add('is-cancelled');
      if (badge) {
        badge.textContent = 'Cancelled';
        badge.className = 'player-req-badge player-req-badge--zinc';
      }
      card.querySelector('.player-pay')?.remove();
      return;
    }

    const players = card.querySelector('[data-family-players]');
    if (players) players.textContent = joinNames(active.map((row) => row.dataset.name || 'Player'));
    const price = card.querySelector('[data-family-price]');
    if (price) {
      price.textContent = new Set(amounts).size === 1
        ? `${money(amounts[0])} per player`
        : active.map((row) => `${row.dataset.name} ${money(Number(row.dataset.amount || 0))}`).join(' · ');
    }
    const total = card.querySelector('[data-family-total]');
    if (total) total.textContent = money(amounts.reduce((sum, value) => sum + value, 0));
    if (badge) badge.textContent = `Group · ${active.length} player${active.length === 1 ? '' : 's'}`;
  }

  root.addEventListener('click', async (event) => {
    const btn = event.target.closest('[data-cancel-booking]');
    if (!btn) return;

    const reference = btn.getAttribute('data-reference');
    const fee = btn.getAttribute('data-fee');
    // On a family card each child has their own Cancel button.
    const playerName = btn.getAttribute('data-player-name') || '';
    const playerRow = btn.closest('[data-booking-player]');
    if (!reference) return;

    const message = (playerName ? `Cancel ${playerName}’s place? The other players stay booked. ` : 'Cancel this booking? ')
      + 'Your coach will be notified. If you’ve already paid them, contact them about a refund.'
      + (fee ? ` The $${fee} CoachNow fee is non-refundable.` : '');
    const confirmed = window.CoachNowDialog?.confirm
      ? await window.CoachNowDialog.confirm({
          title: playerName ? `Cancel ${playerName}?` : 'Cancel booking?',
          message,
          confirmLabel: playerName ? `Cancel ${playerName}` : 'Cancel booking',
          cancelLabel: 'Keep booking',
        })
      : window.confirm(message);
    if (!confirmed) return;

    btn.disabled = true;
    window.CoachNowBusy?.setBusy(btn, { label: 'Cancelling…' });

    try {
      const res = await fetch(`/api/bookings/${encodeURIComponent(reference)}/cancel`, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'X-CSRF-TOKEN': csrf,
          'X-Requested-With': 'XMLHttpRequest',
        },
      });
      const payload = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(payload.message || 'Could not cancel this booking.');

      const card = btn.closest('[data-booking-card]');
      if (playerRow && card) {
        playerRow.classList.add('is-cancelled');
        playerRow.dataset.cancelled = '1';
        const state = document.createElement('span');
        state.className = 'player-family-players__state';
        state.textContent = 'Cancelled';
        btn.replaceWith(state);
        refreshFamilyCard(card);
      } else {
        card?.classList.add('is-cancelled');
        const badge = card?.querySelector('[data-booking-status]');
        if (badge) {
          badge.textContent = 'Cancelled';
          badge.className = 'player-req-badge player-req-badge--zinc';
        }
        btn.remove();
      }
      if (window.CoachNowDialog?.alert) {
        await window.CoachNowDialog.alert({ title: 'Booking cancelled', message: payload.message || 'Booking cancelled.' });
      }
    } catch (error) {
      window.CoachNowBusy?.clearBusy(btn);
      btn.disabled = false;
      btn.textContent = playerName ? `Cancel ${playerName}` : 'Cancel';
      const msg = error.message || 'Could not cancel this booking.';
      if (window.CoachNowDialog?.alert) {
        await window.CoachNowDialog.alert({ title: 'Cancel failed', message: msg });
      } else {
        window.alert(msg);
      }
    }
  });
})();

// Training history: open scrolled to the latest completed session (upcoming just below).
(() => {
  const list = document.querySelector('[data-player-history]');
  const firstUpcoming = list?.querySelector('[data-history-upcoming]');
  if (!list || !firstUpcoming) {
    if (list) list.scrollTop = list.scrollHeight;
    return;
  }
  const prev = firstUpcoming.previousElementSibling;
  list.scrollTop = Math.max(0, (prev || firstUpcoming).offsetTop - list.offsetTop - 8);
})();

// Collapsible sections: closed by default. A link to #my-requests or #my-groups opens its section.
(() => {
  const toggles = [...document.querySelectorAll('[data-collapse]')];
  if (!toggles.length) return;

  const setOpen = (btn, open) => {
    const body = document.getElementById(btn.getAttribute('aria-controls'));
    if (!body) return;
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    body.hidden = !open;
  };

  toggles.forEach((btn) => {
    btn.addEventListener('click', () => setOpen(btn, btn.getAttribute('aria-expanded') !== 'true'));
  });

  const openFromHash = () => {
    const section = location.hash ? document.querySelector(location.hash) : null;
    const btn = section?.querySelector('[data-collapse]');
    if (btn) setOpen(btn, true);
  };
  openFromHash();
  window.addEventListener('hashchange', openFromHash);
})();

// Training history: fade the edge that has more sessions behind it.
(() => {
  const list = document.querySelector('[data-player-history]');
  if (!list) return;
  const update = () => {
    const max = list.scrollHeight - list.clientHeight;
    list.classList.toggle('is-more-above', list.scrollTop > 4);
    list.classList.toggle('is-more-below', list.scrollTop < max - 4);
  };
  list.addEventListener('scroll', update, { passive: true });
  window.addEventListener('resize', update);
  list.addEventListener('toggle', update, true);
  requestAnimationFrame(update);
})();

// Player photo: tap the circle, take or choose a picture. It's shrunk on the phone first
// so uploads are quick on mobile data; the server makes the final square copy.
(() => {
  const card = document.querySelector('[data-player-photo]');
  if (!card) return;
  const form = card.querySelector('[data-player-photo-form]');
  const input = card.querySelector('[data-player-photo-input]');
  const label = card.querySelector('.player-avatar');
  const circle = card.querySelector('[data-player-photo-circle]');
  const pick = card.querySelector('[data-player-photo-pick]');
  const removeForm = card.querySelector('[data-player-photo-remove-form]');
  const status = card.querySelector('[data-player-photo-status]');
  const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
  if (!form || !input || !circle || !label) return;

  const say = (text, isError = false) => {
    if (!status) return;
    status.textContent = text;
    status.hidden = !text;
    status.classList.toggle('is-error', isError);
  };

  const show = (url) => {
    circle.replaceChildren();
    if (url) {
      const img = document.createElement('img');
      img.src = url;
      img.alt = circle.dataset.name || '';
      img.setAttribute('data-player-photo-img', '');
      circle.appendChild(img);
    } else {
      const span = document.createElement('span');
      span.textContent = circle.dataset.initials || '';
      span.setAttribute('data-player-photo-initials', '');
      circle.appendChild(span);
    }
    const text = url ? 'Change photo' : 'Add a photo';
    if (pick) pick.textContent = text;
    label.title = text;
    if (removeForm) removeForm.hidden = !url;
  };

  const shrink = (file) => new Promise((resolve) => {
    const canvas = document.createElement('canvas');
    if (!file.type.startsWith('image/') || typeof canvas.toBlob !== 'function') {
      resolve(file);
      return;
    }
    const src = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      const scale = Math.min(1, 1200 / Math.max(img.naturalWidth, img.naturalHeight));
      canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
      canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      URL.revokeObjectURL(src);
      canvas.toBlob((blob) => resolve(blob && blob.size ? blob : file), 'image/jpeg', 0.88);
    };
    img.onerror = () => {
      URL.revokeObjectURL(src);
      resolve(file);
    };
    img.src = src;
  });

  const send = async (url, method, body, fallback) => {
    const res = await fetch(url, {
      method,
      body,
      credentials: 'same-origin',
      headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' },
    });
    const json = await res.json().catch(() => ({}));
    if (res.ok) return json;
    if (res.status === 419) throw new Error('Your login timed out. Refresh the page and try again.');
    if (res.status === 413) throw new Error('That photo is too large. Try one under 12 MB.');
    throw new Error(json?.errors?.photo?.[0] || fallback);
  };

  const upload = async (file) => {
    label.classList.add('is-busy');
    say('Saving photo…');
    try {
      const picture = await shrink(file);
      const data = new FormData();
      data.append('photo', picture, picture === file ? file.name : 'photo.jpg');
      const json = await send(form.action, 'POST', data, 'That photo didn’t upload. Please try again.');
      show(json.url);
      say('Photo saved.');
    } catch (error) {
      say(error.message, true);
    } finally {
      label.classList.remove('is-busy');
      input.value = '';
    }
  };

  input.addEventListener('change', () => {
    const file = input.files && input.files[0];
    if (file) upload(file);
  });

  if (pick) pick.addEventListener('click', () => input.click());

  if (removeForm) {
    removeForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (!window.confirm('Remove this photo?')) return;
      try {
        const data = new FormData();
        data.append('_method', 'DELETE');
        await send(removeForm.action, 'POST', data, 'The photo wasn’t removed. Please try again.');
        show(null);
        say('Photo removed.');
      } catch (error) {
        say(error.message, true);
      }
    });
  }
})();

// Coach Reports: the box (or a members-only report row) opens the reports pop-up.
// Members see their reports; non-members see how to get them. Without <dialog>
// support the links simply jump to the right part of the page.
(() => {
  const dialog = document.querySelector('[data-reports-dialog]');
  if (!dialog || typeof dialog.showModal !== 'function') return;

  const open = (event) => {
    event.preventDefault();
    if (!dialog.open) dialog.showModal();
  };

  document.querySelectorAll('[data-reports-open]').forEach((link) => {
    link.addEventListener('click', open);
  });

  document.querySelectorAll('[data-reports-panel]').forEach((panel) => {
    panel.addEventListener('click', (event) => {
      if (event.target.closest('a, button, summary, input, select, textarea, form')) return;
      open(event);
    });
  });

  dialog.querySelectorAll('[data-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => dialog.close());
  });

  // A tap on the dark area around the pop-up closes it.
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
})();
