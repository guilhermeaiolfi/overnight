<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use ON\DataIntegration\BehaviorAction;

enum SoftDeletePermission implements BehaviorAction
{
	case ViewTrashed;
	case Restore;
	case ForceDelete;

	public function behavior(): string
	{
		return SoftDeletes::class;
	}
}
