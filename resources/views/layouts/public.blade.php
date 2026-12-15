<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'BananaSense')</title>
    @vite(['resources/css/app.css'])
</head>
<body>
<div class="public">
    <nav class="public-nav">
        <a class="brand" href="{{ route('landing') }}"><span class="logo-mark"><img src="{{ asset('images/logo-mark.png') }}" alt=""></span>BananaSense</a>
        <div class="public-links">
            @if(auth()->check())
                <a href="{{ route('dashboard') }}" class="button secondary">Buka Dashboard</a>
            @else
                <a href="{{ request()->routeIs('login') ? route('register') : route('login') }}" class="button secondary">{{ request()->routeIs('login') ? 'Daftar' : 'Masuk' }}</a>
            @endif
        </div>
    </nav>
    <main class="auth-main">@yield('content')</main>
</div>
</body>
</html>