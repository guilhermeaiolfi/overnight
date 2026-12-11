<?php

declare(strict_types=1);

namespace ON\Testing;

use LogicException;
use ON\Testing\Console\ConsoleTestResult;
use ON\Testing\Event\EventRecorder;
use ON\Testing\Fixture\RegistryFixture;
use ON\Testing\Http\TestResponse;
use ON\Testing\Query\QueryLog;
use PHPUnit\Framework\Attributes\After;

trait InteractsWithTestApplication
{
	protected ?TestApplication $testApp = null;

	/**
	 * @param array<string, mixed>|callable(TestApplicationBuilder): void $config
	 */
	protected function bootApp(array|callable $config = []): TestApplication
	{
		$this->testApp?->tearDown();

		return $this->testApp = TestApplication::boot($config);
	}

	protected function testApp(): TestApplication
	{
		if ($this->testApp === null) {
			throw new LogicException('TestApplication is not booted. Call $this->bootApp(...) first.');
		}

		return $this->testApp;
	}

	#[After]
	protected function tearDownTestApplication(): void
	{
		if ($this->testApp !== null) {
			$this->testApp->tearDown();
			$this->testApp = null;
		}
	}

	protected function actingAs(mixed $user): TestApplication
	{
		return $this->testApp()->actingAs($user);
	}

	protected function actingAsGuest(): TestApplication
	{
		return $this->testApp()->actingAsGuest();
	}

	/**
	 * @param array<string, string> $headers
	 */
	protected function withHeaders(array $headers): TestApplication
	{
		return $this->testApp()->withHeaders($headers);
	}

	protected function withHeader(string $name, string $value): TestApplication
	{
		return $this->testApp()->withHeader($name, $value);
	}

	protected function withoutHeaders(): TestApplication
	{
		return $this->testApp()->withoutHeaders();
	}

	protected function fake(string $id, mixed $instance): TestApplication
	{
		return $this->testApp()->fake($id, $instance);
	}

	/**
	 * @template T of object
	 * @param class-string<T>|string $id
	 * @return ($id is class-string<T> ? T : mixed)
	 */
	protected function service(string $id): mixed
	{
		return $this->testApp()->service($id);
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, string> $headers
	 */
	protected function get(string $uri, array $query = [], array $headers = []): TestResponse
	{
		return $this->testApp()->get($uri, $query, $headers);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 * @param array<string, mixed> $files
	 */
	protected function post(string $uri, array $data = [], array $headers = [], array $files = []): TestResponse
	{
		return $this->testApp()->post($uri, $data, $headers, $files);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 */
	protected function put(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->testApp()->put($uri, $data, $headers);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 */
	protected function patch(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->testApp()->patch($uri, $data, $headers);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 */
	protected function delete(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->testApp()->delete($uri, $data, $headers);
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, string> $headers
	 */
	protected function getJson(string $uri, array $query = [], array $headers = []): TestResponse
	{
		return $this->testApp()->getJson($uri, $query, $headers);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	protected function postJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->testApp()->postJson($uri, $data, $headers);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	protected function putJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->testApp()->putJson($uri, $data, $headers);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	protected function patchJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->testApp()->patchJson($uri, $data, $headers);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	protected function deleteJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->testApp()->deleteJson($uri, $data, $headers);
	}

	/**
	 * @param array<string, mixed> $variables
	 * @param array<string, string> $headers
	 */
	protected function graphql(
		string $query,
		array $variables = [],
		?string $operationName = null,
		string $path = '/graphql',
		array $headers = [],
	): TestResponse {
		return $this->testApp()->graphql($query, $variables, $operationName, $path, $headers);
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $options
	 */
	protected function console(string $command, array $input = [], array $options = []): ConsoleTestResult
	{
		return $this->testApp()->console($command, $input, $options);
	}

	protected function fixtures(): RegistryFixture
	{
		return $this->testApp()->fixtures();
	}

	protected function queries(): QueryLog
	{
		return $this->testApp()->queries();
	}

	protected function flushQueries(): TestApplication
	{
		return $this->testApp()->flushQueries();
	}

	protected function events(): EventRecorder
	{
		return $this->testApp()->events();
	}

	protected function flushEvents(): TestApplication
	{
		return $this->testApp()->flushEvents();
	}

	protected function measureQueries(callable $callback): QueryLog
	{
		return $this->testApp()->measureQueries($callback);
	}
}
