<?php

namespace App\Filament\Resources\FieldDefinitionResource\Pages;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Filament\Resources\FieldDefinitionResource;
use App\Models\ProductType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Support\Fields\FieldAssignmentLevel;
use App\Support\Fields\FieldDefinitionCodeGenerator;
use App\Support\Fields\FieldDefinitionGovernance;
use App\Support\Workspace\WorkspaceContext;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateFieldDefinition extends CreateRecord
{
    protected static string $resource = FieldDefinitionResource::class;

    public ?string $lastSuggestedCode = null;

    public static function canAccess(array $parameters = []): bool
    {
        return FieldDefinitionResource::getCreateAuthorizationResponse()->allowed();
    }

    public function form(Schema $schema): Schema
    {
        $governance = app(FieldDefinitionGovernance::class);
        $user = auth()->user();
        $workspace = app(WorkspaceContext::class)->current();
        $scopes = $user instanceof User ? $governance->creatableScopes($user, $workspace) : [];
        $isPlatformOwner = $user instanceof User && FieldDefinitionGovernance::isPlatformOwner($user);

        $scopeOptions = collect($scopes)->mapWithKeys(
            fn (AttributeScope $scope): array => [$scope->value => match ($scope) {
                AttributeScope::PlatformLibrary => 'Бібліотека платформи (для всіх компаній)',
                AttributeScope::WorkspaceCustom => 'Моє поле (тільки ця компанія)',
                default => $scope->label(),
            }],
        )->all();

        $dataTypeOptions = collect(app(FieldDefinitionMutationService::class)->creatableDataTypes())
            ->mapWithKeys(fn (AttributeDataType $type): array => [$type->value => $type->label()])
            ->all();

        return $schema->components([
            Wizard::make([
                Step::make('Назва')
                    ->schema([
                        TextInput::make('localized_labels.uk')
                            ->label('Назва (українською)')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                                if (! is_string($state) || $state === '') {
                                    return;
                                }

                                $this->applySuggestedCodeFromTitle($get, $set, $state);
                            }),
                        TextInput::make('localized_labels.ru')
                            ->label('Назва (російською)')
                            ->maxLength(255),
                        TextInput::make('localized_labels.en')
                            ->label('Назва (англійською)')
                            ->maxLength(255),
                        TextInput::make('code')
                            ->label('Код поля')
                            ->required()
                            ->maxLength(64)
                            ->helperText('Не змінюється після створення. Для полів компанії код починається з c_.'),
                    ]),
                Step::make('Тип даних')
                    ->schema([
                        Select::make('data_type')
                            ->label('Тип даних')
                            ->options($dataTypeOptions)
                            ->required()
                            ->live()
                            ->native(false),
                        ...FieldDefinitionResource::measureComponents(),
                    ]),
                Step::make('Рівень')
                    ->schema([
                        Select::make('assignment_level')
                            ->label('Рівень')
                            ->options(collect(FieldAssignmentLevel::cases())->mapWithKeys(
                                fn (FieldAssignmentLevel $level): array => [$level->value => $level->label()],
                            )->all())
                            ->required()
                            ->native(false),
                    ]),
                Step::make('Група')
                    ->schema([
                        Select::make('field_group')
                            ->label('Група')
                            ->options(FieldDefinitionResource::productFieldGroupOptions())
                            ->required()
                            ->native(false),
                    ]),
                Step::make('Тип товару')
                    ->schema([
                        Select::make('product_type_id')
                            ->label('Додати до типу товару')
                            ->placeholder('Не обирати (поле зʼявиться після розміщення в типі)')
                            ->options(function (): array {
                                return ProductType::query()
                                    ->where('status', 'active')
                                    ->orderByDesc('is_default')
                                    ->orderBy('code')
                                    ->get()
                                    ->mapWithKeys(fn (ProductType $type): array => [
                                        $type->id => $type->localized_labels['uk']
                                            ?? $type->localized_labels['en']
                                            ?? $type->code,
                                    ])
                                    ->all();
                            })
                            ->native(false),
                    ]),
                Step::make('Походження')
                    ->schema([
                        ...count($scopeOptions) === 1
                            ? [
                                Hidden::make('scope')
                                    ->default(array_key_first($scopeOptions)),
                            ]
                            : [
                                Select::make('scope')
                                    ->label('Походження поля')
                                    ->options($scopeOptions)
                                    ->required()
                                    ->native(false)
                                    ->live()
                                    ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                                        $this->applySuggestedCodeFromScope($get, $set, $state);
                                    }),
                            ],
                        Checkbox::make('confirm_distinct_field')
                            ->label('Це інше поле (не дублікат існуючого)')
                            ->helperText('Обовʼязково, якщо система попередила про схожі назви.'),
                    ]),
            ])->columnSpanFull(),
        ]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $workspace = app(WorkspaceContext::class)->current();
        if (! $workspace instanceof Workspace) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $scope = AttributeScope::tryFrom((string) ($data['scope'] ?? AttributeScope::WorkspaceCustom->value));
        $dataType = AttributeDataType::tryFrom((string) ($data['data_type'] ?? ''));
        $assignment = FieldAssignmentLevel::tryFrom((string) ($data['assignment_level'] ?? ''));

        if ($scope === null || $dataType === null || $assignment === null) {
            throw $this->formValidationException(ValidationException::withMessages([
                'data_type' => 'Заповніть усі кроки майстра.',
            ]));
        }

        $labels = [
            'uk' => trim((string) ($data['localized_labels']['uk'] ?? '')),
            'ru' => filled($data['localized_labels']['ru'] ?? null) ? trim((string) $data['localized_labels']['ru']) : null,
            'en' => filled($data['localized_labels']['en'] ?? null) ? trim((string) $data['localized_labels']['en']) : null,
        ];

        $payload = new CreateFieldData(
            scope: $scope,
            code: strtolower(trim((string) ($data['code'] ?? ''))),
            localizedLabels: $labels,
            dataType: $dataType,
            assignmentLevel: $assignment,
            fieldGroup: (string) ($data['field_group'] ?? 'characteristics'),
            productTypeId: filled($data['product_type_id'] ?? null) ? (string) $data['product_type_id'] : null,
            confirmDistinctField: (bool) ($data['confirm_distinct_field'] ?? false),
            unit: filled($data['unit'] ?? null) ? (string) $data['unit'] : null,
            tolerancePercent: (float) ($data['tolerance_percent'] ?? 0),
            isSafety: (bool) ($data['is_safety'] ?? false),
            otherMeasures: array_values((array) ($data['other_measures'] ?? [])),
        );

        try {
            $definition = app(FieldDefinitionMutationService::class)->create($actor, $workspace, $payload);
        } catch (ValidationException $exception) {
            throw $this->formValidationException($exception);
        }

        session()->flash('field_definition_created_notice', $this->placementNotice($workspace, $payload->productTypeId, $definition->code));

        return $definition;
    }

    private function formValidationException(ValidationException $exception): ValidationException
    {
        $messages = [];

        foreach ($exception->errors() as $field => $fieldMessages) {
            $messages[str_starts_with($field, 'data.') ? $field : 'data.'.$field] = $fieldMessages;
        }

        return ValidationException::withMessages($messages);
    }

    private function applySuggestedCodeFromTitle(callable $get, callable $set, string $ukTitle): void
    {
        $scope = AttributeScope::tryFrom((string) $get('scope')) ?? AttributeScope::WorkspaceCustom;

        if (! $this->shouldReplaceCodeWithSuggestion((string) ($get('code') ?? ''))) {
            return;
        }

        $this->assignSuggestedCode($set, $ukTitle, $scope);
    }

    private function applySuggestedCodeFromScope(callable $get, callable $set, mixed $scopeState): void
    {
        $uk = (string) ($get('localized_labels.uk') ?? '');

        if ($uk === '') {
            return;
        }

        $scope = AttributeScope::tryFrom((string) $scopeState) ?? AttributeScope::WorkspaceCustom;

        if (! $this->shouldReplaceCodeWithSuggestion((string) ($get('code') ?? ''))) {
            return;
        }

        $this->assignSuggestedCode($set, $uk, $scope);
    }

    private function shouldReplaceCodeWithSuggestion(string $currentCode): bool
    {
        if ($currentCode === '') {
            return true;
        }

        if ($this->lastSuggestedCode === null) {
            return false;
        }

        return $currentCode === $this->lastSuggestedCode;
    }

    private function assignSuggestedCode(callable $set, string $ukTitle, AttributeScope $scope): void
    {
        $suggested = FieldDefinitionCodeGenerator::suggestFromUkTitle($ukTitle, $scope);
        $set('code', $suggested);
        $this->lastSuggestedCode = $suggested;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return session()->pull('field_definition_created_notice', 'Поле створено.');
    }

    private function placementNotice(Workspace $workspace, ?string $productTypeId, string $code): string
    {
        if ($productTypeId === null) {
            return "Поле «{$code}» створено. Щоб воно зʼявилось у картці товару, додайте його до типу товару (Product Type).";
        }

        $type = ProductType::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($productTypeId)
            ->first();
        $typeLabel = $type?->localized_labels['uk'] ?? $type?->code ?? 'обраний тип';

        return "Поле «{$code}» створено й розміщено в типі товару «{$typeLabel}».";
    }
}
