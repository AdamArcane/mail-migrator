@extends('operator-layout')
@section('title', 'Delete saved mailbox')
@section('content')
<div class="operator-flow">
    <div class="page-heading"><h1>Delete saved mailbox</h1></div>
    <section class="operator-card form-card" aria-label="Confirm deletion">
        @include('operator-mailbox-action-content')
    </section>
</div>
@endsection
