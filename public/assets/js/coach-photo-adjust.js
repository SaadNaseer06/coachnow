/*
 * Coach profile: zoom and move the profile photo. Every preview frame (and the small card
 * preview at the top) shares one zoom + focus point, which is saved with the profile.
 * The maths matches public/assets/css/coach-photo.css.
 */
(function () {
  const panel = document.querySelector('[data-photo-adjust]');
  if (!panel) return;

  const frames = Array.from(document.querySelectorAll('[data-photo-adjust-frame]'));
  const zoomInput = panel.querySelector('[data-photo-zoom]');
  const resetBtn = panel.querySelector('[data-photo-reset]');
  const fileInput = document.getElementById('coachPhotoInput');
  const removeBox = document.querySelector('[data-photo-remove]');
  const field = (name) => panel.querySelector(`[data-photo-field="${name}"]`);
  const minZoom = Number(zoomInput?.min || 0.3);
  const maxZoom = Number(zoomInput?.max || 3);
  const defaults = {
    zoom: 1,
    x: Number(panel.dataset.defaultX || 50) / 100,
    y: Number(panel.dataset.defaultY || 25) / 100,
  };

  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
  const firstVar = (name, fallback) => {
    const raw = frames[0] ? getComputedStyle(frames[0]).getPropertyValue(name) : '';
    const value = parseFloat(raw);
    return Number.isFinite(value) ? value : fallback;
  };

  const state = {
    ratio: firstVar('--photo-ratio', 1),
    zoom: clamp(Number(field('zoom')?.value || 1), minZoom, maxZoom),
    x: clamp(Number(field('x')?.value ?? 50) / 100, 0, 1),
    y: clamp(Number(field('y')?.value ?? 25) / 100, 0, 1),
  };

  const render = () => {
    frames.forEach((frame) => {
      frame.style.setProperty('--photo-ratio', String(state.ratio));
      frame.style.setProperty('--photo-zoom', String(state.zoom));
      frame.style.setProperty('--photo-x', String(state.x));
      frame.style.setProperty('--photo-y', String(state.y));
    });
    if (zoomInput) zoomInput.value = String(state.zoom);
    if (field('zoom')) field('zoom').value = state.zoom.toFixed(2);
    if (field('x')) field('x').value = (state.x * 100).toFixed(2);
    if (field('y')) field('y').value = (state.y * 100).toFixed(2);
  };

  // Rendered photo size inside a frame, same rule as the CSS.
  const photoBox = (frame) => {
    const W = frame.clientWidth;
    const H = frame.clientHeight;
    const cover = Math.max(W, H * state.ratio);
    const contain = Math.min(W, H * state.ratio);
    const w = Math.max(contain, cover * state.zoom);
    return { W, H, w, h: w / state.ratio };
  };

  // Move the photo by (dx, dy) pixels inside the given frame.
  const nudge = (frame, dx, dy) => {
    const { W, H, w, h } = photoBox(frame);
    if (Math.abs(W - w) > 0.5) state.x = clamp(state.x + dx / (W - w), 0, 1);
    if (Math.abs(H - h) > 0.5) state.y = clamp(state.y + dy / (H - h), 0, 1);
    render();
  };

  frames.forEach((frame) => {
    frame.classList.add('is-adjustable');
    let last = null;

    frame.addEventListener('pointerdown', (event) => {
      if (event.button !== undefined && event.button !== 0) return;
      last = { x: event.clientX, y: event.clientY };
      frame.setPointerCapture?.(event.pointerId);
      frame.classList.add('is-dragging');
      event.preventDefault();
    });
    frame.addEventListener('pointermove', (event) => {
      if (!last) return;
      nudge(frame, event.clientX - last.x, event.clientY - last.y);
      last = { x: event.clientX, y: event.clientY };
    });
    const stop = () => {
      last = null;
      frame.classList.remove('is-dragging');
    };
    frame.addEventListener('pointerup', stop);
    frame.addEventListener('pointercancel', stop);
    frame.addEventListener('lostpointercapture', stop);

    frame.addEventListener('keydown', (event) => {
      const step = event.shiftKey ? 20 : 6;
      const moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
      const move = moves[event.key];
      if (!move) return;
      event.preventDefault();
      nudge(frame, move[0], move[1]);
    });
  });

  zoomInput?.addEventListener('input', () => {
    state.zoom = clamp(Number(zoomInput.value), minZoom, maxZoom);
    render();
  });

  resetBtn?.addEventListener('click', () => {
    Object.assign(state, { zoom: defaults.zoom, x: defaults.x, y: defaults.y });
    render();
  });

  // A newly chosen photo: show it in every frame, measure it, start from the default framing.
  fileInput?.addEventListener('change', () => {
    const file = fileInput.files && fileInput.files[0];
    if (!file) return;
    const url = URL.createObjectURL(file);
    const probe = new Image();
    probe.onload = () => {
      if (probe.naturalWidth > 0 && probe.naturalHeight > 0) {
        state.ratio = probe.naturalWidth / probe.naturalHeight;
      }
      Object.assign(state, { zoom: defaults.zoom, x: defaults.x, y: defaults.y });
      frames.forEach((frame) => frame.querySelectorAll('img').forEach((img) => { img.src = url; }));
      if (removeBox) removeBox.checked = false;
      panel.hidden = false;
      render();
    };
    probe.src = url;
  });

  removeBox?.addEventListener('change', () => {
    panel.hidden = removeBox.checked;
  });

  render();
})();
