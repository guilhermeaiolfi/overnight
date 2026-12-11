<?php

declare(strict_types=1);

namespace ON\Testing\Http;

use function array_key_exists;
use function explode;
use function implode;
use function is_array;
use function json_decode;
use const JSON_ERROR_NONE;
use function json_last_error;
use function json_last_error_msg;
use function mb_substr;
use ON\Testing\Query\QueryLog;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;
use function sprintf;
use function str_contains;
use function strlen;

final class TestResponse
{
	private ?string $cachedBody = null;

	private bool $jsonDecoded = false;

	private mixed $decodedJson = null;

	public function __construct(
		private readonly ResponseInterface $response,
		private readonly QueryLog $queries = new QueryLog(),
	) {
	}

	public function raw(): ResponseInterface
	{
		return $this->response;
	}

	public function status(): int
	{
		return $this->response->getStatusCode();
	}

	public function body(): string
	{
		if ($this->cachedBody !== null) {
			return $this->cachedBody;
		}

		$stream = $this->response->getBody();
		if ($stream->isSeekable()) {
			$stream->rewind();
		}

		return $this->cachedBody = (string) $stream;
	}

	public function header(string $name): string
	{
		return $this->response->getHeaderLine($name);
	}

	/**
	 * @return array<string, list<string>>
	 */
	public function headers(): array
	{
		return $this->response->getHeaders();
	}

	public function queries(): QueryLog
	{
		return $this->queries;
	}

	public function json(?string $path = null): mixed
	{
		$decoded = $this->decodeJson();
		if ($path === null || $path === '') {
			return $decoded;
		}

		[$found, $value] = $this->resolveJsonPath($decoded, $path);
		if (! $found) {
			Assert::fail(sprintf(
				"JSON path '%s' does not exist in response body: %s",
				$path,
				$this->bodySnippet()
			));
		}

		return $value;
	}

	public function assertStatus(int $expected): self
	{
		$actual = $this->status();
		Assert::assertSame(
			$expected,
			$actual,
			sprintf(
				'Expected HTTP status %d, received %d. Body: %s',
				$expected,
				$actual,
				$this->bodySnippet()
			)
		);

		return $this;
	}

	public function assertSuccessful(): self
	{
		$status = $this->status();
		Assert::assertTrue(
			$status >= 200 && $status < 300,
			sprintf('Expected 2xx HTTP status, received %d. Body: %s', $status, $this->bodySnippet())
		);

		return $this;
	}

	public function assertOk(): self
	{
		return $this->assertStatus(200);
	}

	public function assertCreated(): self
	{
		return $this->assertStatus(201);
	}

	public function assertAccepted(): self
	{
		return $this->assertStatus(202);
	}

	public function assertNoContent(): self
	{
		return $this->assertStatus(204);
	}

	public function assertRedirect(?string $location = null): self
	{
		$status = $this->status();
		Assert::assertContains(
			$status,
			[301, 302, 303, 307, 308],
			sprintf('Expected redirect status code, received %d. Body: %s', $status, $this->bodySnippet())
		);

		if ($location !== null) {
			$this->assertHeader('Location', $location);
		}

		return $this;
	}

	public function assertBadRequest(): self
	{
		return $this->assertStatus(400);
	}

	public function assertUnauthorized(): self
	{
		return $this->assertStatus(401);
	}

	public function assertForbidden(): self
	{
		return $this->assertStatus(403);
	}

	public function assertNotFound(): self
	{
		return $this->assertStatus(404);
	}

	public function assertMethodNotAllowed(): self
	{
		return $this->assertStatus(405);
	}

	public function assertUnprocessable(): self
	{
		return $this->assertStatus(422);
	}

	public function assertTooManyRequests(): self
	{
		return $this->assertStatus(429);
	}

	public function assertServerError(): self
	{
		return $this->assertStatus(500);
	}

	public function assertHeader(string $name, ?string $expected = null): self
	{
		Assert::assertTrue(
			$this->response->hasHeader($name),
			sprintf('Expected header "%s" to be present on response.', $name)
		);

		if ($expected !== null) {
			Assert::assertSame(
				$expected,
				$this->header($name),
				sprintf('Header "%s" value mismatch.', $name)
			);
		}

		return $this;
	}

