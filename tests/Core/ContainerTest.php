<?php
declare(strict_types=1);

namespace Core;

use PHPUnit\Framework\TestCase;
use TypeRocket\Core\Config;
use TypeRocket\Core\Container;
use TypeRocket\Services\Service;

class ContainerTestBackslashService extends Service
{
    public const ALIAS = 'container-test-backslash';
}

class ContainerTestPlainService extends Service
{
    public const ALIAS = 'container-test-plain';
}

class ContainerTestTwiceService extends Service {}

class ContainerTestSingleton {}

class ContainerTestFactory {}

class ContainerTestFound {}

class ContainerTest extends TestCase
{
    /**
     * Register a service the way System::loadServices() does, from the
     * class name string written in config/app.php.
     */
    protected function registerService(string $configName): bool
    {
        $instance = new $configName;

        return Container::register($configName, [$instance, 'register'], $instance->isSingleton(), $instance::ALIAS);
    }

    public function testServiceRegisteredWithLeadingBackslashResolvesByClassConstant()
    {
        // config/app.php lists services as '\App\Services\Name'.
        $this->registerService('\\' . ContainerTestBackslashService::class);

        // ::class never has a leading backslash.
        $this->assertStringStartsNotWith('\\', ContainerTestBackslashService::class);
        $this->assertInstanceOf(
            ContainerTestBackslashService::class,
            Container::resolve(ContainerTestBackslashService::class)
        );
    }

    public function testServiceRegisteredWithLeadingBackslashResolvesByTheSameString()
    {
        $this->registerService('\\' . ContainerTestBackslashService::class);

        $this->assertInstanceOf(
            ContainerTestBackslashService::class,
            Container::resolve('\\' . ContainerTestBackslashService::class)
        );
    }

    public function testServiceRegisteredWithLeadingBackslashResolvesByAlias()
    {
        $this->registerService('\\' . ContainerTestBackslashService::class);

        $this->assertInstanceOf(
            ContainerTestBackslashService::class,
            Container::resolve(ContainerTestBackslashService::ALIAS)
        );
        $this->assertInstanceOf(
            ContainerTestBackslashService::class,
            Container::resolveAlias(ContainerTestBackslashService::ALIAS)
        );
    }

    public function testServiceRegisteredWithoutLeadingBackslashResolvesEitherWay()
    {
        $this->registerService(ContainerTestPlainService::class);

        $plain = Container::resolve(ContainerTestPlainService::class);
        $slashed = Container::resolve('\\' . ContainerTestPlainService::class);

        $this->assertInstanceOf(ContainerTestPlainService::class, $plain);
        $this->assertSame($plain, $slashed);
    }

    public function testSameClassIsRegisteredOnceWithOrWithoutTheBackslash()
    {
        $this->assertTrue($this->registerService(ContainerTestTwiceService::class));
        $this->assertFalse($this->registerService('\\' . ContainerTestTwiceService::class));
        $this->assertFalse($this->registerService(ContainerTestTwiceService::class));
    }

    public function testSingletonGivesTheSameInstance()
    {
        Container::singleton('\\' . ContainerTestSingleton::class, fn() => new ContainerTestSingleton);

        $first = Container::resolve(ContainerTestSingleton::class);

        $this->assertInstanceOf(ContainerTestSingleton::class, $first);
        $this->assertSame($first, Container::resolve(ContainerTestSingleton::class));
        $this->assertSame($first, Container::resolve('\\' . ContainerTestSingleton::class));
    }

    public function testRegisterWithoutSingletonGivesANewInstanceEachTime()
    {
        Container::register('\\' . ContainerTestFactory::class, fn() => new ContainerTestFactory);

        $first = Container::resolve(ContainerTestFactory::class);

        $this->assertInstanceOf(ContainerTestFactory::class, $first);
        $this->assertNotSame($first, Container::resolve(ContainerTestFactory::class));
    }

    public function testFindOrNewSingletonAcceptsALeadingBackslash()
    {
        $first = Container::findOrNewSingleton('\\' . ContainerTestFound::class);

        $this->assertInstanceOf(ContainerTestFound::class, $first);
        $this->assertSame($first, Container::findOrNewSingleton(ContainerTestFound::class));
        $this->assertSame($first, Container::resolve(ContainerTestFound::class));
    }

    public function testUnknownClassResolvesToNull()
    {
        $this->assertNull(Container::resolve('Core\\ContainerTestNotRegistered'));
        $this->assertNull(Container::resolve('\\Core\\ContainerTestNotRegistered'));
        $this->assertNull(Container::resolve('container-test-no-such-alias'));
    }

    public function testServicesFromConfigResolveByClassConstant()
    {
        $services = Config::get('app.services');

        $this->assertNotEmpty($services);

        foreach ($services as $service) {
            if (!class_exists($service)) {
                continue;
            }

            // Resolved through the same class name ::class would give.
            $this->assertNotNull(
                Container::resolve(ltrim($service, '\\')),
                "{$service} from config/app.php did not resolve without its leading backslash."
            );
        }
    }
}
