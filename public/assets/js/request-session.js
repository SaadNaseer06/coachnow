(() => {
  const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

  async function apiFetch(url, options = {}) {
    const headers = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': csrfToken(),
      'X-Requested-With': 'XMLHttpRequest',
      ...(options.headers || {}),
    };
    const response = await fetch(url, { ...options, headers, credentials: 'same-origin' });
    const payload = await response.json().catch(() => ({}));
    if (response.status === 401) {
      window.location.href = '/login';
      throw new Error('Unauthorized');
    }
    if (!response.ok) {
      const message = payload.message || payload.errors && Object.values(payload.errors).flat()[0] || 'Request failed';
      throw new Error(message);
    }
    return payload;
  }

  const params = new URLSearchParams(window.location.search);
  const coachFromPage = document.getElementById('reqRequestedCoachId')?.value || '';
  const coachFromQuery = params.get('coach') || '';

  const state = {
    sport: '',
    date: '',
    preferredTime: '',
    // The family picks an area (town); the coach who accepts sets the exact field.
    townId: '',
    townName: '',
    selectedDate: null,
    selectedTime: '',
    ageRange: '',
    priceRange: '',
    sessionType: '',
    knowByAt: null,
    coachMode: document.getElementById('reqCoachMode')?.value || (coachFromPage ? 'locked' : 'any'),
    requestedCoachId: String(coachFromPage || coachFromQuery || ''),
    requestedCoachIds: coachFromPage ? [Number(coachFromPage)] : [],
    preferredTownIds: (document.getElementById('reqStage')?.dataset.preferredTowns || '').split(',').filter(Boolean),
    minPlayers: '',
    maxPlayers: '',
    playerLevel: '',
    notes: '',
    requestId: '',
  };

  // Start times every 15 minutes. Each time of day lists its hours; tapping an hour shows
  // its four start times (7 PM → 7:00, 7:15, 7:30, 7:45).
  const periodHours = {
    Morning: [8, 9, 10, 11],
    Afternoon: [12, 13, 14, 15, 16, 17, 18],
    Evening: [19, 20, 21],
  };
  let openHour = null;
  const hourLabel = (h) => `${h % 12 || 12} ${h < 12 ? 'AM' : 'PM'}`;
  const quarterLabel = (h, m) => `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;

  const els = {
    progressFill: document.getElementById('reqProgressFill'),
    progressSteps: document.querySelectorAll('#reqProgressSteps li'),
    steps: document.querySelectorAll('.req-step'),
    form1: document.getElementById('reqFormStep1'),
    form4: document.getElementById('reqFormStep4'),
    dateInput: document.getElementById('reqDate'),
    areaList: document.getElementById('reqAreas'),
    areaCards: document.querySelectorAll('.req-area-card'),
    areaLabel: document.getElementById('reqSelectedAreaLabel'),
    windowLabel: document.getElementById('reqWindowLabel'),
    dateStrip: document.getElementById('reqDateStrip'),
    morningSlots: document.getElementById('reqMorningSlots'),
    afternoonSlots: document.getElementById('reqAfternoonSlots'),
    eveningSlots: document.getElementById('reqEveningSlots'),
    toDetailsBtn: document.getElementById('reqToDetailsBtn'),
    summary: document.getElementById('reqSummary'),
    liveSummary: document.getElementById('reqLiveSummary'),
    requestId: document.getElementById('reqRequestId'),
    countdownDisplay: document.getElementById('reqCountdownDisplay'),
    countdownHint: document.getElementById('reqCountdownHint'),
    startAnother: document.getElementById('reqStartAnother'),
    knowByInput: document.getElementById('reqKnowBy'),
    waitingCoach: document.getElementById('reqWaitingCoach'),
    coachAccepted: document.getElementById('reqCoachAccepted'),
    acceptedTitle: document.getElementById('reqAcceptedTitle'),
    acceptedText: document.getElementById('reqAcceptedText'),
    coachContact: document.getElementById('reqCoachContact'),
    submitBtn: document.querySelector('#reqFormStep4 button[type="submit"]'),
    phoneInput: document.getElementById('reqPhone'),
  };

  let countdownTimer = null;
  // Requests stay open to coaches (and joiners) until 1 hour before the session.
  const CUTOFF_MS = 60 * 60 * 1000;

  function setMinDate() {
    if (!els.dateInput) return;
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    els.dateInput.min = toISODate(today);
  }

  function toISODate(date) {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    const d = String(date.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  }

  function toDateTimeLocal(date) {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    const d = String(date.getDate()).padStart(2, '0');
    const h = String(date.getHours()).padStart(2, '0');
    const min = String(date.getMinutes()).padStart(2, '0');
    return `${y}-${m}-${d}T${h}:${min}`;
  }

  function formatDisplayDate(date) {
    return date.toLocaleDateString(undefined, {
      weekday: 'short',
      month: 'short',
      day: 'numeric',
      year: 'numeric',
    });
  }

  function formatKnowBy(date) {
    return date.toLocaleString(undefined, {
      weekday: 'short',
      month: 'short',
      day: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
    });
  }

  function formatShortDate(date) {
    return date.toLocaleDateString(undefined, { weekday: 'short' });
  }

  function parseTimeLabel(label) {
    const match = String(label).match(/^(\d{1,2}):(\d{2})\s*(AM|PM)$/i);
    if (!match) return { hours: 12, minutes: 0 };
    let hours = Number(match[1]);
    const minutes = Number(match[2]);
    const period = match[3].toUpperCase();
    if (period === 'PM' && hours < 12) hours += 12;
    if (period === 'AM' && hours === 12) hours = 0;
    return { hours, minutes };
  }

  function sessionDateTime() {
    if (!state.selectedDate) return null;
    const { hours, minutes } = parseTimeLabel(state.selectedTime || '12:00 PM');
    const d = new Date(state.selectedDate);
    d.setHours(hours, minutes, 0, 0);
    return d;
  }

  function notify(message, title = 'Notice') {
    if (window.CoachNowDialog?.alert) {
      return window.CoachNowDialog.alert({ title, message, confirmLabel: 'Got it' });
    }
    window.alert(message);
    return Promise.resolve(true);
  }

  const WINDOW_LABELS = {
    Anytime: 'Anytime (8 AM – 10 PM)',
    Morning: 'Morning (8 AM – 12 PM)',
    Afternoon: 'Afternoon (12 PM – 7 PM)',
    Evening: 'Evening (7 PM – 10 PM)',
  };

  // The family's own area first (or the chosen coach's), then the rest in the admin's order.
  function orderAreas() {
    if (!els.areaList) return;
    const preferred = state.preferredTownIds;
    const cards = [...els.areaCards];
    cards
      .map((card, i) => ({ card, i, rank: preferred.includes(card.dataset.townId) ? preferred.indexOf(card.dataset.townId) : 99 }))
      .sort((a, b) => a.rank - b.rank || a.i - b.i)
      .forEach(({ card, rank }) => {
        const badge = card.querySelector('.req-area-card__badge');
        if (badge) badge.hidden = rank !== 0;
        els.areaList.appendChild(card);
      });
  }

  function goToStep(step) {
    els.steps.forEach((section) => {
      const n = Number(section.dataset.step);
      const active = n === step;
      section.hidden = !active;
      section.classList.toggle('is-active', active);
    });

    const pct = Math.min(step, 5) === 5 ? 100 : (Math.min(step, 4) / 4) * 100;
    if (els.progressFill) els.progressFill.style.width = `${pct}%`;

    els.progressSteps.forEach((item) => {
      const n = Number(item.dataset.step);
      item.classList.toggle('is-active', n === Math.min(step, 4));
      item.classList.toggle('is-done', n < step);
    });

    scrollToStage();
  }

  function scrollToStage() {
    const anchor = document.querySelector('.req-body');
    if (!anchor) return;

    const header = document.getElementById('siteHeader');
    const offset = (header ? header.offsetHeight : 0) + 16;

    if (window.coachNowLenis) {
      window.coachNowLenis.scrollTo(anchor, { offset: -offset });
      return;
    }

    const top = anchor.getBoundingClientRect().top + window.scrollY - offset;
    window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
  }

  function renderTimeSlots(container, hours) {
    if (!container) return;
    container.innerHTML = '';
    hours.forEach((h) => {
      const quarters = [0, 15, 30, 45].map((m) => quarterLabel(h, m));
      const picked = quarters.includes(state.selectedTime) ? state.selectedTime : '';
      const open = openHour === h;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = `req-time-slot req-time-hour${picked ? ' is-active' : ''}${open ? ' is-open' : ''}`;
      btn.dataset.hour = String(h);
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.innerHTML = `${escapeHtml(picked || hourLabel(h))}<span class="req-time-caret" aria-hidden="true"></span>`;
      btn.addEventListener('click', () => {
        openHour = open ? null : h;
        renderAllTimeSlots();
      });
      container.appendChild(btn);

      if (open) {
        const menu = document.createElement('div');
        menu.className = 'req-time-quarters';
        menu.setAttribute('role', 'group');
        menu.setAttribute('aria-label', `Start times from ${hourLabel(h)}`);
        quarters.forEach((label) => {
          const q = document.createElement('button');
          q.type = 'button';
          q.className = `req-time-slot req-time-quarter${state.selectedTime === label ? ' is-active' : ''}`;
          q.textContent = label.replace(/ (AM|PM)$/, '');
          q.dataset.time = label;
          q.setAttribute('aria-label', label);
          q.addEventListener('click', () => {
            openHour = null;
            selectTime(label);
          });
          menu.appendChild(q);
        });
        container.appendChild(menu);
      }
    });
  }

  function renderAllTimeSlots() {
    renderTimeSlots(els.morningSlots, periodHours.Morning);
    renderTimeSlots(els.afternoonSlots, periodHours.Afternoon);
    renderTimeSlots(els.eveningSlots, periodHours.Evening);
  }

  function selectTime(label) {
    state.selectedTime = label;
    renderAllTimeSlots();
    if (els.toDetailsBtn) els.toDetailsBtn.disabled = false;
    updateSummary();
  }

  function buildDateStrip(baseDate) {
    if (!els.dateStrip) return;
    els.dateStrip.innerHTML = '';
    const start = new Date(baseDate);
    start.setHours(0, 0, 0, 0);

    for (let i = 0; i < 7; i += 1) {
      const d = new Date(start);
      d.setDate(start.getDate() + i);
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'req-date-btn';
      btn.innerHTML = `<span>${formatShortDate(d)}</span><strong>${d.getDate()}</strong>`;
      btn.addEventListener('click', () => {
        state.selectedDate = d;
        els.dateStrip.querySelectorAll('.req-date-btn').forEach((b) => b.classList.remove('is-active'));
        btn.classList.add('is-active');
        updateSummary();
      });
      if (i === 0) {
        state.selectedDate = d;
        btn.classList.add('is-active');
      }
      els.dateStrip.appendChild(btn);
    }
  }

  function filterTimeGroups() {
    const pref = state.preferredTime || 'Anytime';
    document.querySelectorAll('.req-time-group').forEach((group) => {
      const period = group.dataset.period;
      if (pref === 'Anytime') {
        group.hidden = false;
        return;
      }
      group.hidden = period !== pref;
    });
  }

  function updateSummary() {
    if (!els.summary) return;
    const dateStr = state.selectedDate ? formatDisplayDate(state.selectedDate) : '—';
    els.summary.innerHTML = `
      <dl>
        <div><dt>Area</dt><dd>${escapeHtml(state.townName || '—')}</dd></div>
        <div><dt>Sport</dt><dd>${escapeHtml(state.sport)}</dd></div>
        <div><dt>Date</dt><dd>${escapeHtml(dateStr)}</dd></div>
        <div><dt>Time window</dt><dd>${escapeHtml(WINDOW_LABELS[state.preferredTime] || '—')}</dd></div>
        <div><dt>Preferred start</dt><dd>${escapeHtml(state.selectedTime || '—')}</dd></div>
      </dl>
    `;
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function formatRemaining(seconds) {
    const s = Math.max(0, Math.floor(seconds));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    const r = s % 60;
    if (d > 0) return `${d}d ${h}h`;
    if (h > 0) return `${h}h ${String(m).padStart(2, '0')}m`;
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`;
  }

  function startCutoffCountdown(expiresAt) {
    if (countdownTimer) clearInterval(countdownTimer);

    const tick = () => {
      const remaining = Math.max(0, Math.floor((expiresAt - Date.now()) / 1000));
      if (els.countdownDisplay) els.countdownDisplay.textContent = formatRemaining(remaining);
      if (remaining <= 0) {
        clearInterval(countdownTimer);
        if (els.countdownDisplay) els.countdownDisplay.textContent = '00:00';
        if (els.countdownHint) els.countdownHint.textContent = 'Cutoff passed — this request is no longer open for coaches';
      }
    };

    tick();
    countdownTimer = setInterval(tick, 1000);
  }

  function selectedCoachCheckboxes() {
    return [...document.querySelectorAll('#reqCoachMultiWrap input[type="checkbox"]:checked')];
  }

  function syncCoachSelectionFromUi() {
    const modeEl = document.getElementById('reqCoachMode');
    const mode = modeEl?.value || state.coachMode || 'any';
    state.coachMode = mode;
    if (mode === 'locked') {
      const id = Number(document.getElementById('reqRequestedCoachId')?.value || 0);
      state.requestedCoachIds = id ? [id] : [];
      state.requestedCoachId = id ? String(id) : '';
      return;
    }
    if (mode === 'select') {
      const ids = selectedCoachCheckboxes().map((box) => Number(box.value)).filter(Boolean);
      state.requestedCoachIds = ids;
      state.requestedCoachId = ids[0] ? String(ids[0]) : '';
      const hidden = document.getElementById('reqRequestedCoachId');
      if (hidden) hidden.value = state.requestedCoachId;
      return;
    }
    state.requestedCoachIds = [];
    state.requestedCoachId = '';
    const hidden = document.getElementById('reqRequestedCoachId');
    if (hidden) hidden.value = '';
  }

  function selectedCoachMeta() {
    const el = document.getElementById('reqRequestedCoachId');
    if (!el) return {};
    if (state.coachMode === 'select') {
      const first = selectedCoachCheckboxes()[0];
      if (!first) return {};
      return {
        rate: Number(first.dataset.coachRate || 0),
        ages: first.dataset.coachAges || '',
        specialty: first.dataset.coachSpecialty || '',
        townIds: (first.dataset.townIds || '').split(',').filter(Boolean),
      };
    }
    if (el.tagName === 'SELECT') {
      const opt = el.selectedOptions?.[0];
      return {
        rate: Number(opt?.dataset.coachRate || 0),
        ages: opt?.dataset.coachAges || '',
        specialty: opt?.dataset.coachSpecialty || '',
        townIds: (opt?.dataset.townIds || '').split(',').filter(Boolean),
      };
    }
    return {
      rate: Number(el.dataset.coachRate || 0),
      ages: el.dataset.coachAges || '',
      specialty: el.dataset.coachSpecialty || '',
      townIds: (el.dataset.townIds || '').split(',').filter(Boolean),
    };
  }

  // Suggest the smallest "Up to $X" option that covers the coach's rate.
  function budgetFromRate(rate) {
    if (!rate) return '';
    const preset = [25, 30, 40, 50].find((max) => rate <= max);
    return preset ? `Up to $${preset} / player` : '';
  }

  // Max budget: preset "Up to $X / player", or the custom amount as the same format.
  function readBudget() {
    const select = document.getElementById('reqPriceRange');
    if (!select || select.value !== 'custom') return select?.value || '';
    const amount = Math.round(Number(document.getElementById('reqBudgetCustom')?.value || 0));
    return amount > 0 ? `Up to $${amount} / player` : '';
  }

  function syncBudgetCustom() {
    const select = document.getElementById('reqPriceRange');
    const wrap = document.getElementById('reqBudgetCustomWrap');
    if (wrap) wrap.hidden = select?.value !== 'custom';
  }

  // Age groups (optional, multi-select) → hidden field "U11, U12".
  function syncAgeGroups() {
    const hidden = document.getElementById('reqAgeRange');
    if (!hidden) return;
    hidden.value = [...document.querySelectorAll('#reqAgeGroups input:checked')].map((i) => i.value).join(', ');
  }

  function applyDetailsFromPreviousSteps() {
    const meta = selectedCoachMeta();
    const priceEl = document.getElementById('reqPriceRange');
    const typeEl = document.getElementById('reqSessionType');

    // Ages are optional and picked by the parent — no guessing from the coach's range.
    if (priceEl && !priceEl.value) {
      const mapped = budgetFromRate(meta.rate);
      if (mapped) priceEl.value = mapped;
    }
    syncBudgetCustom();
    if (typeEl && !typeEl.value && /1-on-1|private/i.test(meta.specialty || '')) {
      typeEl.value = 'Private 1-on-1 Session';
    }
  }

  function matchSelectValue(select, wanted) {
    if (!select || !wanted) return false;
    const want = String(wanted).trim().toLowerCase();
    const hit = [...select.options].find((option) => (
      option.value.toLowerCase() === want || option.text.trim().toLowerCase() === want
    ));
    if (!hit) return false;
    select.value = hit.value;
    return true;
  }

  function applySearchPrefill() {
    const query = new URLSearchParams(window.location.search);
    const draft = window.CoachNowSearch?.read() || {};
    const date = query.get('date') || draft.date || '';
    const sport = query.get('sport') || draft.sport || draft.sportSlug || '';
    const session = query.get('session') || draft.session || '';
    const location = String(query.get('location') || draft.location || '').trim().toLowerCase();

    if (date && els.dateInput) {
      els.dateInput.value = date;
      state.date = date;
      const parsed = new Date(`${date}T12:00:00`);
      if (!Number.isNaN(parsed.getTime())) {
        state.selectedDate = parsed;
        buildDateStrip(parsed);
      }
    }

    const sportEl = document.getElementById('reqSport');
    if (sportEl && sport) {
      matchSelectValue(sportEl, sport) || matchSelectValue(sportEl, String(sport).replace(/-/g, ' '));
    }

    // "Temecula" or "Temecula, CA" from a search puts that area first.
    const town = location
      ? [...els.areaCards].find((card) => location.startsWith((card.dataset.townName || '').toLowerCase()))
      : null;
    if (town && !state.preferredTownIds.includes(town.dataset.townId)) {
      state.preferredTownIds.unshift(town.dataset.townId);
    }

    const typeEl = document.getElementById('reqSessionType');
    if (typeEl && session && !typeEl.value) {
      const mapped = {
        '1on1': 'Private 1-on-1 Session',
        group: 'Skills Training — Group Session',
        camp: 'Small-Sided Games — Group Session',
      }[session] || session;
      matchSelectValue(typeEl, mapped);
    }
  }

  function playersLabel() {
    if (state.minPlayers && state.maxPlayers) return `${state.minPlayers}–${state.maxPlayers}`;
    if (state.minPlayers) return `${state.minPlayers}+`;
    if (state.maxPlayers) return `Up to ${state.maxPlayers}`;
    return '';
  }

  function renderLiveSummary() {
    if (!els.liveSummary) return;
    const dateStr = state.selectedDate ? formatDisplayDate(state.selectedDate) : state.date;
    const extra = [];
    extra.push(`<div><dt>Area</dt><dd>${escapeHtml(state.townName)} · the coach confirms the field</dd></div>`);
    extra.push(`<div><dt>Date</dt><dd>${escapeHtml(dateStr)}</dd></div>`);
    extra.push(`<div><dt>Time</dt><dd>${escapeHtml(WINDOW_LABELS[state.preferredTime] || '')}, preferred start ${escapeHtml(state.selectedTime)}</dd></div>`);
    extra.push(`<div><dt>Session</dt><dd>${escapeHtml(state.sessionType)}</dd></div>`);
    extra.push(`<div><dt>Age groups</dt><dd>${escapeHtml(state.ageRange || 'Any age')}</dd></div>`);
    extra.push(`<div><dt>Budget / player</dt><dd>${escapeHtml(state.priceRange || 'No preference')}</dd></div>`);
    if (playersLabel()) extra.push(`<div><dt>Players</dt><dd>${escapeHtml(playersLabel())}</dd></div>`);
    if (state.playerLevel) extra.push(`<div><dt>Level</dt><dd>${escapeHtml(state.playerLevel)}</dd></div>`);
    extra.push('<div><dt>Payment</dt><dd>Arranged directly with your coach</dd></div>');
    els.liveSummary.innerHTML = extra.join('');
  }

  function cutoffFromPreset(kind) {
    const now = new Date();
    if (kind === 'anytime') return null;
    if (kind === '2h') return new Date(now.getTime() + 2 * 60 * 60 * 1000);
    if (kind === 'tonight') {
      const d = new Date();
      d.setHours(20, 0, 0, 0);
      if (d <= now) d.setDate(d.getDate() + 1);
      return d;
    }
    if (kind === 'tomorrow') {
      const d = new Date();
      d.setDate(d.getDate() + 1);
      d.setHours(10, 0, 0, 0);
      return d;
    }
    return now;
  }

  function syncKnowByBounds() {
    if (!els.knowByInput) return;
    const now = new Date();
    els.knowByInput.min = toDateTimeLocal(now);
    const session = sessionDateTime();
    if (session) {
      const max = new Date(session.getTime() - CUTOFF_MS);
      if (max > now) els.knowByInput.max = toDateTimeLocal(max);
      else els.knowByInput.removeAttribute('max');
    }
  }

  function applyKnowBy(date, preset) {
    state.knowByAt = date;
    if (els.knowByInput) {
      els.knowByInput.value = date ? toDateTimeLocal(date) : '';
      els.knowByInput.required = false;
    }
    const wrap = document.getElementById('reqKnowByWrap');
    if (wrap) wrap.hidden = preset === 'anytime';
    document.querySelectorAll('#reqKnowByPresets .req-chip').forEach((chip) => {
      chip.classList.toggle('is-active', chip.dataset.knowBy === preset);
    });
  }

  function readStoredRequests() {
    return [];
  }

  function writeStoredRequests() {}

  function updateStoredRequest() {}

  function contactHtml(contact) {
    const phone = String(contact.phone || '').replace(/[^0-9+]/g, '');
    const lines = [];
    const buttons = [];
    if (contact.email) {
      buttons.push(`<a class="msg-coach__btn msg-coach__btn--primary" href="mailto:${escapeHtml(contact.email)}?subject=${encodeURIComponent('CoachNear session')}">Message Coach</a>`);
    }
    if (phone) {
      buttons.push(`<a class="msg-coach__btn${contact.email ? '' : ' msg-coach__btn--primary'}" href="sms:${escapeHtml(phone)}">${contact.email ? 'Text' : 'Message Coach'}</a>`);
      buttons.push(`<a class="msg-coach__btn" href="tel:${escapeHtml(phone)}">Call</a>`);
    }
    lines.push(`<p class="msg-coach__line"><strong>${escapeHtml(contact.name || 'Your coach')}</strong></p>`);
    if (contact.email) lines.push(`<p class="msg-coach__line">${escapeHtml(contact.email)}</p>`);
    if (phone) lines.push(`<p class="msg-coach__line">${escapeHtml(contact.phone)}</p>`);
    if (contact.payment_note) {
      lines.push(`<p class="msg-coach__line msg-coach__pay"><strong>How to pay:</strong> ${escapeHtml(contact.payment_note)}</p>`);
    }
    return `<div class="msg-coach"><div class="msg-coach__actions">${buttons.join('')}</div>${lines.join('')}</div>`;
  }

  function showRequestState(status, match) {
    const accepted = ['hosted', 'accepted', 'awaiting_deposit', 'confirmed'].includes(status);
    const confirmed = match?.my_place === 'confirmed';
    const liveStatus = document.querySelector('.req-live-card__status');

    if (els.waitingCoach) els.waitingCoach.hidden = accepted;
    if (els.coachAccepted) els.coachAccepted.hidden = !accepted;
    if (liveStatus) {
      const label = confirmed ? 'Confirmed' : (accepted ? 'Accepted · Arrange payment' : 'Open');
      liveStatus.innerHTML = `<span class="req-pulse"></span> ${label}`;
    }
    const pageTitle = document.getElementById('reqSuccessTitle');
    if (pageTitle) pageTitle.textContent = accepted ? 'A coach accepted your request' : 'Your request is live';
    if (!accepted) return;

    const lead = document.getElementById('reqSuccessLead');
    if (lead) lead.textContent = confirmed ? 'You’re all set for this session.' : 'Your next step is below.';

    const countdown = document.getElementById('reqAcceptCountdown');
    if (countdown) countdown.hidden = true;
    if (countdownTimer) clearInterval(countdownTimer);

    if (els.acceptedTitle) els.acceptedTitle.textContent = confirmed ? 'You’re confirmed' : 'Arrange payment';
    if (els.acceptedText) {
      const price = match?.price_label ? `Session price: ${match.price_label}. ` : '';
      els.acceptedText.textContent = confirmed
        ? `${price}Your place is confirmed.`
        : `${price}Contact your coach to arrange payment. They’ll confirm your place once your deposit is received.`;
    }
    if (els.coachContact && match?.coach_contact) {
      const html = contactHtml(match.coach_contact);
      // This runs on a timer, so only redraw when something changed.
      if (els.coachContact.innerHTML !== html) els.coachContact.innerHTML = html;
    }
  }

  function sessionDateIso() {
    if (state.selectedDate instanceof Date && !Number.isNaN(state.selectedDate.getTime())) {
      const y = state.selectedDate.getFullYear();
      const m = String(state.selectedDate.getMonth() + 1).padStart(2, '0');
      const d = String(state.selectedDate.getDate()).padStart(2, '0');
      return `${y}-${m}-${d}`;
    }
    return state.date || '';
  }

  function syncLiveRequestStatus() {
    if (!state.requestId) return;
    apiFetch(`/api/session-requests/${encodeURIComponent(state.requestId)}`)
      .then((payload) => {
        const match = payload.data;
        if (!match) return;
        showRequestState(match.status, match);
      })
      .catch(() => {});
  }

  function resetFlow() {
    if (countdownTimer) clearInterval(countdownTimer);
    state.selectedTime = '';
    state.selectedDate = null;
    state.knowByAt = null;
    state.requestId = '';
    state.minPlayers = '';
    state.maxPlayers = '';
    state.playerLevel = '';
    if (els.form1) els.form1.reset();
    if (els.form4) els.form4.reset();
    if (els.toDetailsBtn) els.toDetailsBtn.disabled = true;
    showRequestState('', null);
    const countdown = document.getElementById('reqAcceptCountdown');
    if (countdown) countdown.hidden = false;
    document.querySelectorAll('#reqKnowByPresets .req-chip').forEach((chip) => chip.classList.remove('is-active'));
    setMinDate();
    goToStep(1);
  }

  if (els.form1) {
    els.form1.addEventListener('submit', (event) => {
      event.preventDefault();
      if (!els.form1.checkValidity()) {
        els.form1.reportValidity();
        return;
      }

      state.sport = document.getElementById('reqSport')?.value || '';
      state.date = els.dateInput?.value || '';
      state.preferredTime = document.getElementById('reqPreferredTime')?.value || '';

      if (!state.sport || !state.date || !state.preferredTime) {
        notify('Choose a sport, date, and preferred time before continuing.', 'Missing details');
        return;
      }

      syncCoachSelectionFromUi();
      if (state.coachMode === 'select' && state.requestedCoachIds.length === 0) {
        notify('Select at least one coach, or switch to Any Available Coach.', 'Choose coaches');
        return;
      }
      // A chosen coach's areas come first, after the family's own.
      const coachTowns = selectedCoachMeta().townIds || [];
      coachTowns.forEach((id) => {
        if (!state.preferredTownIds.includes(id)) state.preferredTownIds.push(id);
      });

      const base = state.date ? new Date(`${state.date}T12:00:00`) : new Date();
      buildDateStrip(base);
      filterTimeGroups();
      if (els.windowLabel) els.windowLabel.textContent = WINDOW_LABELS[state.preferredTime] || '';
      orderAreas();
      goToStep(2);
    });
  }

  els.areaCards.forEach((card) => {
    const select = () => {
      state.townId = card.dataset.townId || '';
      state.townName = card.dataset.townName || '';
      if (els.areaLabel) els.areaLabel.textContent = state.townName;
      els.areaCards.forEach((c) => c.classList.toggle('is-selected', c === card));
      state.selectedTime = '';
      openHour = null;
      renderAllTimeSlots();
      filterTimeGroups();
      if (els.toDetailsBtn) els.toDetailsBtn.disabled = true;
      updateSummary();
      goToStep(3);
    };
    card.addEventListener('click', select);
  });

  if (els.toDetailsBtn) {
    els.toDetailsBtn.addEventListener('click', () => {
      if (!state.selectedTime) return;
      updateSummary();
      applyDetailsFromPreviousSteps();
      syncKnowByBounds();
      goToStep(4);
    });
  }

  document.querySelectorAll('#reqCoachModeChips .req-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      const mode = chip.dataset.coachMode || 'any';
      const modeEl = document.getElementById('reqCoachMode');
      if (modeEl) modeEl.value = mode;
      state.coachMode = mode;
      document.querySelectorAll('#reqCoachModeChips .req-chip').forEach((c) => {
        c.classList.toggle('is-active', c.dataset.coachMode === mode);
      });
      const wrap = document.getElementById('reqCoachMultiWrap');
      if (wrap) wrap.hidden = mode !== 'select';
      const hint = document.getElementById('reqCoachHint');
      if (hint) {
        hint.textContent = mode === 'select'
          ? 'Only the coaches you check will receive this request.'
          : 'Any Available Coach sends this to all eligible coaches.';
      }
      syncCoachSelectionFromUi();
    });
  });

  document.querySelectorAll('#reqCoachMultiWrap input[type="checkbox"]').forEach((box) => {
    box.addEventListener('change', syncCoachSelectionFromUi);
  });

  document.querySelectorAll('#reqKnowByPresets .req-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      applyKnowBy(cutoffFromPreset(chip.dataset.knowBy), chip.dataset.knowBy);
    });
  });

  // Default Need to Know By = Anytime
  applyKnowBy(null, 'anytime');

  els.knowByInput?.addEventListener('change', () => {
    document.querySelectorAll('#reqKnowByPresets .req-chip').forEach((chip) => chip.classList.remove('is-active'));
    if (els.knowByInput.value) {
      state.knowByAt = new Date(els.knowByInput.value);
      const wrap = document.getElementById('reqKnowByWrap');
      if (wrap) wrap.hidden = false;
    } else {
      state.knowByAt = null;
      applyKnowBy(null, 'anytime');
    }
  });

  if (els.form4) {
    ['reqPriceRange', 'reqSessionType'].forEach((id) => {
      document.getElementById(id)?.addEventListener('change', updateSummary);
    });
    document.getElementById('reqPriceRange')?.addEventListener('change', syncBudgetCustom);
    document.getElementById('reqBudgetCustom')?.addEventListener('input', updateSummary);
    document.querySelectorAll('#reqAgeGroups input').forEach((box) => {
      box.addEventListener('change', () => {
        syncAgeGroups();
        updateSummary();
      });
    });
    els.form4.addEventListener('reset', () => setTimeout(() => {
      syncAgeGroups();
      syncBudgetCustom();
    }, 0));

    els.form4.addEventListener('submit', (event) => {
      event.preventDefault();
      if (!els.form4.checkValidity()) {
        els.form4.reportValidity();
        return;
      }

      const minPlayers = document.getElementById('reqMinPlayers')?.value || '';
      const maxPlayers = document.getElementById('reqMaxPlayers')?.value || '';
      if (minPlayers && maxPlayers && Number(minPlayers) > Number(maxPlayers)) {
        document.getElementById('reqMaxPlayers')?.setCustomValidity('Max players must be greater than or equal to min players.');
        els.form4.reportValidity();
        document.getElementById('reqMaxPlayers')?.setCustomValidity('');
        return;
      }

      const knowByValue = els.knowByInput?.value;
      let knowByAt = null;
      if (knowByValue) {
        knowByAt = new Date(knowByValue);
        const now = Date.now();
        const session = sessionDateTime();
        if (knowByAt.getTime() <= now) {
          els.knowByInput?.setCustomValidity('Choose a cutoff in the future.');
          els.form4.reportValidity();
          els.knowByInput?.setCustomValidity('');
          return;
        }
        if (session && knowByAt.getTime() >= session.getTime()) {
          els.knowByInput?.setCustomValidity('Need-to-know-by must be before the session starts.');
          els.form4.reportValidity();
          els.knowByInput?.setCustomValidity('');
          return;
        }
      }

      syncAgeGroups();
      if (document.getElementById('reqPriceRange')?.value === 'custom' && !readBudget()) {
        const custom = document.getElementById('reqBudgetCustom');
        custom?.setCustomValidity('Enter your max budget per player, or choose No preference.');
        custom?.reportValidity();
        custom?.setCustomValidity('');
        return;
      }
      state.ageRange = document.getElementById('reqAgeRange')?.value || '';
      state.priceRange = readBudget();
      state.sessionType = document.getElementById('reqSessionType')?.value || '';
      state.knowByAt = knowByAt;
      state.minPlayers = minPlayers;
      state.maxPlayers = maxPlayers;
      state.playerLevel = document.getElementById('reqPlayerLevel')?.value || '';
      state.notes = document.getElementById('reqNotes')?.value.trim() || '';

      publishRequest();
    });
  }

  async function publishRequest() {
    // Re-read in case the hidden field was rendered after init.
    syncCoachSelectionFromUi();

    window.CoachNowBusy?.setBusy(els.submitBtn, { label: 'Publishing…' });
    try {
      const payload = await apiFetch('/api/session-requests', {
        method: 'POST',
        body: JSON.stringify({
          town_id: state.townId ? Number(state.townId) : null,
          location_name: state.townName,
          session_date: sessionDateIso(),
          session_time: state.selectedTime || null,
          time_window: state.preferredTime || null,
          session_type: state.sessionType,
          sport: state.sport || '',
          age_range: state.ageRange || null,
          price_range: state.priceRange || null,
          player_level: state.playerLevel || null,
          notes: state.notes || null,
          min_players: state.minPlayers ? Number(state.minPlayers) : null,
          max_players: state.maxPlayers ? Number(state.maxPlayers) : null,
          know_by_at: state.knowByAt ? state.knowByAt.toISOString() : null,
          phone: els.phoneInput?.value.trim() || null,
          requested_coach_id: state.requestedCoachIds[0] || null,
          requested_coach_ids: state.requestedCoachIds.length ? state.requestedCoachIds : [],
        }),
      });

      const request = payload.data;
      state.requestId = request.id;
      if (els.requestId) els.requestId.textContent = `#${request.id}`;

      renderLiveSummary();
      const successLead = document.getElementById('reqSuccessLead');
      if (successLead) {
        const invitedCount = (request.invited_coach_ids || state.requestedCoachIds || []).length;
        successLead.textContent = invitedCount > 1
          ? `${invitedCount} selected coaches have been notified. You’ll get an update as soon as one accepts.`
          : (request.requested_coach
            ? `${request.requested_coach} has been notified. You’ll get an update as soon as they accept.`
            : 'Nearby coaches have been notified. The first coach to accept hosts this session.');
      }
      if (els.countdownHint) {
        // The server's deadline is in the coach's time zone, so it stays right in any browser.
        const serverDeadline = Number(request.acceptExpiresAt) || 0;
        if (state.knowByAt) {
          els.countdownHint.textContent = request.requested_coach
            ? `${request.requested_coach} can accept until ${formatKnowBy(state.knowByAt)}`
            : `Coaches can accept until ${formatKnowBy(state.knowByAt)}`;
          startCutoffCountdown(serverDeadline || state.knowByAt.getTime());
        } else {
          // "Anytime" = open until 1 hour before the session.
          const session = sessionDateTime();
          if (session) {
            const cutoff = new Date(session.getTime() - CUTOFF_MS);
            els.countdownHint.textContent = `Coaches can accept until ${formatKnowBy(cutoff)} (1 hour before the session)`;
            startCutoffCountdown(serverDeadline || cutoff.getTime());
          } else {
            els.countdownHint.textContent = 'Coaches can accept until 1 hour before the session.';
          }
        }
      }
      showRequestState('open', request);
      goToStep(5);
    } catch (error) {
      window.CoachNowBusy?.clearBusy(els.submitBtn);
      const overlap = /overlap|already have|not free|only available coach/i.test(error.message || '');
      await notify(error.message || 'Could not send your request.', overlap ? 'That time is taken' : 'Request failed');
    } finally {
      window.CoachNowBusy?.clearBusy(els.submitBtn);
    }
  }

  document.querySelectorAll('[data-go-step]').forEach((btn) => {
    btn.addEventListener('click', () => {
      goToStep(Number(btn.dataset.goStep));
    });
  });

  if (els.startAnother) {
    els.startAnother.addEventListener('click', resetFlow);
  }

  setInterval(syncLiveRequestStatus, 2500);

  renderAllTimeSlots();
  setMinDate();
  applySearchPrefill();

  els.steps.forEach((section) => {
    const active = Number(section.dataset.step) === 1;
    section.hidden = !active;
    section.classList.toggle('is-active', active);
  });
})();
