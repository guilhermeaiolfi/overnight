<?php

declare(strict_types=1);

namespace ON\Middleware;

use Laminas\Stratigility\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Webmozart\Assert\Assert;
use Whoops\Handler\JsonResponseHandler;
use Whoops\Handler\PrettyPageHandler;
use Whoops\RunInterface;

class WhoopsErrorResponseGenerator
{
	private RunInterface $whoops;

	public function __construct(RunInterface $whoops)
	{
		$this->whoops = $whoops;
	}

	public function __invoke(
		Throwable $e,
		ServerRequestInterface $request,
		ResponseInterface $response
	): ResponseInterface {
		// Walk through all handlers
		foreach ($this->whoops->getHandlers() as $handler) {
			// Add fancy data for the PrettyPageHandler
			if ($handler instanceof PrettyPageHandler) {
				$this->prepareWhoopsHandler($request, $handler);
			}

			// Set Json content type header
			if ($handler instanceof JsonResponseHandler) {
				$contentType = $handler->contentType();

				$response = $response->withHeader('Content-Type', $contentType);
			}
		}

		$response = $response->withStatus(Utils::getStatusCode($e, $response));

		$sendOutputFlag = $this->whoops->writeToOutput();
		$this->whoops->writeToOutput(false);
		$response
			->getBody()
			->write($this->whoops->handleException($e));
		$this->whoops->writeToOutput($sendOutputFlag);

		return $response;
	}

	/**
	 * Prepare the Whoops page handler with a table displaying request information
	 */
	private function prepareWhoopsHandler(ServerRequestInterface $request, PrettyPageHandler $handler): void
	{
		$uri = $request->getAttribute('originalUri', false) ?: $request->getUri();
		$request = $request->getAttribute('originalRequest', false) ?: $request;

		$serverParams = $request->getServerParams();
		Assert::isMap($serverParams);

		$scriptName = $serverParams['SCRIPT_NAME'] ?? '';

		$handler->addDataTable('Mezzio Application Request', [
			'HTTP Method' => $request->getMethod(),
			'URI' => (string) $uri,
			'Script' => $scriptName,
			'Headers' => $request->getHeaders(),
			'Cookies' => $request->getCookieParams(),
			'Attributes' => $request->getAttributes(),
			'Query String Arguments' => $request->getQueryParams(),
			'Body Params' => $request->getParsedBody(),
		]);
	}
}
