<?php

namespace Hyrograsper\LunarFortis\Enums;

enum TransactionLookupStatus: string
{
    case Found = 'found';
    case NotFound = 'not_found';
    case Failed = 'failed';
}
