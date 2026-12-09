<?php

declare(strict_types=1);

namespace ON\GraphQL\Event;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Event\HasEventNameInterface;

class AfterMutation implements HasEventNameInterface
{
	public function __construct(
		protected CollectionInterface $collection,
		protected string $operation,
		protected mixed $result
	) {
	}

	public function eventName(): string
	{
		return 'graphql.mutation.after';
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function getOperation(): string
	{
		return $this->operation;
	}

	public function getResult(): mixed
	{
		return $this->result;
	}
}
