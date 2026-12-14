<?php

declare(strict_types=1);

namespace ON\Auth;

enum Action: string
{
	case List = 'list';
	case Get = 'get';
	case Create = 'create';
	case Update = 'update';
	case Delete = 'delete';
	case Restore = 'restore';
	case ForceDelete = 'forceDelete';
	case ViewTrashed = 'viewTrashed';
}
