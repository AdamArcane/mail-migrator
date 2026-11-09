@extends('admin-settings')
@section('title', 'Other email instructions')
@section('settings-content')
<div class="operator-flow settings-flow">
    <a class="back-link" href="{{ route('admin.sources', absolute: false) }}">← Source Providers</a>
    @include('source-provider-instructions-editor', ['instructionsProvider' => 'imap', 'instructionsMarkdown' => $instructions, 'instructionsTitle' => 'Other email (IMAP) instructions'])
</div>
@endsection
