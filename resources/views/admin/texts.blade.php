@extends('layouts.admin')

@section('title', 'Texts · Admin')
@section('page_title', 'Texts')
@section('page_subtitle', 'Booking text alerts sent to Family members who opted in')

@section('content')
<div class="admin-card mb-5">
  <div class="p-5 text-[13px] leading-[1.65] text-zinc-600">
    @if ($driver === 'twilio')
      <p><span class="admin-badge {{ $configured ? 'admin-badge-green' : 'admin-badge-red' }}">{{ $configured ? 'Live' : 'Twilio keys missing' }}</span>
        Texts are sent through Twilio.</p>
    @else
      <p><span class="admin-badge admin-badge-amber">Test mode</span>
        Texts are recorded below but not sent. They go out once the Twilio number is verified and switched on.</p>
    @endif
    <p class="mt-2">{{ $optedIn }} {{ $optedIn === 1 ? 'person has' : 'people have' }} turned texts on. Coach texts are {{ $coachTexts ? 'on' : 'off' }}.</p>
  </div>
</div>

<div class="admin-card">
  <div class="admin-table-wrap">
    <table class="admin-table">
      <thead>
        <tr>
          <th>To</th>
          <th>Type</th>
          <th>Message</th>
          <th>Status</th>
          <th>When</th>
        </tr>
      </thead>
      <tbody>
        @forelse ($texts as $text)
          <tr>
            <td>
              <strong>{{ $text->user?->name ?? 'Test' }}</strong>
              <span class="block text-[12px] text-zinc-500">{{ $text->maskedTo() }}</span>
            </td>
            <td>{{ \Illuminate\Support\Str::headline($text->kind) }}</td>
            <td class="max-w-[380px] whitespace-normal">{{ $text->body }}</td>
            <td>
              @php($badge = ['sent' => 'admin-badge-green', 'failed' => 'admin-badge-red'][$text->status] ?? 'admin-badge-amber')
              <span class="admin-badge {{ $badge }}">{{ $text->status === 'logged' ? 'Test only' : ucfirst($text->status) }}</span>
              @if ($text->error)
                <span class="block text-[12px] text-zinc-500 mt-1">{{ $text->error }}</span>
              @endif
            </td>
            <td>{{ $text->created_at?->format('M j, g:ia') }}</td>
          </tr>
        @empty
          <tr>
            <td colspan="5" class="text-center text-zinc-500 py-8">No texts yet.</td>
          </tr>
        @endforelse
      </tbody>
    </table>
  </div>
  @include('partials.admin.pagination', ['paginator' => $texts])
</div>
@endsection
