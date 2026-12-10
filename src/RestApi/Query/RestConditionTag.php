<?php

declare(strict_types=1);

namespace ON\RestApi\Query;

enum RestConditionTag: string
{
	/** Conditions originating from HTTP REST query parameters (`filter`, `search`). */
	case REQUEST = 'restapi.request';

	/** Structured `filter` predicates parsed from REST requests. */
	case FILTER = 'restapi.request.filter';

	/** Full-text `search` predicates parsed from REST requests. */
	case SEARCH = 'restapi.request.search';
}
