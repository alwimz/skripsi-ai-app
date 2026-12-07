<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxies = trim((string) env('TRUSTED_PROXIES', ''));
        if ($trustedProxies !== '') {
            $middleware->trustProxies(
                at: $trustedProxies === '*'
                    ? '*'
                    : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))))
            );
        }

        $middleware->validateCsrfTokens(except: [
            'webhook/pakasir',
            'webhook/mayar',
        ]);

        $middleware->append(\App\Http\Middleware\SecurityHeadersMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) {
            if ($response->getStatusCode() === 419) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Sesi halaman telah diperbarui. Silakan muat ulang dan coba lagi.',
                    ], 419);
                }
                return redirect()->back()
                    ->withInput($request->except('password', 'password_confirmation', 'pin', '_token'))
                    ->with('info', 'Sesi halaman diperbarui otomatis. Silakan kirim ulang.');
            }
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN', false);
            $response->headers->set('X-Content-Type-Options', 'nosniff', false);
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()', false);
            return $response;
        });
    })->create();
