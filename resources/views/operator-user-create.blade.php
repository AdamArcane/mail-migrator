@extends('admin-settings')
@section('title', 'Create account')
@section('settings-content')
<div class="operator-flow settings-flow">
    <a class="back-link" href="{{ route('admin.users', absolute: false) }}">← Users</a>
    @if($errors->create->any())
        <div class="notice notice-action" role="alert"><ul>
            @foreach($errors->create->all() as $message)<li>{{ $message }}</li>@endforeach
        </ul></div>
    @endif
    <section class="operator-card form-card">
        <h2>Create account</h2>
        <form method="post" action="{{ route('admin.users.store', absolute: false) }}">
            @csrf
            <div class="form-field"><label for="new-email">Email</label><input id="new-email" name="email" type="email" maxlength="254" value="{{ $errors->create->any() ? old('email') : '' }}" autocomplete="off" required></div>
            <div class="form-field"><label for="new-role">Role</label><select id="new-role" name="role"><option value="operator">Operator</option><option value="admin" @selected($errors->create->any() && old('role') === 'admin')>Administrator</option></select></div>
            <div class="form-field"><label for="new-password">Password</label><input id="new-password" name="password" type="password" minlength="15" maxlength="72" autocomplete="new-password" required><p class="field-hint">Use a unique password of at least 15 characters, up to 72 bytes. Share it securely with the user.</p></div>
            <div class="form-field"><label for="confirm-password">Confirm password</label><input id="confirm-password" name="password_confirmation" type="password" autocomplete="new-password" required></div>
            <button class="button" type="submit">Create account</button>
        </form>
    </section>
</div>
@endsection
