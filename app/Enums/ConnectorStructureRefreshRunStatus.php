<?php

namespace App\Enums;

enum ConnectorStructureRefreshRunStatus: string
{
    case Running = 'running';
    case Success = 'success';
    case Failed = 'failed';
}
