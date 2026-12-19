<?php

/*
 * This file is part of the FOSElasticaBundle package.
 *
 * (c) FriendsOfSymfony <https://friendsofsymfony.github.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FOS\ElasticaBundle\Tests\Unit\Subscriber;

use Elastica\Query;
use FOS\ElasticaBundle\Paginator\RawPaginatorAdapter;
use FOS\ElasticaBundle\Paginator\RawPartialResults;
use FOS\ElasticaBundle\Subscriber\PaginateElasticaQuerySubscriber;
use Knp\Component\Pager\ArgumentAccess\ArgumentAccessInterface;
use Knp\Component\Pager\Event\ItemsEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
class PaginateElasticaQuerySubscriberTest extends TestCase
{
    public function testShouldDoNothingIfSortParamIsEmpty(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack(new Request()));

        $adapter = $this->getAdapterMock();
        $adapter->expects($this->never())
            ->method('getQuery')
        ;
        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;

        $subscriber->items($event);
    }

    public function sortCases(): array
    {
        $tests = [];

        $expected = [
            'createdAt' => [
                'order' => 'asc',
            ],
        ];
        $tests[] = [$expected, new Request()];

        $expected = [
            'name' => [
                'order' => 'desc',
            ],
        ];
        $tests[] = [$expected, new Request(['ord' => 'name', 'az' => 'desc'])];

        $expected = [
            'updatedAt' => [
                'order' => 'asc',
            ],
        ];
        $tests[] = [$expected, new Request(['ord' => 'updatedAt', 'az' => 'invalid'])];

        return $tests;
    }

    /**
     * @dataProvider sortCases
     */
    public function testShouldSort(array $expected, Request $request): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack($request));

        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')
            ->willReturn($query)
        ;

        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;
        $event->options = [
            'defaultSortFieldName' => 'createdAt',
            'sortFieldParameterName' => 'ord',
            'sortDirectionParameterName' => 'az',
        ];

        $subscriber->items($event);

        $this->assertSame($expected, $query->getParam('sort'));
    }

    public function testShouldUseDefaultDirectionWithoutDirectionParameterName(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack(new Request()));
        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')->willReturn($query);
        $adapter->method('getResults')->willReturn($this->getResultSetMock());

        $event = new ItemsEvent(0, 10, $this->createMock(ArgumentAccessInterface::class));
        $event->target = $adapter;
        $event->options = [
            'defaultSortFieldName' => 'createdAt',
            'defaultSortDirection' => 'desc',
        ];

        $subscriber->items($event);

        $this->assertSame(['createdAt' => ['order' => 'desc']], $query->getParam('sort'));
    }

    public function testShouldUseDefaultSortingWithoutCurrentRequest(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack());
        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')->willReturn($query);
        $adapter->method('getResults')->willReturn($this->getResultSetMock());

        $event = new ItemsEvent(0, 10, $this->createMock(ArgumentAccessInterface::class));
        $event->target = $adapter;
        $event->options = [
            'sortFieldParameterName' => 'ord',
            'sortDirectionParameterName' => 'az',
            'defaultSortFieldName' => 'createdAt',
            'defaultSortDirection' => 'desc',
        ];

        $subscriber->items($event);

        $this->assertSame(['createdAt' => ['order' => 'desc']], $query->getParam('sort'));
    }

    public function testShouldThrowIfFieldIsNotWhitelisted(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack(new Request(['ord' => 'owner'])));

        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')
            ->willReturn($query)
        ;

        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;
        $event->options = [
            'defaultSortFieldName' => 'createdAt',
            'sortFieldParameterName' => 'ord',
            'sortDirectionParameterName' => 'az',
            'sortFieldAllowList' => ['createdAt', 'updatedAt'],
        ];

        $this->expectException(\UnexpectedValueException::class);
        $subscriber->items($event);
    }

    public function testShouldAddNestedPath(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack(new Request(['ord' => 'owner.name'])));

        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')
            ->willReturn($query)
        ;

        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;
        $event->options = [
            'defaultSortFieldName' => 'createdAt',
            'sortFieldParameterName' => 'ord',
            'sortDirectionParameterName' => 'az',
            'sortNestedPath' => 'owner',
        ];

        $subscriber->items($event);
        $this->assertSame([
            'owner.name' => [
                'order' => 'asc',
                'nested_path' => 'owner',
            ],
        ], $query->getParam('sort'));
    }

    public function testShouldInvokeCallableNestedPath(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack(new Request(['ord' => 'owner.name'])));

        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')
            ->willReturn($query)
        ;

        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;
        $event->options = [
            'defaultSortFieldName' => 'createdAt',
            'sortFieldParameterName' => 'ord',
            'sortDirectionParameterName' => 'az',
            'sortNestedPath' => function (string $sortField): string {
                $this->assertSame('owner.name', $sortField);

                return 'owner';
            },
        ];

        $subscriber->items($event);
        $this->assertSame([
            'owner.name' => [
                'order' => 'asc',
                'nested_path' => 'owner',
            ],
        ], $query->getParam('sort'));
    }

    public function testShouldAddNestedFilter(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack(new Request(['ord' => 'owner.name'])));

        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')
            ->willReturn($query)
        ;

        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;
        $event->options = [
            'defaultSortFieldName' => 'createdAt',
            'sortFieldParameterName' => 'ord',
            'sortDirectionParameterName' => 'az',
            'sortNestedPath' => 'owner',
            'sortNestedFilter' => new Query\Term(['enabled' => ['value' => true]]),
        ];

        $subscriber->items($event);
        $this->assertEquals([
            'sort' => [
                'owner.name' => [
                    'order' => 'asc',
                    'nested_path' => 'owner',
                    'nested_filter' => [
                        'term' => [
                            'enabled' => ['value' => true],
                        ],
                    ],
                ],
            ],
            'query' => [
                'match_all' => new \stdClass(),
            ],
        ], $query->toArray());
    }

    public function testShouldInvokeNestedFilterCallable(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack(new Request(['ord' => 'owner.name'])));

        $query = new Query();
        $adapter = $this->getAdapterMock();
        $adapter->method('getQuery')
            ->willReturn($query)
        ;

        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;
        $event->options = [
            'defaultSortFieldName' => 'createdAt',
            'sortFieldParameterName' => 'ord',
            'sortDirectionParameterName' => 'az',
            'sortNestedPath' => 'owner',
            'sortNestedFilter' => function (string $sortField): Query\Term {
                $this->assertSame('owner.name', $sortField);

                return new Query\Term(['enabled' => ['value' => true]]);
            },
        ];

        $subscriber->items($event);
        $this->assertEquals([
            'sort' => [
                'owner.name' => [
                    'order' => 'asc',
                    'nested_path' => 'owner',
                    'nested_filter' => [
                        'term' => [
                            'enabled' => ['value' => true],
                        ],
                    ],
                ],
            ],
            'query' => [
                'match_all' => new \stdClass(),
            ],
        ], $query->toArray());
    }

    public function testShouldDoNothingIfNoRequest(): void
    {
        $subscriber = new PaginateElasticaQuerySubscriber($this->getRequestStack());

        $adapter = $this->getAdapterMock();
        $adapter->expects($this->never())
            ->method('getQuery')
        ;
        $adapter->method('getResults')
            ->willReturn($this->getResultSetMock())
        ;

        $event = new ItemsEvent(0, 10, $this->getMockBuilder(ArgumentAccessInterface::class)->getMock());
        $event->target = $adapter;

        $subscriber->items($event);
    }

    protected function getAdapterMock(): \PHPUnit\Framework\MockObject\MockObject
    {
        return $this->createMock(RawPaginatorAdapter::class);
    }

    protected function getResultSetMock(): \PHPUnit\Framework\MockObject\MockObject
    {
        return $this->createMock(RawPartialResults::class);
    }

    private function getRequestStack(?Request $request = null): RequestStack
    {
        $stack = new RequestStack();

        if ($request instanceof Request) {
            $stack->push($request);
        }

        return $stack;
    }
}
