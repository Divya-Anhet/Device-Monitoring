<?php

use App\Http\Middleware\EnsureIsSuperAdmin;
use App\Services\AndroidApkUploadLimits;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));
        $middleware->append(\App\Http\Middleware\SecurityHeadersMiddleware::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, EnsureIsSuperAdmin::class);
        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureIsSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (PostTooLargeException $error, Request $request) {
            if ($request->expectsJson() && $request->isMethod('POST')
                && preg_match('~\Aadmin/android-apps/[0-9a-fA-F-]{36}(?:/analyze)?\z~', $request->path())) {
                return AndroidApkUploadLimits::rejection('php_post_max_size');
            }
        });
    })->create();
