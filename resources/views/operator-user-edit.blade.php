@extends('admin-settings')
@section('title', 'Edit user')
@section('settings-content')
<div class="operator-flow settings-flow">
    <a class="back-link" href="{{ route('admin.users', absolute: false) }}">← Users</a>
    <section class="operator-card form-card settings-section" aria-labelledby="user-{{ $user->id }}">
        <h2 id="user-{{ $user->id }}">{{ $user->email }} @if($user->id === auth()->id())<span>(you)</span>@endif</h2>
        <p>{{ $user->enabled ? 'Enabled' : 'Disabled' }}</p>
        <p>Changing a role or disabling an account signs that user out. The last enabled administrator must remain active.</p>
        @if($errors->any())
            <div class="notice notice-action" role="alert"><ul>
                @foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
            </ul></div>
        @endif
        <form method="post" action="{{ route('admin.users.update', ['id' => $user->id], false) }}">
            @csrf
            <div class="settings-grid">
                <div class="form-field"><label for="role-{{ $user->id }}">Role for {{ $user->email }}</label><select id="role-{{ $user->id }}" name="role"><option value="operator" @selected($user->role === 'operator')>Operator</option><option value="admin" @selected($user->role === 'admin')>Administrator</option></select></div>
                <div class="form-field"><label for="enabled-{{ $user->id }}">Access for {{ $user->email }}</label><select id="enabled-{{ $user->id }}" name="enabled"><option value="1" @selected($user->enabled)>Enabled</option><option value="0" @selected(!$user->enabled)>Disabled</option></select></div>
            </div>
            <button class="button" type="submit">Save account</button>
        </form>
    </section>
    <section class="operator-card form-card settings-section" aria-labelledby="reset-heading">
        <h2 id="reset-heading">Reset password</h2>
        @if($errors->getBag('reset'.$user->id)->any())
            <div class="notice notice-action" role="alert"><ul>
                @foreach($errors->getBag('reset'.$user->id)->all() as $message)<li>{{ $message }}</li>@endforeach
            </ul></div>
        @endif
        <form method="post" action="{{ route('admin.users.password', ['id' => $user->id], false) }}">
            @csrf
            <p>Resetting the password signs this user out of all sessions. @if($user->id === auth()->id())You will need to sign in again.@endif Share the new password securely.</p>
            <div class="form-field"><label for="password-{{ $user->id }}">New password for {{ $user->email }}</label><input id="password-{{ $user->id }}" name="password" type="password" minlength="15" maxlength="72" autocomplete="new-password" required><p class="field-hint">At least 15 characters, up to 72 bytes.</p></div>
            <div class="form-field"><label for="confirmation-{{ $user->id }}">Confirm new password for {{ $user->email }}</label><input id="confirmation-{{ $user->id }}" name="password_confirmation" type="password" autocomplete="new-password" required></div>
            <button class="button" type="submit">Reset password</button>
        </form>
    </section>
</div>
@endsection
