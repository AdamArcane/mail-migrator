<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Arcane Tech</title>
    <link rel="stylesheet" href="/migration.css">
</head>
<body class="@yield('body-class')">
<main>
    @section('brand')
    <header><span class="brand">ARCANE TECH</span><span class="tag">TEST STAGING</span></header>
    @show
    @yield('content')
</main>
</body>
</html>
