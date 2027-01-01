<?php

namespace Tests\Support;

use App\Jobs\Sources\PushOdooStatusJob;
use Closure;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Bus\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Bus\QueueingDispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Throwable;

/**
 * Real bus dispatcher that fails only for PushOdooStatusJob (simulates a broken queue backend
 * at the exact point where the Odoo status scheduler hands the job over).
 */
final class ThrowingOdooStatusBusDispatcher extends Dispatcher
{
    public int $failedDispatches = 0;

    public function __construct(Application $app, Closure $queueResolver, private readonly Throwable $failure)
    {
        parent::__construct($app, $queueResolver);
    }

    public static function install(Application $app, Throwable $failure): self
    {
        $dispatcher = new self(
            $app,
            static fn ($connection = null) => $app->make(QueueFactory::class)->connection($connection),
            $failure,
        );

        $app->instance(DispatcherContract::class, $dispatcher);
        $app->instance(QueueingDispatcher::class, $dispatcher);

        return $dispatcher;
    }

    public function dispatch($command)
    {
        if ($command instanceof PushOdooStatusJob) {
            $this->failedDispatches++;

            throw $this->failure;
        }

        return parent::dispatch($command);
    }
}
