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
    ->withSchedule(function ($schedule) {
        $schedule->command('reservations:expire')->everyMinute()->withoutOverlapping();
        $schedule->command('connectors:dispatch-adobe-magento-structure-refresh')->everyTwoHours();
        $schedule->command('sources:odoo-read-due')->everyFifteenMinutes()->withoutOverlapping();
        $schedule->command('channels:add-new-products')->everyFifteenMinutes()->withoutOverlapping();
        $schedule->command('channels:check-changed-products')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('buyer-voice:refresh')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('sources:odoo-reconcile-all')->dailyAt('03:10');
        $schedule->command('buyer-voice:aside --all')->dailyAt('03:40')->withoutOverlapping();
        $schedule->command('classification:send')->everyMinute()->withoutOverlapping();
        $schedule->command('sources:odoo-recheck-status --held')->hourly()->withoutOverlapping();
        $schedule->command('sources:odoo-recheck-status')->dailyAt('04:20')->withoutOverlapping();
        $schedule->command('sources:odoo-fail-stale-write-operations')->everyFiveMinutes()->withoutOverlapping();
    })
    ->withMiddleware(function (Middleware $middleware) {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
