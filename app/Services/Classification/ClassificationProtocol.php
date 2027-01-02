<?php

namespace App\Services\Classification;

/** Names and limits of the exchange, version 1 of the scheme. Both sides check the same numbers. */
final class ClassificationProtocol
{
    public const int SCHEMA = 1;

    public const string ENVIRONMENT = 'test';

    public const string MODEL = 'bp.saas.classification';

    public const string TREE = 'receive_tree';

    public const string ASSIGNMENT = 'receive_assignment';

    public const int MAX_NODES = 10_000;

    public const int MAX_NAME = 255;

    public const int MAX_TREE_BYTES = 4 * 1024 * 1024;

    public const int MAX_ASSIGNMENT_BYTES = 16 * 1024;

    public const int MAX_RECEIPT_BYTES = 8 * 1024;

    public const int MAX_NUMBER = 2_147_483_647;
}
