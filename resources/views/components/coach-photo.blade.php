@props(['coach', 'alt' => null])
@php($frame = $coach->photoFrame())
{{-- A coach photo framed the way the coach set it (zoom + focus point) in a box of any shape. --}}
<div {{ $attributes->merge(['class' => 'coach-photo-frame']) }}
  style="--photo-ratio: {{ $frame['ratio'] }}; --photo-zoom: {{ $frame['zoom'] }}; --photo-x: {{ $frame['x'] / 100 }}; --photo-y: {{ $frame['y'] / 100 }};"
  data-coach-photo-frame>
  <img class="coach-photo-frame__fill" src="{{ $frame['url'] }}" alt="" aria-hidden="true" decoding="async">
  <img class="coach-photo-frame__img" src="{{ $frame['url'] }}" alt="{{ $alt ?? $coach->display_name }}" decoding="async">
</div>
