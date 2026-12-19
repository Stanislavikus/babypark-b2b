<?php

namespace App\Support\Sync\FieldOptionMappingReadModel;

final class FieldOptionMappingRowState
{
    public const MAPPED = 'mapped';

    public const UNMAPPED = 'unmapped';

    public const EXTERNAL_VALUE_UNAVAILABLE = 'external_value_unavailable';

    public const EXTERNAL_VALUE_VERIFICATION_FAILED = 'external_value_verification_failed';
}
