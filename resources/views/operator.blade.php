@extends('operator-layout')
@section('title', $archivedView ? 'Archived migrations' : 'Migrations')
@section('body-class', 'operator-ui')
@section('content')
<div class="page-heading">
    <div>
        <h1>{{ $archivedView ? 'Archived migrations' : 'Migrations' }}</h1>
        <p>{{ $archivedView ? 'Review and restore archived migrations. Their status and history are preserved.' : 'New migrations, track authorization, and start migrations.' }}</p>
    </div>
    <div class="form-actions">
        @if ($archivedView)
            <a class="button button-secondary icon-label" href="{{ route('operator.index', absolute: false) }}"><x-tabler-icon name="arrows-exchange" />View current migrations</a>
        @else
            <a class="button button-secondary icon-label" href="{{ route('operator.archived', absolute: false) }}"><x-tabler-icon name="archive" />View archived</a>
        @endif
        @if ($enabled && ! $archivedView)
            <a class="button icon-label" href="{{ route('operator.new', absolute: false) }}"><x-tabler-icon name="plus" />New migration</a>
        @endif
    </div>
</div>
@if (session('operator_notice'))
    <div class="notice notice-success notice-with-action">
        <span role="status">{{ session('operator_notice') }}</span>
        @if (! $archivedView && session('operator_archive_undo_id'))
            <form method="post" action="{{ route('operator.restore', ['id' => session('operator_archive_undo_id')], false) }}">
                @csrf
                <button class="notice-action-link icon-label" type="submit" name="undo" value="1" aria-label="Undo migration archive"><x-tabler-icon name="arrow-back-up" :size="16" />Undo</button>
            </form>
        @endif
    </div>
@endif
<form class="list-filters operator-card" method="get" action="{{ route($archivedView ? 'operator.archived' : 'operator.index', absolute: false) }}" role="search">
    <div><label for="migration-search">Search migrations</label><input id="migration-search" name="q" type="search" maxlength="120" value="{{ request('q') }}" placeholder="Name or connected mailbox"></div>
    <div><label for="migration-filter">Status</label><select id="migration-filter" name="status"><option value="">All statuses</option>@foreach (\App\Support\MigrationPresentation::FILTERS as $value => $label)<option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>@endforeach</select></div>
    <button class="icon-label" type="submit"><x-tabler-icon name="filter" />Apply filters</button><a href="{{ route($archivedView ? 'operator.archived' : 'operator.index', absolute: false) }}">Reset</a>
</form>
<div id="operator-results">
<section class="operator-card" aria-labelledby="requests-heading">
<div class="card-heading">
    <h2 id="requests-heading">{{ $archivedView ? 'Archived migration requests' : 'Migration requests' }}</h2>
    <span class="live-label">Updates automatically</span>
</div>
<table class="requests-table" role="table" aria-labelledby="requests-heading">
    <thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col">Migration</th><th role="columnheader" scope="col">Status</th><th role="columnheader" scope="col">Results</th><th role="columnheader" scope="col">Actions</th></tr></thead>
    <tbody id="operator-requests" role="rowgroup">
    @forelse ($jobs as $job)
        @php
            $active = \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture();
            $fresh = \App\Support\SourceConnection::usable($job);
            [$label, $tone] = \App\Support\MigrationPresentation::followUpStatus($job, $job->monitoring_attempt_kind)
                ?? \App\Support\MigrationPresentation::status($job);
        @endphp
        <tr role="row">
            <td role="cell">
                <a class="request-name" href="{{ route('operator.setup', ['id' => $job->id], false) }}">{{ $job->name ?: 'Unnamed migration' }}</a>
                @if ($job->google_authorized_email)<span class="field-hint">{{ $job->google_authorized_email }}</span>@endif
            </td>
            <td role="cell">
                @if (! $archivedView && $enabled && $active && $job->status === 'awaiting_start' && $fresh)
                    <a class="button" href="{{ route('operator.setup', ['id' => $job->id], false) }}">Set up migration</a>
                @else
                    <x-migration-status-pill :tone="$tone" :label="$label" />
                @endif
            </td>
            <td role="cell">
                @if ($job->verified_missing !== null)
                    <div>{{ $job->verified_missing === 0 ? 'Verified · no messages left to copy' : number_format($job->verified_missing).' missing' }}</div>
                @elseif ($job->test_rerun_copied !== null)
                    <div>{{ number_format($job->test_messages_copied) }} copied · {{ number_format($job->test_messages_skipped) }} skipped</div>
                    @if ($job->status === 'test_succeeded')
                        <div>{{ $job->test_rerun_copied === 0 ? 'Rerun added no duplicates (0 copied)' : number_format($job->test_rerun_copied).' copied during initial verification' }}</div>
                    @else
                        <div>Rerun copied {{ number_format($job->test_rerun_copied) }} · duplicate check failed</div>
                    @endif
                @elseif ($job->status === 'test_succeeded')
                    Counts unavailable
                @endif
                @if (in_array($job->status, ['test_failed', 'cancelled'], true))
                    <p class="field-hint">{{ (\App\Support\TestFailure::tryFrom($job->test_failure_reason ?? '') ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
                @elseif ($job->verified_missing === null && $job->test_rerun_copied === null && $job->status !== 'test_succeeded')
                    <span class="no-results">—</span>
                @endif
            </td>
            <td role="cell">
                @include('migration-actions-menu', ['includeWorkflowActions' => true, 'canStartFollowUp' => isset($followUpIds[$job->id])])
            </td>
        </tr>
    @empty
        <tr role="row"><td role="cell" colspan="4">{{ $archivedView ? 'No archived migrations found.' : 'No migrations found. Create an invitation or adjust your filters.' }}</td></tr>
    @endforelse
    </tbody>
</table>
</section>
<nav class="pagination" aria-label="Migration pages">
    @if ($jobs->previousPageUrl())<a class="button button-secondary" href="{{ $jobs->previousPageUrl() }}">Previous</a>@endif
    <span>Page {{ $jobs->currentPage() }} of {{ $jobs->lastPage() }}</span>
    @if ($jobs->nextPageUrl())<a class="button button-secondary" href="{{ $jobs->nextPageUrl() }}">Next</a>@endif
</nav>
</div>
<script src="/operator-status.js" defer></script>
@endsection
