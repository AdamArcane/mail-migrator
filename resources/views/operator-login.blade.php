<!doctype html>
<html lang="en" data-theme="system" data-theme-fallback><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in · Arcane Mail Migrator</title><script src="/workspace-theme.js"></script><link rel="stylesheet" href="/migration.css"></head>
<body><main class="operator-flow"><section class="operator-card form-card"><h1>Operator sign in</h1>
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<form method="post" action="{{ route('login.submit', absolute: false) }}">@csrf
<p><label for="email">Email</label><input id="email" name="email" type="email" autocomplete="username" required autofocus></p>
<p><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required></p>
<button class="button" type="submit">Sign in</button></form>
@if(\App\Support\HostedWorkspace::signupOpen())
<p><a href="{{ route('hosted.register', absolute: false) }}">Set up your hosted account</a></p>
@else
<p>Contact your administrator if you need access or a password reset.</p>
@endif
</section></main></body></html>
