<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use PHPUnit\Framework\TestCase;

final class RelationDefinitionTest extends TestCase
{
	public function testSingleKeyRelationPreservesLegacyFieldAccess(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();

		$definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->end()
			->end();

		$relation = $definitions->build()->getCollection('post')->getRelations()->get('author');

		$this->assertSame(['user_id'], $relation->getInnerKeys());
		$this->assertSame(['id'], $relation->getOuterKeys());
		$this->assertSame('user_id', $relation->getInnerField()->getName());
		$this->assertSame('id', $relation->getOuterField()->getName());
	}

	public function testCompositeRelationLegacyFieldAccessThrows(): void
	{
		$definitions = new Definitions();
		$definitions->collection('page')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();

		$definitions->collection('article')
			->field('tenant_id', 'int')->end()
			->field('page_slug', 'string')->end()
			->belongsTo('page', 'page')
				->innerKey(['tenant_id', 'page_slug'])
				->outerKey(['tenant_id', 'slug'])
			->end()
			->end();

		$relation = $definitions->build()->getCollection('article')->getRelations()->get('page');

		$this->assertSame(['tenant_id', 'page_slug'], $relation->getInnerKeys());
		$this->assertSame(['tenant_id', 'slug'], $relation->getOuterKeys());

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('getInnerField() is only available for single-key relations');
		$relation->getInnerField();
	}

	public function testInvalidCompositeRelationDefinitionIsRejected(): void
	{
		$definitions = new Definitions();
		$definitions->collection('page')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('key count mismatch');

		$definitions->collection('article')
			->field('tenant_id', 'int')->end()
			->field('page_slug', 'string')->end()
			->belongsTo('page', 'page')
				->innerKey(['tenant_id'])
				->outerKey(['tenant_id', 'slug'])
			->end()
			->end();

		$definitions->build();
	}

	public function testCompositeManyToManyThroughKeysAreNormalized(): void
	{
		$definitions = new Definitions();
		$definitions->collection('article')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();
		$definitions->collection('tag')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();
		$definitions->collection('article_tag')
			->field('article_tenant_id', 'int')->end()
			->field('article_slug', 'string')->end()
			->field('tag_tenant_id', 'int')->end()
			->field('tag_slug', 'string')->end()
			->end();

		$definitions->collection('article')
			->manyToMany('tags', 'tag')
			->innerKey(['tenant_id', 'slug'])
			->outerKey(['tenant_id', 'slug'])
			->through('article_tag')
				->innerKey(['article_tenant_id', 'article_slug'])
				->outerKey(['tag_tenant_id', 'tag_slug'])
				->end()
			->end();

		$relation = $definitions->build()->getCollection('article')->getRelation('tags');
		$this->assertInstanceOf(M2MRelation::class, $relation);
		$this->assertSame(['tenant_id', 'slug'], $relation->getInnerKeys());
		$this->assertSame(['tenant_id', 'slug'], $relation->getOuterKeys());
		$this->assertSame(['article_tenant_id', 'article_slug'], $relation->getThrough()->getInnerKeys());
		$this->assertSame(['tag_tenant_id', 'tag_slug'], $relation->getThrough()->getOuterKeys());
	}
}
