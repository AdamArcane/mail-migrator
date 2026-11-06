@extends('migration-layout')
@section('title', 'Migration operator')
@section('content')
<h1>Migration operator</h1>
<p>Create Google test invites and manually start copies of <code>Arcane-IMAP-Test</code>.</p>
@if ($enabled)
    <form method="post" action="{{ route('operator.create', absolute: false) }}">
        @csrf
        <label for="migration-name">Migration name</label>
        <input id="migration-name" name="name" type="text" required maxlength="120" value="{{ old('name') }}" placeholder="e.g. Adam Test · Google test copy">
        @error('name')
            <p role="alert">{{ $message }}</p>
        @enderror
        <p><button>Create Google test invitation</button></p>
    </form>
@else
    <p>Google OAuth and manual start must be configured to create invitations.</p>
@endif
<h2>Recent requests</h2>
<p>Request status updates every five seconds while this tab is visible.</p>
<div class="table-wrap">
<table>
    <thead><tr><th>Request</th><th>Status</th><th>Test results</th><th>Action</th></tr></thead>
    <tbody id="operator-requests">
    @forelse ($jobs as $job)
        @php
            $active = \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture();
            $fresh = $job->google_token_expires_at && \Illuminate\Support\Carbon::parse($job->google_token_expires_at)->gt(now()->addMinutes(5));
        @endphp
        <tr>
            <td>
                @if ($job->name)<strong>{{ $job->name }}</strong><br>@endif
                <code>{{ $job->id }}</code>
            </td>
            <td>{{ $active ? str_replace('_', ' ', $job->status) : 'expired or revoked' }}</td>
            <td>
                @if ($job->test_rerun_copied !== null)
                    <div>{{ number_format($job->test_messages_copied) }} copied · {{ number_format($job->test_messages_skipped) }} skipped</div>
                    @if ($job->status === 'test_succeeded')
                        <div>Rerun added no duplicates (0 copied)</div>
                    @else
                        <div>Rerun copied {{ number_format($job->test_rerun_copied) }} · duplicate check failed</div>
                    @endif
                @elseif ($job->status === 'test_succeeded')
                    Counts unavailable
                @else
                    —
                @endif
            </td>
            <td>
                @if ($active && $job->has_operator_links)
                    <div><a href="{{ route('operator.links', ['id' => $job->id], false) }}">View links</a></div>
                @endif
                @if ($enabled && $active && $job->status === 'awaiting_start' && $fresh)
                    <form method="post" action="{{ route('operator.start', ['id' => $job->id], false) }}">
                        @csrf
                        <button>Start test copy</button>
                    </form>
                @elseif ($active && $job->status === 'awaiting_start')
                    Fresh consent needed
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="4">No Google test requests yet.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
<script src="/operator-status.js" defer></script>
@endsection
