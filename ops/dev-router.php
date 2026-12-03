<?php

// Quiet development router: never log bearer invitation or OAuth callback URLs.
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
$public = dirname(__DIR__).'/public';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
if (! preg_match('~^/embed/[a-f0-9]{64}$~D', $path)) {
    header('X-Frame-Options: DENY');
}
if (! preg_match('~^/(?:embed/[a-f0-9]{64}|operator(?:/requests/[a-f0-9-]{36}/links)?)$~D', $path)) {
    $formTargets = $path === '/operator/settings/billing'
        ? "'self' https://checkout.stripe.com"
        : "'self' https://accounts.google.com https://login.microsoftonline.com";
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action {$formTargets}; frame-ancestors 'none'");
}
$file = realpath($public.$path);
if ($file && str_starts_with($file, $public.'/') && is_file($file) && ! str_contains($path, '/.') && pathinfo($file, PATHINFO_EXTENSION) !== 'php') {
    $types = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon', 'txt' => 'text/plain'];
    header('Content-Type: '.($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    readfile($file);
    return;
}
require $public.'/index.php';
