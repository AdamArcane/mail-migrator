<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Tailscale Serve terminates HTTPS and forwards to the loopback listener.
        $middleware->trustProxies(at: ['127.0.0.1', '::1'], headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO);
        $middleware->trimStrings(except: ['folders.*', 'smtp_password', 'source_password', 'oauth_client_secret']);
        $middleware->trustHosts(at: fn () => [
            '^'.preg_quote(parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost', '/').'$',
        ], subdomains: false);
    })
    ->withExceptions(function (\Illuminate\Foundation\Configuration\Exceptions $exceptions): void {
        $exceptions->dontFlash(['password', 'password_confirmation', 'smtp_password', 'source_password', 'oauth_client_secret']);
    })
    ->create();
