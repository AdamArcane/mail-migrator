@extends('operator-layout')
@section('title', 'Migrations')
@section('body-class', 'operator-ui')
@section('content')
<div class="page-heading">
    <div>
        <h1>Migrations</h1>
        <p>Create invitations, track authorization, and start migrations.</p>
    </div>
    <div class="form-actions">
        @if ($enabled)
            <a class="button" href="{{ route('operator.new', absolute: false) }}">Create invitation</a>
        @endif
    </div>
</div>
@if (session('operator_notice'))
    <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
@endif
<form class="list-filters operator-card" method="get" action="{{ route('operator.index', absolute: false) }}" role="search">
    <div><label for="migration-search">Search migrations</label><input id="migration-search" name="q" type="search" maxlength="120" value="{{ request('q') }}" placeholder="Name or connected mailbox"></div>
    <div><label for="migration-filter">Status</label><select id="migration-filter" name="status"><option value="">All statuses</option>@foreach (\App\Support\MigrationPresentation::FILTERS as $value => $label)<option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>@endforeach</select></div>
    <button type="submit">Apply filters</button><a href="{{ route('operator.index', absolute: false) }}">Reset</a>
</form>
<div id="operator-results">
<section class="operator-card" aria-labelledby="requests-heading">
<div class="card-heading">
    <h2 id="requests-heading">Migration requests</h2>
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
            [$label, $tone] = \App\Support\MigrationPresentation::status($job);
        @endphp
        <tr role="row">
            <td role="cell">
                <a class="request-name" href="{{ route('operator.setup', ['id' => $job->id], false) }}">{{ $job->name ?: 'Unnamed migration' }}</a>
                @if ($job->google_authorized_email)<span class="field-hint">{{ $job->google_authorized_email }}</span>@endif
            </td>
            <td role="cell">
                         @if ($enabled && $active && $job->status === 'awaiting_start' && $fresh)
                    <a class="button" href="{{ route('operator.setup', ['id' => $job->id], false) }}">Set up migration</a>
                @else
                    <span class="status-pill status-pill--{{ $tone }}">{{ $label }}</span>
                @endif
            </td>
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
                    <a class="button button-secondary button-icon" href="{{ route('operator.links', ['id' => $job->id], false) }}" aria-label="View links" title="View links">@include('icons.link')</a>
                @endif
                @if ($active && $job->start_policy === 'manual' && in_array($job->status, ['test_requested', 'test_running'], true))
                    <form method="post" action="{{ route('operator.pause', ['id' => $job->id], false) }}">
                        @csrf
                        <button class="button button-secondary" type="submit">Pause</button>
                    </form>
                @elseif ($enabled && $active && $job->start_policy === 'manual' && $job->status === 'paused')
                    <form method="post" action="{{ route('operator.resume', ['id' => $job->id], false) }}">
                        @csrf
                        <button type="submit">Resume</button>
                    </form>
                @endif
                @if ($enabled && $active && $job->status === 'awaiting_start' && $fresh)
                    {{-- <a class="button" href="{{ route('operator.setup', ['id' => $job->id], false) }}">Set up migration</a> --}}
                @else
                    {{-- <a class="button button-secondary" href="{{ route('operator.setup', ['id' => $job->id], false) }}">View details</a> --}}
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
        <tr role="row"><td role="cell" colspan="4">No migrations found. Create an invitation or adjust your filters.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
</section>
<nav class="pagination" aria-label="Migration pages">
    @if ($jobs->previousPageUrl())<a class="button button-secondary" href="{{ $jobs->previousPageUrl() }}">Previous</a>@endif
    <span>Page {{ $jobs->currentPage() }} of {{ $jobs->lastPage() }}</span>
    @if ($jobs->nextPageUrl())<a class="button button-secondary" href="{{ $jobs->nextPageUrl() }}">Next</a>@endif
</nav>
</div>
<script src="/operator-status.js" defer></script>
@endsection
