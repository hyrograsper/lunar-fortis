<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Support;

enum LedgerType: string
{
    case Intent = 'intent';
    case Capture = 'capture';
    case Refund = 'refund';
}
