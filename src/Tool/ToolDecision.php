<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tool;

enum ToolDecision
{
    case Allow;
    case Confirm;
    case Deny;
}
