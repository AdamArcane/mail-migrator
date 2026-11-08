@extends('migration-layout')
@section('title', 'Migrations')
@section('body-class', 'operator-ui')
@section('content')
<div class="page-heading">
    <div>
        <h1>Migrations</h1>
        <p>Create invitations, track authorization, and start migrations.</p>
    </div>
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('admin.settings', absolute: false) }}">Admin settings</a>
        <a class="button button-secondary" href="{{ route('operator.destinations', absolute: false) }}">Destinations</a>
        @if ($enabled)
            <a class="button" href="{{ route('operator.new', absolute: false) }}">Create invitation</a>
        @endif
    </div>
</div>
@if (session('operator_notice'))
    <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
@endif
<section class="operator-card" aria-labelledby="requests-heading">
<div class="card-heading">
    <h2 id="requests-heading">Recent requests</h2>
    <span class="live-label">Updates automatically</span>
</div>
<div class="table-wrap">
<table class="requests-table" role="table" aria-labelledby="requests-heading">
    <thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col">Migration</th><th role="columnheader" scope="col">Status</th><th role="columnheader" scope="col">Results</th><th role="columnheader" scope="col">Actions</th></tr></thead>
    <tbody id="operator-requests" role="rowgroup">
    @forelse ($jobs as $job)
        @php
            $active = \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture();
            $fresh = \App\Support\SourceConnection::usable($job);
            [$label, $tone] = ! $active ? ['Expired or revoked', 'neutral'] : match ($job->status) {
                'awaiting_authorization' => ['Awaiting authorization', 'neutral'],
                'awaiting_start' => $fresh ? ['Ready for setup', 'ready'] : ['Authorization needed', 'attention'],
                'preflight_requested' => ['Preflight queued', 'progress'],
                'preflight_running' => ['Checking migration', 'progress'],
                'preflight_ready' => ['Review preflight', 'ready'],
                'preflight_failed' => ['Preflight needs review', 'attention'],
                'test_requested' => ['Queued', 'progress'],
                'test_running' => ['In progress', 'progress'],
                'test_succeeded' => ['Complete', 'ready'],
                'test_failed' => ['Needs review', 'attention'],
                'cancel_requested' => ['Stopping', 'progress'],
                'cancelled' => ['Cancelled', 'neutral'],
                default => ['Pending', 'neutral'],
            };
        @endphp
        <tr role="row">
            <td role="cell">
                <strong class="request-name">{{ $job->name ?: 'Unnamed migration' }}</strong>
                @if ($job->google_authorized_email)<span class="field-hint">{{ $job->google_authorized_email }}</span>@endif
                <code class="request-id">{{ $job->id }}</code>
            </td>
            <td role="cell"><span class="status-pill status-pill--{{ $tone }}">{{ $label }}</span></td>
            <td role="cell">
                @if ($job->test_rerun_copied !== null)
                    <div>{{ number_format($job->test_messages_copied) }} copied · {{ number_format($job->test_messages_skipped) }} skipped</div>
                    @if ($job->status === 'test_succeeded')
                        <div>Rerun added no duplicates (0 copied)</div>
                    @else
                        <div>Rerun copied {{ number_format($job->test_rerun_copied) }} · duplicate check failed</div>
                    @endif
                @elseif ($job->status === 'test_succeeded')
                    Counts unavailable
                @endif
                @if (in_array($job->status, ['test_failed', 'cancelled'], true))
                    <p class="field-hint">{{ (\App\Support\TestFailure::tryFrom($job->test_failure_reason ?? '') ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
                @elseif ($job->test_rerun_copied === null && $job->status !== 'test_succeeded')
                    <span class="no-results">—</span>
                @endif
            </td>
            <td role="cell"><div class="row-actions">
                @if ($active && $job->has_operator_links)
                    <a class="button button-secondary" href="{{ route('operator.links', ['id' => $job->id], false) }}">View links</a>
                @endif
                @if ($enabled && $active && $job->status === 'awaiting_start' && $fresh)
                    <a class="button" href="{{ route('operator.setup', ['id' => $job->id], false) }}">Set up migration</a>
                @else
                    <a class="button button-secondary" href="{{ route('operator.setup', ['id' => $job->id], false) }}">View details</a>
                @endif
                @if ($enabled && $active && ! $fresh && in_array($job->status, ['test_failed', 'cancelled'], true))
                    <form method="post" action="{{ route('operator.reauthorize', ['id' => $job->id], false) }}">
                        @csrf
                        <button type="submit">Request fresh authorization</button>
                    </form>
                @endif
            </div></td>
        </tr>
    @empty
        <tr role="row"><td role="cell" colspan="4">No migrations yet. Create an invitation to get started.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
</section>
<script src="/operator-status.js" defer></script>
@endsection
