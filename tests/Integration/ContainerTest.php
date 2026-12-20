<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Integration;

use Micka17\TypesenseBundle\Tests\Fixtures\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;

class ContainerTest extends TestCase
{
    protected function tearDown(): void
    {
        restore_exception_handler();
    }

    public function testKernelBootsWithCommandsTemplatesAndRoutes(): void
    {
        $kernel = new TestKernel(['api_key' => 'from-config', 'cluster' => ['nodes' => [['host' => 'localhost']]]]);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertSame('from-config', $container->getParameter('typesense.api_key'));
        $this->assertTrue(new Application($kernel)->has('typesense:reindex'));
        $this->assertTrue($container->get('test.service_container')->get('twig')->getLoader()->exists('@Micka17Typesense/base.html.twig'));
        $this->assertNotNull($container->get('router')->getRouteCollection()->get('micka17_typesense_admin_dashboard'));
    }
}
