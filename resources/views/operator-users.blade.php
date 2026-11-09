@extends('admin-settings')
@section('title', 'Users')
@section('settings-content')
<div class="operator-flow settings-flow">
    <div class="page-heading"><div><h2>Users</h2><p>Operators manage migrations and destinations. Administrators also manage settings and user access.</p></div></div>
    @if(session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
    @if($errors->any() || $errors->create->any())
        <div class="notice notice-action" role="alert"><ul>
            @foreach(array_merge($errors->all(), $errors->create->all()) as $message)<li>{{ $message }}</li>@endforeach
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
    <section class="settings-section" aria-labelledby="accounts-heading">
        <h2 id="accounts-heading">Workspace accounts</h2>
        <p>Changing a role or disabling an account signs that user out. The last enabled administrator must remain active.</p>
        @foreach($users as $user)
            <section class="operator-card form-card settings-section" aria-labelledby="user-{{ $user->id }}">
                <h3 id="user-{{ $user->id }}">{{ $user->email }} @if($user->id === auth()->id())<span>(you)</span>@endif</h3>
                <p>{{ $user->enabled ? 'Enabled' : 'Disabled' }}</p>
                <form method="post" action="{{ route('admin.users.update', ['id' => $user->id], false) }}">
                    @csrf
                    <div class="settings-grid">
                        <div class="form-field"><label for="role-{{ $user->id }}">Role for {{ $user->email }}</label><select id="role-{{ $user->id }}" name="role"><option value="operator" @selected($user->role === 'operator')>Operator</option><option value="admin" @selected($user->role === 'admin')>Administrator</option></select></div>
                        <div class="form-field"><label for="enabled-{{ $user->id }}">Access for {{ $user->email }}</label><select id="enabled-{{ $user->id }}" name="enabled"><option value="1" @selected($user->enabled)>Enabled</option><option value="0" @selected(!$user->enabled)>Disabled</option></select></div>
                    </div>
                    <button class="button" type="submit">Save account</button>
                </form>
                <details @if($errors->getBag('reset'.$user->id)->any()) open @endif>
                    <summary>Reset password for {{ $user->email }}</summary>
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
                </details>
            </section>
        @endforeach
        <nav aria-label="User pages">@if($users->previousPageUrl())<a href="{{ $users->previousPageUrl() }}">Previous</a>@endif <span>Page {{ $users->currentPage() }} of {{ $users->lastPage() }}</span> @if($users->nextPageUrl())<a href="{{ $users->nextPageUrl() }}">Next</a>@endif</nav>
    </section>
</div>
@endsection
