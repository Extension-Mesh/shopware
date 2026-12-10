<?php declare(strict_types=1);

namespace ExtensionMesh\Shopware\Test\Unit\Service;

use ExtensionMesh\Shopware\Service\PublisherRequestLimiter;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\RateLimiter\RateLimiterFactory;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;

final class PublisherRequestLimiterTest extends TestCase
{
    public function testConfiguredRateLimitersCompileAndEnforceSeparateLimits(): void
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config'));
        $loader->load('services.yaml');

        // Compile only the publisher limiter and its factories, without a Shopware kernel.
        foreach (\array_keys($container->getDefinitions()) as $id) {
            if (!\in_array($id, ['service_container', PublisherRequestLimiter::class], true) && !\str_starts_with($id, 'extension_mesh.publisher_rate_limiter.')) {
                $container->removeDefinition($id);
            }
        }
        foreach (\array_keys($container->getAliases()) as $id) {
            $container->removeAlias($id);
        }

        $container->register('cache.rate_limiter', ArrayAdapter::class);
        $container->register(SystemConfigService::class)->setSynthetic(true)->setPublic(true);
        $container->register(ClockInterface::class, NativeClock::class);
        $container->register(InMemoryStore::class);
        $container->register('lock.factory', LockFactory::class)->setArguments([new Reference(InMemoryStore::class)]);
        $container->getDefinition(PublisherRequestLimiter::class)->setPublic(true);
        $container->compile();
        $container->set(SystemConfigService::class, $this->createMock(SystemConfigService::class));

        $limiter = $container->get(PublisherRequestLimiter::class);
        self::assertInstanceOf(PublisherRequestLimiter::class, $limiter);
        $request = Request::create('/extension-mesh/v1/registry');

        for ($i = 0; $i < 10; ++$i) {
            self::assertNull($limiter->artifact($request));
        }
        self::assertInstanceOf(\DateTimeImmutable::class, $limiter->artifact($request));

        for ($i = 0; $i < 60; ++$i) {
            self::assertNull($limiter->registry($request));
        }
        self::assertInstanceOf(\DateTimeImmutable::class, $limiter->registry($request));
    }

    public function testItUsesSeparateLimitsAndDoesNotStoreTheBearerTokenAsAKey(): void
    {
        $request = Request::create('/extension-mesh/v1/registry');
        $request->headers->set('Authorization', 'Bearer sensitive-token');
        $request->server->set('REMOTE_ADDR', '203.0.113.10');
        $expectedKey = \hash('sha256', "Bearer sensitive-token\0" . '203.0.113.10');
        $registryFactory = $this->factory($expectedKey, true);
        $artifactFactory = $this->factory($expectedKey, false);
        $limiter = new PublisherRequestLimiter($registryFactory, $artifactFactory);

        self::assertNull($limiter->registry($request));
        self::assertInstanceOf(\DateTimeImmutable::class, $limiter->artifact($request));
    }

    private function factory(string $expectedKey, bool $accepted): RateLimiterFactory
    {
        $retryAfter = new \DateTimeImmutable('+1 minute');
        $limiter = $this->createMock(LimiterInterface::class);
        $limiter->expects(self::once())
            ->method('consume')
            ->willReturn(new RateLimit($accepted ? 1 : 0, $retryAfter, $accepted, 1));
        $factory = $this->createMock(RateLimiterFactory::class);
        $factory->expects(self::once())
            ->method('create')
            ->with($expectedKey)
            ->willReturn($limiter);

        return $factory;
    }
}
