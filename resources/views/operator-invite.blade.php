@extends('operator-layout')
@section('title', 'Invitation links')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <div class="page-heading">
        <div>
            <h1>{{ $name }}</h1>
            <p>Share an invitation link so the recipient can authorize their mailbox.</p>
        </div>
    </div>
    <section class="operator-card form-card" aria-labelledby="invitation-links">
        <h2 id="invitation-links">Invitation links</h2>
        @include('operator-links-content')
    </section>
</div>
@endsection
