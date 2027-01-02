<?php

namespace App\Console\Commands;

use App\Models\ClassificationReceiver;
use App\Services\Classification\ClassificationDispatcher;
use App\Services\Classification\ReceiverStatus;
use Illuminate\Console\Command;
use Throwable;

final class ClassificationSendCommand extends Command
{
    protected $signature = 'classification:send';

    protected $description = 'Send waiting versions of category trees and of the categories of products to the receivers that are switched on.';

    public function handle(ClassificationDispatcher $dispatcher): int
    {
        foreach (ClassificationReceiver::withoutWorkspaceScope()->where('status', ReceiverStatus::Active)->get() as $receiver) {
            try {
                $this->line($receiver->id.': '.$dispatcher->run($receiver));
            } catch (Throwable $exception) {
                // One receiver does not stop the others.
                report($exception);
            }
        }

        return self::SUCCESS;
    }
}
