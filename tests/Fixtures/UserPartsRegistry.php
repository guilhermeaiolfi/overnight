<?php

declare(strict_types=1);

namespace Tests\ON\Fixtures;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;

final class UserPartsRegistry
{
	public static function create(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id')->end()
			->field('name')->end()
			->field('user_id')->nullable(true)->end()
			->field('foo_id')->nullable(true)->end()
			->hasMany('parts', 'parts')->innerKey('id')->outerKey('user_id')->end()
			->belongsTo('user', 'users')->innerKey('user_id')->outerKey('id')->end()
			->belongsTo('foo', 'foos')->innerKey('foo_id')->outerKey('id')->end()
		->end()
		->collection('foos')
			->primaryKey('id')
			->field('id')->end()
			->field('name')->end()
			->field('bar_id')->nullable(true)->end()
			->belongsTo('bar', 'bars')->innerKey('bar_id')->outerKey('id')->end()
		->end()
		->collection('bars')
			->primaryKey('id')
			->field('id')->end()
			->field('name')->end()
			->field('user_id')->nullable(true)->end()
			->belongsTo('user', 'users')->innerKey('user_id')->outerKey('id')->end()
		->end()
		->collection('parts')
			->primaryKey('id')
			->field('id')->end()
			->field('name')->end()
			->field('user_id')->nullable(true)->end()
			->belongsTo('user', 'users')->innerKey('user_id')->outerKey('id')->end()
		->end();

		return $definitions->build();
	}
}
