<?php

declare(strict_types=1);

namespace ON\Storage\Exception;

use InvalidArgumentException;

final class InvalidStorageKeyException extends InvalidArgumentException implements StorageExceptionInterface
{
}
