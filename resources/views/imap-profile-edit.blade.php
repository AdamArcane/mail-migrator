@extends('admin-settings')
@section('title', $profile ? 'Edit IMAP provider' : 'Add IMAP provider')
@section('settings-content')
<div class="operator-flow settings-flow">
    <a class="back-link" href="{{ route('admin.sources', absolute: false) }}">← Source Providers</a>
    <section class="operator-card form-card">
        <h2>{{ $profile ? 'Edit '.$profile->name : 'Add custom IMAP provider' }}</h2>
        @include('imap-profile-fields')
    </section>
</div>
@endsection
