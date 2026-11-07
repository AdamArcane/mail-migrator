@extends('migration-layout')
@section('title', 'Migration details')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <a class="back-link" href="{{ route('operator.index', absolute: false) }}">← Migrations</a>
    <div class="page-heading">
        <div>
            <h1>{{ $job->name ?: 'Unnamed migration' }}</h1>
            <p>Review the connected mailbox and choose what to copy.</p>
        </div>
    </div>
    @if (session('operator_notice'))
        <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
    @endif
    <section class="operator-card form-card" aria-labelledby="setup-heading">
        <h2 id="setup-heading">Migration setup</h2>
        <p><strong>Google source:</strong> {{ $job->google_authorized_email ?? $scope['source'] ?? 'Not confirmed' }}</p>
        @if (! $active)
            <p>This invitation has expired or been revoked.</p>
        @elseif ($job->status === 'awaiting_authorization')
            <p>Waiting for the recipient to authorize Google.</p>
        @elseif ($job->status === 'awaiting_start' && ! $fresh)
            <p>Ask the recipient to reopen their invitation and reconnect Google before starting.</p>
        @elseif ($job->status === 'awaiting_start' && ! $sourceApproved)
            <p>This Google mailbox is no longer approved for staging migrations.</p>
        @elseif ($job->status === 'awaiting_start' && ! $enabled)
            <p>Manual start is unavailable.</p>
        @elseif ($job->status === 'awaiting_start')
            @if ($destinations === [] || $folders === [])
                <p>No approved destinations or folders are configured. Ask the staging administrator to add them.</p>
            @else
                @php($selectedFolders = old('folders', $scope['folders'] ?? []))
                <form method="post" action="{{ route('operator.start', ['id' => $job->id], false) }}">
                    @csrf
                    <div class="form-field">
                        <label for="destination">Destination mailbox</label>
                        <select id="destination" name="destination" required>
                            <option value="">Choose a destination</option>
                            @foreach ($destinations as $email => $host)
                                <option value="{{ $email }}" @selected(old('destination', $scope['destination'] ?? '') === $email)>{{ $email }} · {{ $host }}</option>
                            @endforeach
                        </select>
                        @error('destination')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <fieldset class="form-field folder-options">
                        <legend>Source folders</legend>
                        <p class="field-hint">Choose up to five approved folders. The worker checks that each folder is visible over IMAP before copying.</p>
                        @foreach ($folders as $folder)
                            <label>
                                <input type="checkbox" name="folders[]" value="{{ $folder }}" @checked(is_array($selectedFolders) && in_array($folder, $selectedFolders, true))>
                                {{ $folder }}
                            </label>
                        @endforeach
                        @foreach (array_unique(array_merge($errors->get('folders'), ...array_values($errors->get('folders.*')))) as $message)
                            <p class="field-error" role="alert">{{ $message }}</p>
                        @endforeach
                    </fieldset>
                    <p>Review the destination and selected folders before starting. Your choices are saved when you queue the copy.</p>
                    <div class="form-actions"><button type="submit">Start migration</button></div>
                </form>
            @endif
        @else
            <p>{{ match ($job->status) {
                'test_requested' => 'Queued',
                'test_running' => 'Copy in progress',
                'test_succeeded' => 'Migration complete',
                'test_failed' => 'Migration needs review',
                default => 'Pending',
            } }}</p>
        @endif
        @if ($scope !== null && $job->status !== 'awaiting_start')
            <p><strong>Saved destination:</strong> {{ $scope['destination'] }} · {{ $scope['destination_host'] }}</p>
            <p><strong>Saved folders:</strong> {{ implode(', ', $scope['folders']) }}</p>
        @endif
        @if ($job->test_rerun_copied !== null)
            <p>{{ number_format($job->test_messages_copied) }} copied · {{ number_format($job->test_messages_skipped) }} skipped · {{ number_format($job->test_rerun_copied) }} copied on rerun</p>
        @endif
        @if ($job->status === 'test_failed')
            <p>{{ (\App\Support\TestFailure::tryFrom($job->test_failure_reason ?? '') ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
            @if ($active && $enabled)
                <form method="post" action="{{ route('operator.reauthorize', ['id' => $job->id], false) }}">
                    @csrf
                    <button type="submit">Request fresh authorization</button>
                </form>
            @endif
        @endif
    </section>
</div>
@endsection
