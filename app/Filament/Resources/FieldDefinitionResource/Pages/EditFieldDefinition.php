<?php

namespace App\Filament\Resources\FieldDefinitionResource\Pages;

use App\Filament\Resources\FieldDefinitionResource;
use Filament\Resources\Pages\Page;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;

/** The old address of a field. The card itself is one for the whole platform and stands beside the list. */
class EditFieldDefinition extends Page
{
    protected static string $resource = FieldDefinitionResource::class;

    public function mount(string $record): void
    {
        throw new HttpResponseException(new RedirectResponse(FieldDefinitionResource::getUrl('index', ['field' => $record])));
    }
}
