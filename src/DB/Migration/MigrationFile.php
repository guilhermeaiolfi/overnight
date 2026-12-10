<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use RuntimeException;

final readonly class MigrationFile
{
	public function __construct(
		public string $version,
		public string $path,
	) {
	}

	public function load(): MigrationInterface
	{
		if (! is_file($this->path)) {
			throw new RuntimeException(sprintf('Migration file "%s" does not exist.', $this->path));
		}

		$migration = require $this->path;
		if (! $migration instanceof MigrationInterface) {
			throw new RuntimeException(sprintf(
				'Migration file "%s" must return an instance of %s.',
				$this->path,
				MigrationInterface::class,
			));
		}

		return $migration;
	}

	public function checksum(): string
	{
		$contents = @file_get_contents($this->path);
		if ($contents === false) {
			throw new RuntimeException(sprintf('Unable to read migration file "%s".', $this->path));
		}

		$normalized = self::normalizePhpForChecksum($contents);

		return hash('sha256', $normalized);
	}

	private static function normalizePhpForChecksum(string $contents): string
	{
		if (! function_exists('token_get_all')) {
			return trim(preg_replace('/\s+/', ' ', $contents) ?? $contents);
		}

		$tokens = token_get_all($contents);
		$buffer = '';
		$endsWithSpace = false;

		foreach ($tokens as $token) {
			if (is_array($token)) {
				[$id, $text] = $token;
				if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
					if (! $endsWithSpace && $buffer !== '') {
						$buffer .= ' ';
						$endsWithSpace = true;
					}

					continue;
				}
				$buffer .= $text;
				$endsWithSpace = false;

				continue;
			}

			$buffer .= $token;
			$endsWithSpace = false;
		}

		return trim($buffer);
	}
}
