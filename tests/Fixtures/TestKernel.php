<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Fixtures;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Micka17\TypesenseBundle\TypesenseBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /** @param array<string, mixed> $typesenseConfig */
    public function __construct(private readonly array $typesenseConfig = [])
    {
        parent::__construct('test_' . substr(md5(serialize($typesenseConfig)), 0, 8), true);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle(), new DoctrineBundle(), new TypesenseBundle()];
    }

    public function getProjectDir(): string
    {
        // One cache per Symfony version: a container compiled by another version does not load.
        return sys_get_temp_dir() . '/typesense-bundle-tests-' . self::VERSION_ID;
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
        ]);
        $container->extension('doctrine', [
            'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true],
            'orm' => ['mappings' => ['Tests' => [
                'type' => 'attribute',
                'dir' => __DIR__,
                'prefix' => __NAMESPACE__,
                'is_bundle' => false,
            ]]],
        ]);
        $container->extension('typesense', $this->typesenseConfig + [
            'api_key' => getenv('TYPESENSE_TEST_API_KEY') ?: 'xyz',
            'cluster' => ['nodes' => [[
                'host' => getenv('TYPESENSE_TEST_HOST') ?: 'localhost',
                'port' => (int) (getenv('TYPESENSE_TEST_PORT') ?: 8108),
            ]]],
            'http' => ['num_retries' => 0],
            'indexable_entities' => [Product::class],
        ]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@TypesenseBundle/config/routes.yaml');
    }
}
