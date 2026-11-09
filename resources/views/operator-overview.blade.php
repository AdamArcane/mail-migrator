@extends('operator-layout')
@section('title', 'Overview')
@section('content')
<div class="page-heading"><div><p class="eyebrow">YOUR WORKSPACE</p><h1>Every migration, in view.</h1><p>Keep connections, checks, and transfers moving.</p></div>@if($enabled)<a class="button icon-label" href="{{ route('operator.new', absolute: false) }}"><x-tabler-icon name="plus" />Create invitation</a>@endif</div>
<div class="overview-stats">
@foreach (['attention', 'active', 'waiting', 'complete'] as $key)
<a class="stat-card" href="{{ route('operator.index', ['status' => $key], false) }}"><span>{{ \App\Support\MigrationPresentation::FILTERS[$key] }}</span><strong>{{ number_format($counts[$key]) }}</strong><span class="stat-link">View migrations <x-tabler-icon name="arrow-right" :size="16" /></span></a>
@endforeach
</div>
<div class="overview-grid">
@foreach (['attention' => ['Needs your attention', 'Review setup, preflight results, or an interrupted migration.', $attention], 'active' => ['Work in progress', 'Queued checks, transfers, and stopping migrations.', $activeJobs]] as $key => [$heading, $description, $items])
<section class="operator-card overview-panel"><div class="card-heading"><div><h2>{{ $heading }}</h2><p class="field-hint">{{ $description }}</p></div></div>
@forelse($items as $item)
<a class="overview-item" href="{{ route('operator.setup', ['id' => $item->id], false) }}"><strong>{{ $item->name ?: 'Unnamed migration' }}</strong><span class="icon-label">{{ $key === 'attention' ? 'Review migration' : ($item->status === 'cancel_requested' ? 'Stopping' : ($item->status === 'pause_requested' ? 'Pausing' : 'View progress')) }} <x-tabler-icon name="arrow-right" :size="16" /></span></a>
@empty
<div class="empty-state"><span class="empty-icon" aria-hidden="true"><x-tabler-icon :name="$key === 'attention' ? 'circle-check' : 'arrows-exchange'" :size="22" /></span><h3>{{ $key === 'attention' ? 'You’re all caught up' : 'No active work' }}</h3><p>{{ $key === 'attention' ? 'Migrations that need an operator review will appear here.' : 'Checks and transfers will appear here once queued.' }}</p></div>
@endforelse
<div class="panel-footer"><a href="{{ route('operator.index', ['status' => $key], false) }}">View all {{ $key === 'attention' ? 'needing attention' : 'active migrations' }} →</a></div>
</section>
@endforeach
</div>
<section class="workspace-guide"><div><p class="eyebrow">FROM CONNECTION TO COMPLETION</p><h2>A clear path for every mailbox</h2><p>Invite the recipient to connect their mailbox, review the destination and folders, then run preflight before approving the transfer.</p></div><a class="button button-secondary" href="{{ route('operator.index', absolute: false) }}">Browse migrations</a></section>
<p class="field-hint">Counts reflect migration records. Refresh this page for the latest overview.</p>
@endsection
