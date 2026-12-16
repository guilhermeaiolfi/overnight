<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use ON\Auth\PolicyGate;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Session;
use ON\Data\Query\Scope\ScopeSet;
use ON\Validation\ValidationFailedException;
use Throwable;

/**
 * Shared write lifecycle runner: PolicyGate -> authorized context snapshot ->
 * BehaviorResolver::run() -> Session::flush() with FlushHooks, optional pre-SQL draft validation,
 * ExecutedWriteValidator (beforeCommit), and post-commit hooks.
 */
final readonly class CollectionWriter
{
	public function __construct(
		private PolicyGate $authorization,
		private BehaviorResolver $behaviors,
		private ExecutedWriteValidator $validate,
	) {
	}

	/**
	 * Authorize an operation, snapshot the pre-handle authorized context (so behavior-injected
	 * data never breaks PolicyGate::isCoveredByParent()), and execute inside BehaviorResolver::run().
	 *
	 * @template T
	 * @param Closure(OperationContext): T $execute Receives the pre-handle authorized snapshot
	 * @return T
	 */
	public function run(
		OperationContext $context,
		Closure $execute,
		bool $authorize = true,
	): mixed {
		if ($authorize) {
			$this->authorization->authorize($context);
		}
		$authorized = clone $context;

		return $this->behaviors->run($context, static fn (): mixed => $execute($authorized));
	}

	/**
	 * Flush a staged Session once with FlushHooks, optional pre-SQL draft validation,
	 * beforeCommit ExecutedWriteValidator checks, and afterCommit/afterFlushCommit dispatch.
	 *
	 * @param (Closure(array<string, mixed>, ?string): array<string, mixed>)|null $prepareValues
	 * @param (Closure(ValidationFailedException, ?string): Throwable)|null $mapException
	 */
	public function flush(
		Session $session,
		OperationContext $rootContext,
		ScopeSet $scopes,
		bool $validateDraft = false,
		?Closure $prepareValues = null,
		?Closure $mapException = null,
	): FlushResult {
		$hooks = new FlushHooks($this->behaviors, $rootContext, $scopes);
		$transformer = $validateDraft
			? $this->validate->wrapTransformer($hooks, $prepareValues, $mapException)
			: $hooks;

		try {
			$session->sync();
			$hooks->beforeFlush($session);

			$result = $session->flush(
				transformer: $transformer,
				beforeCommit: function (FlushResult $flushResult) use ($prepareValues, $mapException): void {
					$this->validate->validateFlushResult($flushResult, $prepareValues, $mapException);
				},
			);
		} catch (Throwable $exception) {
			$hooks->afterRollback($exception);

			throw $exception;
		}

		$hooks->afterCommit($result);

		return $result;
	}
}
