<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
      dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}"
      data-theme="{{ auth()->check() ? (auth()->user()->theme ?? 'light') : 'light' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="#0A2A5E">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="Vero Clinics">

        <title inertia>{{ config('app.name') }}</title>

        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="apple-touch-icon" href="/images/icons/icon-192.png">
        <link rel="icon" type="image/png" href="/favicon.png">

        <script>
            // Apply the saved sidebar state and (for the sign-in page) theme before paint — no flash.
            (function () {
                try {
                    var d = document.documentElement;
                    if (localStorage.getItem('vero_side') === 'collapsed') d.setAttribute('data-side', 'collapsed');
                    @guest
                    var t = localStorage.getItem('vero_theme');
                    if (t === 'dark' || t === 'light') d.setAttribute('data-theme', t);
                    @endguest
                } catch (e) {}
            })();
        </script>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @inertiaHead
    </head>
    <body>
        @inertia
    </body>
</html>
