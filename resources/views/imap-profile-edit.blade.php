@extends('admin-settings')
@section('title', $profile ? 'Edit IMAP provider' : 'Add IMAP provider')
@section('settings-content')
<div class="operator-flow settings-flow">
    <a class="back-link" href="{{ route('admin.sources', absolute: false) }}">← Source Providers</a>
    <section class="operator-card form-card">
        <h2>{{ $profile ? 'Edit '.$profile->name : 'Add custom IMAP provider' }}</h2>
        @if(session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
        @if(! $profile)<p>Save the provider first, then add recipient connection instructions on the edit page.</p>@endif
        @include('imap-profile-fields')
    </section>
    @if ($profile)
        @include('source-provider-instructions-editor', ['instructionsProvider' => 'imap-'.$profile->id, 'instructionsMarkdown' => $instructions])
    @endif
</div>
@endsection
