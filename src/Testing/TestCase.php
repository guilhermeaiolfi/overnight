<?php

declare(strict_types=1);

namespace ON\Testing;

use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
	use InteractsWithTestApplication;
}
