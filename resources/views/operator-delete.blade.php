@extends('operator-layout')
@section('title', 'Delete migration')
@section('content')
<div class="operator-flow">
    <div class="page-heading"><div><h1>Delete migration</h1><p>This action cannot be undone.</p></div></div>
    <section class="operator-card form-card" aria-labelledby="delete-heading">
        <h2 id="delete-heading">Confirm permanent deletion</h2>
        @include('operator-delete-content')
    </section>
</div>
@endsection
