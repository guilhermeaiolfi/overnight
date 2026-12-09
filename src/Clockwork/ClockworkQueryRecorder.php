<?php

declare(strict_types=1);

namespace ON\Clockwork;

use Clockwork\Helpers\Serializer;
use Clockwork\Helpers\StackFilter;
use Clockwork\Helpers\StackTrace;
use Clockwork\Support\Vanilla\Clockwork;

class ClockworkQueryRecorder
{
	public static function record(string $query, ?array $parameters = null, float $duration = 0.0): void
	{
		$clockwork = Clockwork::instance();
		if (! $clockwork instanceof Clockwork) {
			return;
		}

		$filter = StackFilter::make()
			->isNotVendor([ 'itsgoingd', 'guilhermeaiolfi', 'league' ])
			->isNotNamespace([ 'Clockwork', 'League', 'Invoker' ])
			->isNotFunction([ 'profileCall', 'emitEvent' ]);

		$trace = StackTrace::get()->resolveViewName()->skip($filter);

		$clockwork->getClockwork()->request()->addDatabaseQuery(
			$query,
			$parameters,
			(int) floor($duration * 1000),
			[
				'trace' => (new Serializer())->trace($trace),
			]
		);
	}
}
