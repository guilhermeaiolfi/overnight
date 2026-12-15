<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

enum SoftDeletePermission
{
	case ViewTrashed;
	case Restore;
	case ForceDelete;
}
