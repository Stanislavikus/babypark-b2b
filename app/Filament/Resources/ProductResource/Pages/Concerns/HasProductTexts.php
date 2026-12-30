<?php

namespace App\Filament\Resources\ProductResource\Pages\Concerns;

use App\Enums\ContentRule;
use App\Enums\LocalizedValueOrigin;
use App\Filament\Resources\ProductResource\Support\BuyerVoiceActions;
use App\Models\ProductContentSetting;
use App\Models\ProductTextProposal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Texts\ProductTextWriter;
use App\Services\Ai\Texts\TextSettings;
use App\Services\Ai\Texts\TextWork;
use App\Services\Localization\ChannelTexts;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\Exceptions\LocalizedValueException;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Support\Fields\FieldLimits;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;

/** Texts of the product in every language and for every channel: a person changes them, or decides on proposed ones. */
trait HasProductTexts
{
    public function editTextAction(): Action
    {
        return Action::make('editText')
            ->label(__('ai.texts.actions.edit'))
            ->link()
            // The common text in the main language belongs to the source, as in the fields above.
            ->visible(fn (array $arguments): bool => BuyerVoiceActions::isAllowed() && (blank($this->record->onec_guid) || filled($arguments['channel'] ?? null)
                || ($arguments['locale'] ?? null) !== app(ContentLocaleResolver::class)->primary($this->textWorkspace())))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading(fn (array $arguments): string => ContentRule::from($arguments['field'])->label().', '.__('ai.language.'.$arguments['locale']))
            ->modalDescription(fn (array $arguments): ?string => filled($arguments['channel'] ?? null) ? __('ai.texts.edit_channel_hint') : null)
            ->fillForm(fn (array $arguments): array => ['text' => $this->storedText($arguments)])
            ->schema(function (array $arguments): array {
                $limit = FieldLimits::hard($arguments['field']);

                return [
                    $arguments['field'] === ContentRule::Description->value
                        ? RichEditor::make('text')->hiddenLabel()->toolbarButtons([['bold', 'italic', 'h2', 'h3', 'bulletList', 'orderedList', 'undo', 'redo']])
                        : Textarea::make('text')->hiddenLabel()->rows(3)->maxLength($limit)->helperText(__('ai.texts.limit', ['max' => $limit])),
                ];
            })
            ->action(function (array $arguments, array $data): void {
                $rule = ContentRule::from($arguments['field']);
                $locale = (string) $arguments['locale'];
                $text = trim((string) ($data['text'] ?? ''));
                $text = trim(strip_tags($text)) === '' ? '' : $text;
                try {
                    filled($arguments['channel'] ?? null)
                        ? app(ChannelTexts::class)->set($this->record, (string) $arguments['channel'], $rule->field(), $locale, $text, LocalizedValueOrigin::Manual, $this->textUser()->id)
                        : app(ProductLocalizedValueWriter::class)->set($this->record, $rule->field(), $locale, $text, LocalizedValueOrigin::Manual, actorId: $this->textUser()->id);
                } catch (LocalizedValueException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }
                $this->showStoredText($rule, $locale);
                Notification::make()->success()->title(__('ai.texts.notifications.changed'))->send();
            });
    }

    public function acceptTextAction(): Action
    {
        return $this->textDecision('acceptText', 'accept', 'accepted')->label(fn (array $arguments): string => __('ai.texts.actions.'.($arguments['replaces'] ?? false ? 'replace' : 'accept')))->button()->size('sm');
    }

    public function declineTextAction(): Action
    {
        return $this->textDecision('declineText', 'decline', 'declined')->label(fn (array $arguments): string => __('ai.texts.actions.'.($arguments['replaces'] ?? false ? 'keep' : 'decline')))->button()->size('sm')->color('gray');
    }

    public function undoTextAction(): Action
    {
        return $this->textDecision('undoText', 'undo', 'undone')->label(__('ai.texts.actions.undo'))->link()->color('gray')->requiresConfirmation();
    }

    /** The exception of this product. */
    public function textRulesAction(): Action
    {
        return Action::make('textRules')
            ->label(__('ai.texts.actions.rules_of_product'))
            ->link()
            ->visible(BuyerVoiceActions::isAllowed(...))
            ->modalWidth(Width::Large)
            ->modalHeading(__('ai.texts.actions.rules_of_product'))
            ->modalDescription(__('ai.texts.product_rules_hint'))
            ->fillForm(fn (): array => [
                ...array_fill_keys(ContentRule::switchableValues(), TextSettings::INHERIT),
                ...TextSettings::rules((array) ProductContentSetting::query()->where('product_id', $this->record->getKey())->first()?->rules),
            ])
            ->schema(fn (): array => array_map(
                static fn (ContentRule $rule): ToggleButtons => ToggleButtons::make($rule->value)->label($rule->label())->grouped()->options([
                    TextSettings::INHERIT => __('ai.texts.set_state.inherit'), TextSettings::ON => __('ai.texts.set_state.on'), TextSettings::OFF => __('ai.texts.set_state.off'),
                ]),
                ContentRule::switchable(),
            ))
            ->action(function (array $data): void {
                $this->textUser();
                $key = ['workspace_id' => $this->textWorkspace()->id, 'product_id' => $this->record->getKey()];
                $rules = TextSettings::rules($data);
                $rules === []
                    ? ProductContentSetting::query()->where($key)->delete()
                    : ProductContentSetting::query()->updateOrCreate($key, ['rules' => $rules]);
                Notification::make()->success()->title(__('ai.texts.notifications.rules'))->send();
            });
    }

    private function textDecision(string $name, string $method, string $message): Action
    {
        return Action::make($name)
            ->visible(BuyerVoiceActions::isAllowed(...))
            ->action(function (array $arguments) use ($method, $message): void {
                $workspace = $this->textWorkspace();
                $proposal = ProductTextProposal::query()->where('product_id', $this->record->getKey())->findOrFail((string) $arguments['proposal']);
                $done = app(TextWork::class)->{$method}($workspace, $this->textUser(), [$proposal->id]);
                $this->showStoredText(ContentRule::from($proposal->field->value), $proposal->locale);
                Notification::make()->status($done === 1 ? 'success' : 'warning')
                    ->title($done === 1 ? __('ai.texts.notifications.'.$message.'_one') : __('ai.texts.notifications.left', ['count' => 1]))->send();
            });
    }

    /** @param array<string, mixed> $arguments */
    private function storedText(array $arguments): ?string
    {
        return app(ProductTextWriter::class)->texts(
            $this->record->refresh(), ContentRule::from($arguments['field'])->field(), filled($arguments['channel'] ?? null) ? (string) $arguments['channel'] : null,
        )[$arguments['locale']] ?? null;
    }

    /** The form above holds the same text in the main language, and saving it must not bring the old one back. */
    private function showStoredText(ContentRule $rule, string $locale): void
    {
        $this->record->refresh();
        if ($locale === app(ContentLocaleResolver::class)->primary($this->textWorkspace())) {
            $this->refreshFormData([$rule->field()->projectionColumn()]);
        }
    }

    private function textWorkspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }

    private function textUser(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && BuyerVoiceActions::isAllowed(), 403);

        return $user;
    }
}
