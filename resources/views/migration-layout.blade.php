<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Arcane Mail Migrator</title>
    <link rel="stylesheet" href="/migration.css">
</head>
<body class="recipient-ui @yield('body-class')">
<main id="recipient-content">
    @section('brand')
    <header class="recipient-brand"><span class="brand-mark" aria-hidden="true">A</span><span class="product-name"><strong>Arcane</strong><span>Mail Migrator</span></span>@unless(app()->environment('production'))<span class="environment-label">{{ ucfirst(app()->environment()) }}</span>@endunless</header>
    @show
    <div class="recipient-content">@yield('content')</div>
</main>
@unless(trim($__env->yieldContent('body-class')) === 'embedded')<footer class="recipient-footer">Arcane Mail Migrator · Your mail, moved with care.</footer>@endunless
</body>
</html>
