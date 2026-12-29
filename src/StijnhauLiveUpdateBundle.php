<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle;

use Stijnhau\LiveUpdateBundle\EventListener\PublishChangesListener;
use Stijnhau\LiveUpdateBundle\EventListener\SubscriberCookieListener;
use Stijnhau\LiveUpdateBundle\Test\RecordingHub;
use Stijnhau\LiveUpdateBundle\Twig\LiveUpdateExtension;
use Stijnhau\ModerationBundle\Event\BannedUserLoggedOutEvent;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\Jwt\DefaultClaimsTokenFactory;
use Symfony\Component\Mercure\Jwt\FactoryTokenProvider;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Twig\Environment;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/**
 * stijnhau_live_update:
 *     topic_prefix: 'urn:my-app'            # required
 *     url: '%env(MERCURE_URL)%'             # where the app publishes
 *     secret: '%env(MERCURE_JWT_SECRET)%'   # signs the tokens; empty: live updates are off
 *     public_path: /.well-known/mercure     # where browsers listen, on the app's own host
 *     issuer: ~                             # for a hub with an "issuer" block (protocol 1.0); none: the 0.x protocol
 *     audience: ~                           # that hub's resource_identifier
 *     cookie_name: ~                        # when the hub has its own cookie_name
 *     cookie_lifetime: 43200                # seconds a page can listen before it has to be loaded again
 *     timeout: 2                            # seconds publishing may wait for the hub
 *     record: false                         # tests: keep updates in Test\RecordingHub, send nothing
 */
final class StijnhauLiveUpdateBundle extends AbstractBundle
{
    public const string HUB = 'stijnhau_live_update.hub';
    public const string HTTP_CLIENT = 'stijnhau_live_update.http_client';

    protected string $extensionAlias = 'stijnhau_live_update';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('topic_prefix')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('url')->defaultValue('%env(MERCURE_URL)%')->cannotBeEmpty()->end()
                ->scalarNode('secret')->defaultValue('%env(MERCURE_JWT_SECRET)%')->end()
                ->scalarNode('public_path')
                    ->defaultValue('/.well-known/mercure')
                    ->validate()
                        ->ifTrue(static fn (mixed $path): bool => 1 !== preg_match('#^/[^/?\#][^?\#]*$#', (string) $path))
                        ->thenInvalid('%s must be a path on the app\'s own host, like /.well-known/mercure.')
                    ->end()
                ->end()
                ->scalarNode('issuer')->defaultNull()->end()
                ->scalarNode('audience')->defaultNull()->end()
                ->scalarNode('cookie_name')->defaultNull()->end()
                ->integerNode('cookie_lifetime')->defaultValue(43200)->min(60)->end()
                ->floatNode('timeout')->defaultValue(2)->min(0.1)->end()
                ->booleanNode('record')->defaultFalse()->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => (null === $config['issuer']) !== (null === $config['audience']))
                ->thenInvalid('Set both "issuer" and "audience" for a protocol 1.0 hub, or neither.')
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (interface_exists(AssetMapperInterface::class)) {
            $builder->prependExtensionConfig('framework', ['asset_mapper' => ['paths' => [__DIR__.'/../assets' => '@stijnhau/live-update-bundle']]]);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services()->defaults()->private();
        $protocol = null === $config['issuer'] ? ProtocolVersion::Legacy : ProtocolVersion::V1;
        $cookieName = $config['cookie_name'] ?? $protocol->getDefaultCookieName();

        // Its own client: the app's could wait a minute for a hub that doesn't answer.
        $services->set(self::HTTP_CLIENT)
            ->class(HttpClient::class)
            ->factory([HttpClient::class, 'create'])
            ->args([['timeout' => $config['timeout'], 'max_duration' => $config['timeout'] + 1]]);

        // Protocol 1.0 wants these claims in every token.
        $claims = ProtocolVersion::Legacy === $protocol ? [] : [
            'iss' => $config['issuer'],
            'aud' => $config['audience'],
            'sub' => $config['issuer'],
            'client_id' => $config['issuer'],
        ];
        $services->set('stijnhau_live_update.token_factory', DefaultClaimsTokenFactory::class)
            ->args([
                inline_service(LcobucciFactory::class)->arg('$secret', $config['secret'])->arg('$protocolVersion', $protocol),
                $claims,
            ]);
        $services->set('stijnhau_live_update.hub.remote', Hub::class)
            ->args([
                $config['url'],
                inline_service(FactoryTokenProvider::class)->args([
                    service('stijnhau_live_update.token_factory'),
                    [inline_service(Grant::class)->args([[Grant::ACTION_PUBLISH], ['*']])],
                ]),
                service('stijnhau_live_update.token_factory'),
                $config['public_path'],
                service(self::HTTP_CLIENT),
                $cookieName,
                $protocol,
            ]);
        if ($config['record']) {
            $services->set(self::HUB, RecordingHub::class)->args([service('stijnhau_live_update.hub.remote')]);
        } else {
            $services->alias(self::HUB, 'stijnhau_live_update.hub.remote');
        }

        $services->set(Topics::class)->args([$config['topic_prefix']])->public();

        $services->set(LiveUpdates::class)
            ->args([service_closure(self::HUB), $config['secret'], service('clock'), service('logger')->nullOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'live_update'])
            ->public();

        $services->set(LiveChanges::class)
            ->tag('kernel.reset', ['method' => 'reset'])
            ->public();

        $services->set(Subscriptions::class)
            ->args([service(LiveUpdates::class), service('request_stack'), $config['public_path'], $protocol, service('security.token_storage')->nullOnInvalid()])
            ->public();

        $cookie = $services->set(SubscriberCookieListener::class)
            ->args([service(Subscriptions::class), service_closure(self::HUB), service('clock'), $cookieName, $config['public_path'], $config['cookie_lifetime']])
            ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onResponse']);
        if (class_exists(LogoutEvent::class)) {
            $cookie->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'onLogout']);
        }
        if (class_exists(BannedUserLoggedOutEvent::class)) {
            $cookie->tag('kernel.event_listener', ['event' => BannedUserLoggedOutEvent::class, 'method' => 'onBan']);
        }

        $changes = $services->set(PublishChangesListener::class)
            ->args([service(LiveChanges::class), service(LiveUpdates::class), service(Topics::class), service('security.token_storage')->nullOnInvalid()])
            ->tag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'onTerminate']);
        if (class_exists(ConsoleEvents::class)) {
            $changes->tag('kernel.event_listener', ['event' => ConsoleEvents::TERMINATE, 'method' => 'onDone']);
        }
        if (class_exists(WorkerMessageHandledEvent::class)) {
            $changes
                ->tag('kernel.event_listener', ['event' => WorkerMessageHandledEvent::class, 'method' => 'onDone'])
                ->tag('kernel.event_listener', ['event' => WorkerMessageFailedEvent::class, 'method' => 'onFailure']);
        }

        if (class_exists(Environment::class)) {
            $services->set(LiveUpdateExtension::class)
                ->args([service(Subscriptions::class), service(Topics::class)])
                ->tag('twig.extension');
        }
    }
}
