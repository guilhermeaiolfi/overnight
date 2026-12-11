<?php

declare(strict_types=1);

namespace ON\DB\DebugPDO;

interface QueryRecorderInterface
{
	public function record(DebugStatement $statement): void;
}
