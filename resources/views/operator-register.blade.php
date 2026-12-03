<!doctype html>
<html lang="en" data-theme="system" data-theme-fallback><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Set up your account · Arcane Mail Migrator</title><script src="/workspace-theme.js"></script><link rel="stylesheet" href="/migration.css"></head>
<body><main class="operator-flow"><section class="operator-card form-card"><h1>Set up your account</h1>
<p>Use the email address and registration code from your workspace invitation.</p>
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<form method="post" action="{{ route('hosted.register.submit', absolute: false) }}">@csrf
<p><label for="email">Email</label><input id="email" name="email" type="email" autocomplete="username" value="{{ old('email') }}" required autofocus></p>
<p><label for="code">Registration code</label><input id="code" name="code" autocomplete="off" spellcheck="false" minlength="64" maxlength="64" required></p>
<p><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="15" required></p>
<p><label for="password_confirmation">Confirm password</label><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="15" required></p>
<button class="button" type="submit">Create account</button></form>
<p><a href="{{ route('login', absolute: false) }}">Back to sign in</a></p>
</section></main></body></html>
