@extends('admin-settings')
@section('title', 'Migration follow-up')
@section('body-class', 'operator-ui')
@section('settings-content')
<div class="operator-flow settings-flow">
    <div class="page-heading"><h2>Migration follow-up</h2></div>
    @if (session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
    <section class="operator-card form-card">
        <form method="post" action="{{ route('admin.migration-follow-up.save', absolute: false) }}">
            @csrf
            <div class="settings-grid">
                @foreach (\App\Support\MigrationFollowUpSettings::FIELDS as $key => [$label, $default, $min, $max])
                    <div class="form-field">
                        <label for="{{ $key }}">{{ $label }}</label>
                        <input id="{{ $key }}" name="{{ $key }}" type="number" min="{{ $min }}" max="{{ $max }}" value="{{ old($key, $settings[$key]) }}" required>
                        @if ($key === 'retention_hours')
                            <p class="field-hint">Set to 0 to turn off retention for future transfers. Existing retention deadlines stay in effect.</p>
                        @endif
                        @error($key)<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
            <div class="form-actions"><button type="submit">Save settings</button></div>
        </form>
    </section>
</div>
@endsection