	public function assertHeaderMissing(string $name): self
	{
		Assert::assertFalse(
			$this->response->hasHeader($name),
			sprintf('Expected header "%s" not to be present on response.', $name)
		);

		return $this;
	}

	public function assertSee(string $needle): self
	{
		Assert::assertStringContainsString($needle, $this->body());

		return $this;
	}

	public function assertDontSee(string $needle): self
	{
		Assert::assertStringNotContainsString($needle, $this->body());

		return $this;
	}

	/**
	 * @param array<array-key, mixed>|null $subset
	 */
	public function assertJson(?array $subset = null): self
	{
		$data = $this->decodeJsonArray();
		if ($subset !== null) {
			$this->assertArraySubsetMatches($subset, $data);
		}

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $expected
	 */
	public function assertExactJson(array $expected): self
	{
		Assert::assertSame($expected, $this->decodeJsonArray());

		return $this;
	}

	public function assertJsonPath(string $path, mixed $expected): self
	{
		Assert::assertSame(
			$expected,
			$this->json($path),
			sprintf('JSON path "%s" did not match expected value.', $path)
		);

		return $this;
	}

	public function assertJsonPathExists(string $path): self
	{
		[$found] = $this->resolveJsonPath($this->decodeJson(), $path);
		Assert::assertTrue(
			$found,
			sprintf("Expected JSON path '%s' to exist in body: %s", $path, $this->bodySnippet())
		);

		return $this;
	}

	public function assertJsonPathMissing(string $path): self
	{
		[$found] = $this->resolveJsonPath($this->decodeJson(), $path);
		Assert::assertFalse(
			$found,
			sprintf("Expected JSON path '%s' to be missing in body: %s", $path, $this->bodySnippet())
		);

		return $this;
	}

	public function assertJsonCount(int $count, ?string $path = null): self
	{
		$target = $path === null || $path === '' ? $this->decodeJsonArray() : $this->json($path);
		Assert::assertIsArray(
			$target,
			sprintf('Expected JSON target "%s" to be an array.', $path ?? '$')
		);
		Assert::assertCount($count, $target);

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $structure
	 */
	public function assertJsonStructure(array $structure, ?string $path = null): self
	{
		$target = $path === null || $path === '' ? $this->decodeJsonArray() : $this->json($path);
		Assert::assertIsArray(
			$target,
			sprintf('Expected JSON target "%s" to be an array.', $path ?? '$')
		);

		$this->assertStructureMatches($structure, $target, $path ?? '');

		return $this;
	}

	public function assertGraphQLNoErrors(): self
	{
		$this->assertOk();
		$data = $this->decodeJsonArray();
		$errors = $data['errors'] ?? null;

		if (is_array($errors) && $errors !== []) {
			$messages = [];
			foreach ($errors as $error) {
				if (is_array($error) && isset($error['message'])) {
					$messages[] = (string) $error['message'];
				}
			}

			Assert::fail(
				'Expected GraphQL response without errors, got: '
				. ($messages !== [] ? implode('; ', $messages) : $this->bodySnippet())
			);
		}

		return $this;
	}

	public function assertGraphQLError(?string $messageContains = null): self
	{
		$data = $this->decodeJsonArray();
		$errors = $data['errors'] ?? null;

		Assert::assertIsArray($errors, 'Expected GraphQL response to contain an "errors" array. Body: ' . $this->bodySnippet());
		Assert::assertNotEmpty($errors, 'Expected GraphQL response to contain at least one error.');

		if ($messageContains !== null) {
			$matched = false;
			$messages = [];
			foreach ($errors as $error) {
				if (is_array($error) && isset($error['message'])) {
					$message = (string) $error['message'];
					$messages[] = $message;
					if (str_contains($message, $messageContains)) {
						$matched = true;
					}
				}
			}

			Assert::assertTrue(
				$matched,
				sprintf(
					"Expected a GraphQL error containing '%s', got: %s",
					$messageContains,
					implode('; ', $messages)
				)
			);
		}

		return $this;
	}

	public function assertGraphQLData(string $path, mixed $expected): self
	{
		$this->assertGraphQLNoErrors();

		return $this->assertJsonPath($path === '' ? 'data' : 'data.' . $path, $expected);
	}

	public function assertQueryCount(int $expected, bool $includeTransactionControl = false): self
	{
		$this->queries->assertCount($expected, $includeTransactionControl);

		return $this;
	}

	public function assertQueryCountLessThan(int $maxExclusive, bool $includeTransactionControl = false): self
	{
		$this->queries->assertCountLessThan($maxExclusive, $includeTransactionControl);

		return $this;
	}

	public function assertQueryCountAtMost(int $maxInclusive, bool $includeTransactionControl = false): self
	{
		$this->queries->assertCountAtMost($maxInclusive, $includeTransactionControl);

		return $this;
	}

	public function assertNoDuplicateQueries(bool $includeTransactionControl = false): self
	{
		$this->queries->assertNoDuplicateQueries($includeTransactionControl);

		return $this;
	}

	private function decodeJson(): mixed
	{
		if ($this->jsonDecoded) {
			return $this->decodedJson;
		}

		$decoded = json_decode($this->body(), true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			Assert::fail(sprintf(
				'Response body is not valid JSON (%s): %s',
				json_last_error_msg(),
				$this->bodySnippet()
			));
		}

		$this->jsonDecoded = true;
		$this->decodedJson = $decoded;

		return $decoded;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private function decodeJsonArray(): array
	{
		$decoded = $this->decodeJson();
		Assert::assertIsArray($decoded, 'Expected JSON response body to decode to an array/object.');

		return $decoded;
	}

	/**
	 * @return array{0: bool, 1: mixed}
	 */
	private function resolveJsonPath(mixed $data, string $path): array
	{
		if ($path === '') {
			return [true, $data];
		}

		$current = $data;
		foreach (explode('.', $path) as $segment) {
			if (! is_array($current) || ! array_key_exists($segment, $current)) {
				return [false, null];
			}
			$current = $current[$segment];
		}

		return [true, $current];
	}

	/**
	 * @param array<array-key, mixed> $expected
	 * @param array<array-key, mixed> $actual
	 */
	private function assertArraySubsetMatches(array $expected, array $actual, string $prefix = ''): void
	{
		foreach ($expected as $key => $value) {
			$path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
			Assert::assertArrayHasKey($key, $actual, sprintf('Expected JSON key "%s" to exist.', $path));

			if (is_array($value)) {
				Assert::assertIsArray($actual[$key], sprintf('Expected JSON key "%s" to be an array.', $path));
				$this->assertArraySubsetMatches($value, $actual[$key], $path);

				continue;
			}

			Assert::assertSame(
				$value,
				$actual[$key],
				sprintf('JSON mismatch at "%s".', $path)
			);
		}
	}

	/**
	 * @param array<array-key, mixed> $structure
	 * @param array<array-key, mixed> $data
	 */
	private function assertStructureMatches(array $structure, array $data, string $prefix): void
	{
		foreach ($structure as $key => $value) {
			if ($key === '*' && is_array($value)) {
				foreach ($data as $index => $item) {
					$itemPath = ($prefix === '' ? '' : $prefix . '.') . (string) $index;
					Assert::assertIsArray($item, sprintf('Expected JSON item "%s" to be an array/object.', $itemPath));
					$this->assertStructureMatches($value, $item, $itemPath);
				}

				continue;
			}

			if (is_array($value)) {
				$keyName = (string) $key;
				$fullPath = $prefix === '' ? $keyName : $prefix . '.' . $keyName;
				Assert::assertArrayHasKey($keyName, $data, sprintf('Expected JSON key "%s" to exist.', $fullPath));
				Assert::assertIsArray($data[$keyName], sprintf('Expected JSON key "%s" to be an array/object.', $fullPath));
				$this->assertStructureMatches($value, $data[$keyName], $fullPath);

				continue;
			}

			$fieldKey = (string) $value;
			$fullPath = $prefix === '' ? $fieldKey : $prefix . '.' . $fieldKey;
			Assert::assertArrayHasKey($fieldKey, $data, sprintf('Expected JSON key "%s" to exist.', $fullPath));
		}
	}

	private function bodySnippet(int $limit = 500): string
	{
		$body = $this->body();
		if ($body === '') {
			return '<empty>';
		}

		return strlen($body) <= $limit
			? $body
			: mb_substr($body, 0, $limit) . '...';
	}
}
