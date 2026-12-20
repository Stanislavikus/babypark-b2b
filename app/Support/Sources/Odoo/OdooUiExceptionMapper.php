<?php

namespace App\Support\Sources\Odoo;

use App\Services\Sources\Odoo\Exceptions\OdooAccessDeniedException;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeAlreadyProcessedException;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use Filament\Notifications\Notification;
use InvalidArgumentException;
use Livewire\Component;

final class OdooUiExceptionMapper
{
    public static function notify(Component $component, \Throwable $throwable): void
    {
        if ($throwable instanceof OdooIntakeAlreadyProcessedException) {
            Notification::make()
                ->title(__('odoo.intake.errors.already_processed'))
                ->warning()
                ->send();

            return;
        }

        if ($throwable instanceof OdooAccessDeniedException) {
            Notification::make()
                ->title(__('odoo.errors.access_denied'))
                ->danger()
                ->send();

            return;
        }

        if ($throwable instanceof OdooIntakeValidationException || $throwable instanceof InvalidArgumentException) {
            Notification::make()
                ->title($throwable->getMessage())
                ->danger()
                ->send();

            return;
        }

        report($throwable);
        Notification::make()
            ->title(__('odoo.errors.unexpected'))
            ->danger()
            ->send();
    }
}
