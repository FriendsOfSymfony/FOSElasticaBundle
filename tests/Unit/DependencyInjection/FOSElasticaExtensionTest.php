<?php

/*
 * This file is part of the FOSElasticaBundle package.
 *
 * (c) FriendsOfSymfony <https://friendsofsymfony.github.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FOS\ElasticaBundle\Tests\Unit\DependencyInjection;

use Elastic\Elasticsearch\Transport\RequestOptions;
use FOS\ElasticaBundle\DependencyInjection\FOSElasticaExtension;
use FOS\ElasticaBundle\Doctrine\MongoDBPagerProvider;
use FOS\ElasticaBundle\Doctrine\ORMPagerProvider;
use FOS\ElasticaBundle\Doctrine\PHPCRPagerProvider;
use FOS\ElasticaBundle\Doctrine\RegisterListenersService;
use FOS\ElasticaBundle\Message\Handler\AsyncPersistPageHandler;
use FOS\ElasticaBundle\Persister\InPlacePagerPersister;
use FOS\ElasticaBundle\Persister\Listener\FilterObjectsListener;
use FOS\ElasticaBundle\Persister\PagerPersisterRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
class FOSElasticaExtensionTest extends TestCase
{
    public function testExtensionSupportsDriverlessTypePersistence(): void
    {
        $config = Yaml::parse(\file_get_contents(__DIR__.'/fixtures/driverless_type.yml'));

        $containerBuilder = new ContainerBuilder();
        $containerBuilder->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load($config, $containerBuilder);

        $this->assertTrue($containerBuilder->hasDefinition('fos_elastica.index.test_index'));
        $this->assertFalse($containerBuilder->hasDefinition('fos_elastica.elastica_to_model_transformer.test_index'));
        $this->assertFalse($containerBuilder->hasDefinition('fos_elastica.object_persister.test_index'));
    }

    public function testYamlConfiguration(): void
    {
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->registerExtension($extension = new FOSElasticaExtension());
        $containerBuilder->setParameter('kernel.debug', true);

        $loader = new YamlFileLoader($containerBuilder, new FileLocator(__DIR__.'/fixtures'));
        $loader->load('config.yml');

        $extensionConfig = $containerBuilder->getExtensionConfig($extension->getAlias());
        $extension->load($extensionConfig, $containerBuilder);

        $this->assertTrue($containerBuilder->hasDefinition('fos_elastica.index.test_index'));
        $this->assertTrue($containerBuilder->hasDefinition('fos_elastica.client.default'));

        $defaultClientDefinition = $containerBuilder->findDefinition('fos_elastica.client.default');
        $this->assertSame([
            'http_client' => null,
            'http_client_config' => [RequestOptions::SSL_VERIFY => false],
            'http_client_options' => [
                'headers' => [],
                'timeout' => 30,
                \CURLOPT_RANDOM_FILE => '/dev/urandom',
            ],
            'node_pool' => null,
        ], $defaultClientDefinition->getArgument('$config')['transport_config']);
    }

    /**
     * @group legacy
     */
    public function testDeprecatedHeadersAndTimeoutAreMergedIntoHttpClientOptionsForBC(): void
    {
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->registerExtension($extension = new FOSElasticaExtension());
        $containerBuilder->setParameter('kernel.debug', true);

        $loader = new YamlFileLoader($containerBuilder, new FileLocator(__DIR__.'/fixtures'));
        $loader->load('deprecated_headers_timeout.yml');

        $extensionConfig = $containerBuilder->getExtensionConfig($extension->getAlias());
        $extension->load($extensionConfig, $containerBuilder);

        $defaultClientDefinition = $containerBuilder->findDefinition('fos_elastica.client.default');
        $this->assertSame([
            'headers' => ['Authorization' => 'Bearer xyz'],
            'timeout' => 10,
        ], $defaultClientDefinition->getArgument('$config')['transport_config']['http_client_options']);
    }

    public function testShouldRegisterDoctrineORMPagerProviderIfEnabled(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.pager_provider.acme_index'));

        $definition = $container->getDefinition('fos_elastica.pager_provider.acme_index');
        $this->assertInstanceOf(ChildDefinition::class, $definition);
        $this->assertSame('fos_elastica.pager_provider.prototype.orm', $definition->getParent());
        $this->assertSame('theModelClass', $definition->getArgument(2));
        $this->assertSame(
            [
                'batch_size' => 100,
                'clear_object_manager' => true,
                'debug_logging' => true,
                'query_builder_method' => 'createQueryBuilder',
            ],
            $definition->getArgument(3)
        );

        $this->assertSame(
            [
                'fos_elastica.pager_provider' => [
                    ['index' => 'acme_index'],
                ],
            ],
            $definition->getTags()
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.pager_provider.prototype.orm'));
        $this->assertSame(
            ORMPagerProvider::class,
            $container->getDefinition('fos_elastica.pager_provider.prototype.orm')->getClass()
        );
    }

    public function testShouldRegisterDoctrineMongoDBPagerProviderIfEnabled(): void
    {
        if (!\class_exists(\Doctrine\ODM\MongoDB\DocumentManager::class)) {
            $this->markTestSkipped('Doctrine MongoDB ODM is not available.');
        }

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'mongodb',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.pager_provider.acme_index'));

        $definition = $container->getDefinition('fos_elastica.pager_provider.acme_index');
        $this->assertInstanceOf(ChildDefinition::class, $definition);
        $this->assertSame('fos_elastica.pager_provider.prototype.mongodb', $definition->getParent());
        $this->assertSame('theModelClass', $definition->getArgument(2));
        $this->assertSame(
            [
                'batch_size' => 100,
                'clear_object_manager' => true,
                'debug_logging' => true,
                'query_builder_method' => 'createQueryBuilder',
            ],
            $definition->getArgument(3)
        );

        $this->assertSame(
            [
                'fos_elastica.pager_provider' => [
                    ['index' => 'acme_index'],
                ],
            ],
            $definition->getTags()
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.pager_provider.prototype.mongodb'));
        $this->assertSame(
            MongoDBPagerProvider::class,
            $container->getDefinition('fos_elastica.pager_provider.prototype.mongodb')->getClass()
        );
    }

    public function testShouldRegisterDoctrinePHPCRPagerProviderIfEnabled(): void
    {
        if (!\class_exists(\Doctrine\ODM\PHPCR\DocumentManager::class)) {
            $this->markTestSkipped('Doctrine PHPCR is not present');
        }

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'phpcr',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.pager_provider.acme_index'));

        $definition = $container->getDefinition('fos_elastica.pager_provider.acme_index');
        $this->assertInstanceOf(ChildDefinition::class, $definition);
        $this->assertSame('fos_elastica.pager_provider.prototype.phpcr', $definition->getParent());
        $this->assertSame('theModelClass', $definition->getArgument(2));
        $this->assertSame(
            [
                'batch_size' => 100,
                'clear_object_manager' => true,
                'debug_logging' => true,
                'query_builder_method' => 'createQueryBuilder',
            ],
            $definition->getArgument(3)
        );

        $this->assertSame(
            [
                'fos_elastica.pager_provider' => [
                    ['index' => 'acme_index'],
                ],
            ],
            $definition->getTags()
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.pager_provider.prototype.phpcr'));
        $this->assertSame(
            PHPCRPagerProvider::class,
            $container->getDefinition('fos_elastica.pager_provider.prototype.phpcr')->getClass()
        );
    }

    public function testShouldRegisterInPlacePagerPersister(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.in_place_pager_persister'));

        $definition = $container->getDefinition('fos_elastica.in_place_pager_persister');
        $this->assertSame(InPlacePagerPersister::class, $definition->getClass());

        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('fos_elastica.persister_registry', (string) $definition->getArgument(0));

        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(1));

        $this->assertSame(
            [
                'fos_elastica.pager_persister' => [['persisterName' => 'in_place']],
            ],
            $definition->getTags()
        );
    }

    public function testShouldRegisterRegisterListenersServiceForDoctrineProvider(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.doctrine.register_listeners'));

        $definition = $container->getDefinition('fos_elastica.doctrine.register_listeners');
        $this->assertSame(RegisterListenersService::class, $definition->getClass());

        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(0));
    }

    public function testShouldRegisterFilterObjectsListener(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.filter_objects_listener'));

        $listener = $container->getDefinition('fos_elastica.filter_objects_listener');

        $this->assertSame(FilterObjectsListener::class, $listener->getClass());

        $this->assertInstanceOf(Reference::class, $listener->getArgument(0));
        $this->assertSame('fos_elastica.indexable', (string) $listener->getArgument(0));
        $this->assertEquals(['kernel.event_subscriber' => [[]]], $listener->getTags());
    }

    public function testShouldRegisterPagerPersisterRegisterService(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.pager_persister_registry'));

        $registry = $container->getDefinition('fos_elastica.pager_persister_registry');
        $this->assertSame(PagerPersisterRegistry::class, $registry->getClass());
        $this->assertCount(0, $registry->getArgument(0)->getTaggedIteratorArgument()->getValues());
    }

    public function testShouldRegisterDoctrineORMListener(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.listener.acme_index'));
    }

    public function testShouldNotRegisterDoctrineORMListenerIfDisabled(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => [
                                    'enabled' => false,
                                ],
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertFalse($container->hasDefinition('fos_elastica.listener.acme_index'));
    }

    public function testShouldOnlyPageByIdRangeWithOrm(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "id_range" pagination mode of index "acme_index" is only supported by the "orm" driver.');

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        (new FOSElasticaExtension())->load([
            'fos_elastica' => [
                'clients' => ['default' => ['hosts' => ['a_host:a_port']]],
                'indexes' => [
                    'acme_index' => [
                        'persistence' => [
                            'driver' => 'mongodb',
                            'model' => 'theModelClass',
                            'provider' => ['pagination_mode' => 'id_range'],
                        ],
                        'properties' => ['text' => null],
                    ],
                ],
            ],
        ], $container);
    }

    public function testShouldRegisterAsyncPersistPageHandlerWithMessenger(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load([
            'fos_elastica' => [
                'clients' => ['default' => ['hosts' => ['a_host:a_port']]],
                'messenger' => null,
                'indexes' => ['acme_index' => ['properties' => ['text' => null]]],
            ],
        ], $container);

        $handler = $container->getDefinition(AsyncPersistPageHandler::class);
        $this->assertEquals([new Reference('fos_elastica.async_pager_persister')], $handler->getArguments());
        $this->assertTrue($handler->hasTag('messenger.message_handler'));
    }

    public function testShouldRegisterAsyncDoctrineORMListener(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load([$this->getAsyncListenerConfig(true)], $container);

        $listener = $container->getDefinition('fos_elastica.listener.acme_index');
        $this->assertEquals(new Reference('fos_elastica.async_object_persister.acme_index'), $listener->getArgument(0));

        $persister = $container->getDefinition('fos_elastica.async_object_persister.acme_index');
        $this->assertEquals(new Reference('fos_elastica.object_persister.acme_index'), $persister->getArgument(0));
        $this->assertSame('acme_index', $persister->getArgument(2));
        $this->assertSame('id', $persister->getArgument(3));
        $this->assertFalse($persister->hasTag('fos_elastica.persister'));

        $handler = $container->getDefinition('fos_elastica.async_persist_objects_handler');
        $this->assertEquals([
            'acme_index' => ['registry' => new Reference('doctrine'), 'model' => 'theModelClass', 'identifier' => 'id'],
        ], $handler->getArgument(2));
        $this->assertCount(3, $handler->getTag('messenger.message_handler'));
    }

    public function testShouldRequireMessengerForAsyncListener(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The async listener of index "acme_index" requires Messenger support');

        $extension = new FOSElasticaExtension();
        $extension->load([$this->getAsyncListenerConfig(false)], new ContainerBuilder(new ParameterBag(['kernel.debug' => true])));
    }

    public function testIndexTemplates(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'some_index' => [
                        ],
                    ],
                    'index_templates' => [
                        'some_index_template' => [
                            'index_patterns' => ['some_index_template_*'],
                            'client' => 'default',
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        $this->assertTrue($container->hasDefinition('fos_elastica.index_template.some_index_template'));
        $definition = $container->getDefinition('fos_elastica.index_template.some_index_template');
        $this->assertTrue($definition->hasTag('fos_elastica.index_template'));
        $tag = $definition->getTag('fos_elastica.index_template');
        $this->assertSame(
            [
                [
                    'name' => 'some_index_template',
                ],
            ],
            $tag
        );
        $this->assertTrue($container->hasDefinition('fos_elastica.index_template.some_index_template'));
    }

    public function testStatefulServicesAreTaggedForKernelReset(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                        'secondary' => ['hosts' => ['another_host:a_port']],
                    ],
                    'indexes' => [
                        'some_index' => [],
                    ],
                ],
            ],
            $container
        );

        foreach (['fos_elastica.client.default', 'fos_elastica.client.secondary', 'fos_elastica.logger', 'fos_elastica.data_collector'] as $serviceId) {
            $this->assertSame(
                [['method' => 'reset']],
                $container->getDefinition($serviceId)->getTag('kernel.reset'),
                \sprintf('Service "%s" should be tagged with "kernel.reset".', $serviceId)
            );
        }
    }

    public function testShouldRegisterCustomRepositoryAsService()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                                'repository' => 'App\Repository\CustomElasticaRepository',
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        // Custom repository is registered as a DI service
        $this->assertTrue($container->hasDefinition('fos_elastica.repository.acme_index'));

        $repositoryDefinition = $container->getDefinition('fos_elastica.repository.acme_index');
        $this->assertSame('App\Repository\CustomElasticaRepository', $repositoryDefinition->getClass());
        $this->assertTrue($repositoryDefinition->isAutowired());

        // Finder is injected into the custom repository
        $finderArgument = $repositoryDefinition->getArgument('$finder');
        $this->assertInstanceOf(Reference::class, $finderArgument);
        $this->assertSame('fos_elastica.finder.acme_index', (string) $finderArgument);

        // Repository manager receives a ServiceLocator with the custom repository
        $repositoryManagerDef = $container->getDefinition('fos_elastica.repository_manager');
        $locatorDefinition = $repositoryManagerDef->getArgument(0);
        $this->assertInstanceOf(Definition::class, $locatorDefinition);
        $this->assertSame(ServiceLocator::class, $locatorDefinition->getClass());

        $locatorArguments = $locatorDefinition->getArguments();
        $this->assertArrayHasKey(0, $locatorArguments);
        $this->assertArrayHasKey('acme_index', $locatorArguments[0]);
        $this->assertInstanceOf(ServiceClosureArgument::class, $locatorArguments[0]['acme_index']);
    }

    public function testShouldNotRegisterRepositoryServiceWhenNoCustomRepository()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $extension = new FOSElasticaExtension();
        $extension->load(
            [
                'fos_elastica' => [
                    'clients' => [
                        'default' => ['hosts' => ['a_host:a_port']],
                    ],
                    'indexes' => [
                        'acme_index' => [
                            'persistence' => [
                                'driver' => 'orm',
                                'model' => 'theModelClass',
                                'provider' => null,
                                'listener' => null,
                                'finder' => null,
                            ],
                            'properties' => ['text' => null],
                        ],
                    ],
                ],
            ],
            $container
        );

        // No custom repository service should be registered
        $this->assertFalse($container->hasDefinition('fos_elastica.repository.acme_index'));

        // ServiceLocator should be empty
        $repositoryManagerDef = $container->getDefinition('fos_elastica.repository_manager');
        $locatorDefinition = $repositoryManagerDef->getArgument(0);
        $this->assertInstanceOf(Definition::class, $locatorDefinition);
        $locatorArguments = $locatorDefinition->getArguments();
        $this->assertEmpty($locatorArguments[0]);
    }

    private function getAsyncListenerConfig(bool $messenger): array
    {
        return [
            'clients' => [
                'default' => ['hosts' => ['a_host:a_port']],
            ],
            'messenger' => ['enabled' => $messenger],
            'indexes' => [
                'acme_index' => [
                    'persistence' => [
                        'driver' => 'orm',
                        'model' => 'theModelClass',
                        'listener' => ['async' => true],
                    ],
                    'properties' => ['text' => null],
                ],
            ],
        ];
    }
}
