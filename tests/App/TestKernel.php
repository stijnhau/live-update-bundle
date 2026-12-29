<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\Tests\App;

use Stijnhau\LiveUpdateBundle\LiveChanges;
use Stijnhau\LiveUpdateBundle\StijnhauLiveUpdateBundle;
use Stijnhau\LiveUpdateBundle\Subscriptions;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Environment;

/** "test": the 0.x protocol. "v1": protocol 1.0. "off": no secret. */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public const string SECRET = 'a-secret-for-the-tests-of-at-least-256-bits';

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new StijnhauLiveUpdateBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/stijnhau_live_update_bundle_tests/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/stijnhau_live_update_bundle_tests/log';
    }

    public function page(Environment $twig): Response
    {
        return new Response($twig->render('page.html.twig'));
    }

    public function twoCalls(Subscriptions $subscriptions): Response
    {
        return new Response($subscriptions->url('urn:test:a')."\n".$subscriptions->url('urn:test:b', 'urn:test:a'));
    }

    public function plain(): Response
    {
        return new Response('plain');
    }

    /** User 1 does something that changes things for user 2 too. */
    public function change(LiveChanges $changes): Response
    {
        $changes->record(1, 'village');
        $changes->record(2, 'village');
        $changes->record(2, 'report');
        $changes->record(2, 'village');
        $changes->confirm();

        return new Response('changed');
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'router' => ['utf8' => true],
            'messenger' => ['transports' => ['async' => 'in-memory://']],
        ]);
        $container->extension('security', [
            'providers' => ['users' => ['id' => UserProvider::class]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'users', 'logout' => ['path' => '/logout']]],
        ]);
        $container->extension('twig', ['default_path' => __DIR__.'/templates', 'strict_variables' => true]);
        $container->extension('stijnhau_live_update', [
            'topic_prefix' => 'urn:test',
            'url' => 'http://hub.invalid/.well-known/mercure',
            'secret' => 'off' === $this->environment ? '' : self::SECRET,
            'record' => true,
        ] + ('v1' === $this->environment ? ['issuer' => 'test-app', 'audience' => 'https://test.invalid/.well-known/mercure', 'cookie_name' => 'mercure_access_token'] : []));
        $container->services()->set(UserProvider::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['page', 'twoCalls', 'plain', 'change'] as $name) {
            $routes->add($name, '/'.$name)->controller([$this, $name]);
        }
        $routes->add('logout', '/logout');
    }
}
