{{-- Give a free membership for a set time or for life (admin Athletes and Coaches lists). --}}
<form method="POST" action="{{ $action }}" class="admin-comp-form">
  @csrf
  <select class="admin-select admin-select-sm" name="duration" aria-label="How long">
    <option value="1">1 month</option>
    <option value="3">3 months</option>
    <option value="6">6 months</option>
    <option value="12">1 year</option>
    <option value="lifetime" selected>Lifetime</option>
  </select>
  <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm" style="white-space:nowrap" data-loading-text="Saving…">{{ $label }}</button>
</form>
