@extends('migration-layout')
@section('title', 'Migrations')
@section('body-class', 'operator-ui')
@section('content')
<div class="page-heading">
    <div>
        <h1>Migrations</h1>
        <p>Create invitations, track authorization, and start migrations.</p>
    </div>
    @if ($enabled)
        <a class="button" href="{{ route('operator.new', absolute: false) }}">Create invitation</a>
    @endif
</div>
<section class="operator-card" aria-labelledby="requests-heading">
<div class="card-heading">
    <h2 id="requests-heading">Recent requests</h2>
    <span class="live-label">Updates automatically</span>
</div>
<div class="table-wrap">
<table>
    <thead><tr><th>Migration</th><th>Status</th><th>Results</th><th>Actions</th></tr></thead>
    <tbody id="operator-requests">
    @forelse ($jobs as $job)
        @php
            $active = \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture();
            $fresh = $job->google_token_expires_at && \Illuminate\Support\Carbon::parse($job->google_token_expires_at)->gt(now()->addMinutes(5));
            [$label, $tone] = ! $active ? ['Expired or revoked', 'neutral'] : match ($job->status) {
                'awaiting_authorization' => ['Awaiting authorization', 'neutral'],
                'awaiting_start' => $fresh ? ['Ready to start', 'ready'] : ['Authorization needed', 'attention'],
                'test_requested' => ['Queued', 'progress'],
                'test_running' => ['In progress', 'progress'],
                'test_succeeded' => ['Complete', 'ready'],
                'test_failed' => ['Needs review', 'attention'],
                default => ['Pending', 'neutral'],
            };
        @endphp
        <tr>
            <td>
                <strong class="request-name">{{ $job->name ?: 'Unnamed migration' }}</strong>
                <code class="request-id">{{ $job->id }}</code>
            </td>
            <td><span class="status-pill status-pill--{{ $tone }}">{{ $label }}</span></td>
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
            <td><div class="row-actions">
                @if ($active && $job->has_operator_links)
                    <a class="button button-secondary" href="{{ route('operator.links', ['id' => $job->id], false) }}">View links</a>
                @endif
                @if ($enabled && $active && $job->status === 'awaiting_start' && $fresh)
                    <form method="post" action="{{ route('operator.start', ['id' => $job->id], false) }}">
                        @csrf
                        <button type="submit">Start migration</button>
                    </form>
                @endif
            </div></td>
        </tr>
    @empty
        <tr><td colspan="4">No migrations yet. Create an invitation to get started.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
</section>
<script src="/operator-status.js" defer></script>
@endsection
