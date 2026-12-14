<?php

declare(strict_types=1);

namespace ON\Auth\User;

interface UserInterface
{
	public function getId(): int|string;
}
