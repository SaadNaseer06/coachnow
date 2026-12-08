{{-- Founding Coach badge (admin gives it: Coaches > Founding). Same look on every page; index.js copies it for home page cards. --}}
<span {{ $attributes->merge(['class' => 'founding-badge']) }} data-founding-coach>
  <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2.4 2.9 5.88 6.49.94-4.7 4.58 1.11 6.47L12 17.22l-5.8 3.05 1.11-6.47-4.7-4.58 6.49-.94L12 2.4Z"/></svg>
  Founding Coach
</span>
