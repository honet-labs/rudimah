<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/healthz',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Hanya proxy internal (nginx/loopback) yang dipercaya. `*` membuat
        // X-Forwarded-For bisa dipalsukan untuk melewati rate limit berbasis IP.
        $middleware->trustProxies(
            at: array_filter(array_map('trim', explode(',', (string) env(
                'TRUSTED_PROXIES',
                '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16'
            )))),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX
        );
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/workspaces');
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            // Sesi perangkat lain gugur saat kata sandi berubah (hash kata sandi di sesi).
            \Illuminate\Session\Middleware\AuthenticateSession::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Fail-closed redaction of sensitive errors
    })->create();
