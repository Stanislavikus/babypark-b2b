<?php

namespace App\Filament\Pages\Ai;

use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** A process whose settings are one form: every field says where its value comes from and can return to the standard. */
abstract class ProcessFormPage extends ProcessPage
{
    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @return array<string, list<string>> keys of the settings by section of the screen */
    abstract protected function groups(): array;

    /** Prefix of the texts: `fields.<key>`, `hints.<key>`, `groups.<group>`. */
    abstract protected function texts(): string;

    abstract protected function component(string $key): Field;

    protected function isCollapsed(string $group): bool
    {
        return false;
    }

    /** @return array<Component> what a section shows under its settings */
    protected function extras(string $group): array
    {
        return [];
    }

    protected function load(array $settings): void
    {
        $this->form->fill($settings);
    }

    protected function input(): array
    {
        return $this->form->getState();
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];
        foreach ($this->groups() as $group => $keys) {
            $sections[] = Section::make(__($this->texts().'.groups.'.$group))
                ->collapsible()
                ->collapsed($this->isCollapsed($group))
                ->schema([...array_map($this->field(...), $keys), ...$this->extras($group)]);
        }

        return $schema->components($sections)->statePath('data');
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    /** @return array<string, mixed> settings of the screen, saved or not */
    protected function edited(): array
    {
        $base = $this->base();
        $editable = array_filter($this->data ?? [], fn (string $key): bool => ! $this->isLocked($key), ARRAY_FILTER_USE_KEY);

        return static::settingsClass()::normalize([...$base, ...$editable]);
    }

    /** @return array<string, array{active: string, edited: string}> settings that differ from the version in force */
    protected function changes(): array
    {
        $changes = [];
        $edited = $this->edited();

        foreach ($this->active() as $key => $value) {
            if ($value !== $edited[$key]) {
                $changes[$key] = $this->isWords($key)
                    ? [
                        'active' => __('ai.keywords.words_count', ['count' => count($value)]),
                        'edited' => trim(self::wordList('+', array_diff($edited[$key], $value)).' '.self::wordList('−', array_diff($value, $edited[$key]))),
                    ]
                    : ['active' => $this->display($key, $value), 'edited' => $this->display($key, $edited[$key])];
            }
        }

        return $changes;
    }

    /** A list of words is compared word by word. */
    protected function isWords(string $key): bool
    {
        return str_ends_with($key, '_words') || in_array($key, ['foreign_brands', 'always_keep'], true);
    }

    protected function display(string $key, mixed $value): string
    {
        return is_bool($value) ? ($value ? __('ai.keywords.yes') : __('ai.keywords.no')) : (string) $value;
    }

    protected function isLocked(string $key): bool
    {
        return $this->levelWorkspace() !== null && in_array($key, static::settingsClass()::platformOnly(), true);
    }

    protected function isChangedByWorkspace(string $key): bool
    {
        return $this->levelWorkspace() !== null
            && $this->edited()[$key] !== $this->base()[$key];
    }

    /** Where the value of a field comes from. */
    protected function hintOf(string $key): string
    {
        return __('ai.keywords.access.'.match (true) {
            $this->isLocked($key) => 'platform',
            $this->isChangedByWorkspace($key) => 'changed',
            $this->levelWorkspace() !== null => 'standard',
            in_array($key, static::settingsClass()::platformOnly(), true) => 'platform',
            default => 'workspace',
        });
    }

    private function field(string $key): Field
    {
        return $this->component($key)
            ->label(__($this->texts().'.fields.'.$key))
            ->helperText(__($this->texts().'.hints.'.$key))
            ->live(debounce: 500)
            ->disabled(fn (): bool => $this->isLocked($key))
            ->hint(fn (): string => $this->hintOf($key))
            ->hintColor(fn (): string => $this->isChangedByWorkspace($key) ? 'warning' : 'gray')
            ->hintIcon(fn (): ?string => $this->isLocked($key) ? 'heroicon-m-lock-closed' : null)
            ->hintAction(
                Action::make('reset_'.$key)
                    ->label(__('ai.keywords.actions.reset'))
                    ->visible(fn (): bool => $this->isChangedByWorkspace($key))
                    ->action(function () use ($key): void {
                        $this->data[$key] = $this->base()[$key];
                    }),
            );
    }

    /** @param array<string> $words */
    private static function wordList(string $sign, array $words): string
    {
        return implode(' ', array_map(static fn (string $word): string => $sign.$word, $words));
    }
}
