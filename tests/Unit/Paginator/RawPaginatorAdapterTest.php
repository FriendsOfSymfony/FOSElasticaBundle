<?php

/*
 * This file is part of the FOSElasticaBundle package.
 *
 * (c) FriendsOfSymfony <https://friendsofsymfony.github.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FOS\ElasticaBundle\Tests\Unit\Paginator;

use Elastica\Query;
use Elastica\ResultSet;
use FOS\ElasticaBundle\Paginator\RawPaginatorAdapter;
use FOS\ElasticaBundle\Tests\Unit\UnitTestHelper;

/**
 * @internal
 */
class RawPaginatorAdapterTest extends UnitTestHelper
{
    public function testGetTotalHits(): void
    {
        $adapter = $this->createAdapterWithCount(123);
        $this->assertEquals(123, $adapter->getTotalHits());

        $adapter = $this->createAdapterWithCount(123, 100);
        $this->assertEquals(100, $adapter->getTotalHits());
    }

    public function testGetTotalHitsGenuineTotal(): void
    {
        $adapter = $this->createAdapterWithCount(123);
        $this->assertEquals(123, $adapter->getTotalHits(true));

        $adapter = $this->createAdapterWithCount(123, 100);
        $this->assertEquals(123, $adapter->getTotalHits(true));
    }

    public function testGetAggregations(): void
    {
        $value = [];
        $adapter = $this->createAdapterWithSearch('getAggregations', $value);
        $this->assertEquals($value, $adapter->getAggregations());
    }

    public function testGetSuggests(): void
    {
        $value = [];
        $adapter = $this->createAdapterWithSearch('getSuggests', $value);
        $this->assertEquals($value, $adapter->getSuggests());
    }

    public function testGetMaxScore(): void
    {
        $value = 1.0;
        $adapter = $this->createAdapterWithSearch('getMaxScore', $value);
        $this->assertEquals($value, $adapter->getMaxScore());
    }

    public function testGetQuery(): void
    {
        $this->mockResultSet();

        $query = new Query();
        $options = [];
        $searchable = $this->mockSearchable();

        $adapter = new RawPaginatorAdapter($searchable, $query, $options);
        $this->assertEquals($query, $adapter->getQuery());
    }

    protected function mockResultSet(): \PHPUnit\Framework\MockObject\MockObject
    {
        $methods = ['getTotalHits', 'getAggregations', 'getSuggests', 'getMaxScore'];

        return $this
            ->getMockBuilder(ResultSet::class)
            ->disableOriginalConstructor()
            ->setMethods($methods)
            ->getMock()
        ;
    }

    private function createAdapterWithSearch(string $methodName, array|float $value): RawPaginatorAdapter
    {
        $resultSet = $this->mockResultSet();
        $resultSet
            ->expects($this->exactly(1))
            ->method($methodName)
            ->willReturn($value)
        ;

        $query = new Query();
        $options = ['routing' => 'shop-42'];
        $searchable = $this->mockSearchable();
        $searchable
            ->expects($this->exactly(1))
            ->method('search')
            ->with($query, $options)
            ->willReturn($resultSet)
        ;

        return new RawPaginatorAdapter($searchable, $query, $options);
    }

    private function createAdapterWithCount(int $totalHits, $querySize = null): RawPaginatorAdapter
    {
        $query = new Query();
        if ($querySize) {
            $query->setParam('size', $querySize);
        }
        $options = [];
        $searchable = $this->mockSearchable();
        $searchable
            ->expects($this->exactly(1))
            ->method('count')
            ->willReturn($totalHits)
        ;

        return new RawPaginatorAdapter($searchable, $query, $options);
    }
}
