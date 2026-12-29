<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use Stijnhau\LiveUpdateBundle\LiveChanges;
use Stijnhau\LiveUpdateBundle\LiveUpdates;
use Stijnhau\LiveUpdateBundle\StijnhauLiveUpdateBundle;
use Stijnhau\LiveUpdateBundle\Test\RecordingHub;
use Stijnhau\LiveUpdateBundle\Tests\App\TestKernel;
use Stijnhau\LiveUpdateBundle\Tests\App\User;
use Stijnhau\LiveUpdateBundle\Topics;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

final class LiveUpdateTest extends WebTestCase
{
    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        RecordingHub::clear();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        restore_exception_handler();
    }

    public function testAPageGetsAnAddressAndTheCookieForItsTopics(): void
    {
        $client = self::client();
        $client->request('GET', '/page');

        self::assertSame('/.well-known/mercure?topic=urn%3Atest%3Auser%3A1&topic=urn%3Atest%3Achat%3Aglobal', self::url($client));
        $cookie = self::cookie($client);
        self::assertSame('mercureAuthorization', $cookie->getName());
        self::assertSame('/.well-known/mercure', $cookie->getPath());
        self::assertTrue($cookie->isHttpOnly());
        self::assertFalse($cookie->isSecure());
        self::assertSame('strict', $cookie->getSameSite());
        $claims = self::claims($cookie);
        self::assertSame(['subscribe' => ['urn:test:user:1', 'urn:test:chat:global']], $claims['mercure']);
        self::assertEqualsWithDelta(time() + 43200, $claims['exp'], 5);
        self::assertStringContainsString('private', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testProtocol1(): void
    {
        $client = self::client('v1');
        $client->request('GET', '/page');

        self::assertSame('/.well-known/mercure?match=urn%3Atest%3Auser%3A1&match=urn%3Atest%3Achat%3Aglobal', self::url($client));
        self::assertSame('mercure_access_token', self::cookie($client)->getName());
        $claims = self::claims(self::cookie($client));
        self::assertSame(['test-app', 'https://test.invalid/.well-known/mercure', 'test-app'], [$claims['iss'], $claims['aud'], $claims['client_id']]);
        self::assertSame(['subscribe'], $claims['authorization_details'][0]['actions']);
        self::assertSame([['match' => 'urn:test:user:1'], ['match' => 'urn:test:chat:global']], $claims['authorization_details'][0]['topics']);
    }

    public function testTheCookieIsSecureOverHttps(): void
    {
        $client = self::client();
        $client->request('GET', 'https://localhost/page');

        self::assertTrue(self::cookie($client)->isSecure());
    }

    public function testEveryCallInARequestCounts(): void
    {
        $client = self::client();
        $client->request('GET', '/twoCalls');

        self::assertSame(['subscribe' => ['urn:test:a', 'urn:test:b']], self::claims(self::cookie($client))['mercure']);
    }

    public function testNoCookieForAPageThatDoesNotListen(): void
    {
        $client = self::client();
        $client->request('GET', '/plain');

        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testLogoutEndsTheSubscription(): void
    {
        $client = self::client();
        $client->request('GET', '/page');
        $client->request('GET', '/logout');

        self::assertResponseRedirects();
        self::assertTrue(self::cookie($client)->isCleared());
        self::assertSame('/.well-known/mercure', self::cookie($client)->getPath());
        self::assertNull($client->getCookieJar()->get('mercureAuthorization', '/.well-known/mercure'));
    }

    public function testChangesAreOneUpdatePerUserButNotForWhoMadeThem(): void
    {
        self::client()->request('GET', '/change');

        self::assertCount(1, RecordingHub::updates());
        self::assertTrue(RecordingHub::updates()[0]->isPrivate());
        self::assertSame([['kinds' => ['village', 'report']]], RecordingHub::data('urn:test:user:2'));
    }

    public function testAWorkersChangesGoToEveryoneOnceTheMessageIsHandled(): void
    {
        self::bootKernel();
        $changes = self::getContainer()->get(LiveChanges::class);
        $changes->record(1, 'queue');
        $changes->confirm();
        $changes->record(2, 'queue'); // never saved

        self::assertSame([], RecordingHub::updates());
        self::getContainer()->get('event_dispatcher')->dispatch(new WorkerMessageHandledEvent(new Envelope(new \stdClass()), 'async'));

        self::assertSame([['kinds' => ['queue']]], RecordingHub::data());
        self::assertSame([['kinds' => ['queue']]], RecordingHub::data('urn:test:user:1'));
    }

    public function testAFailedMessageAnnouncesNothing(): void
    {
        self::bootKernel();
        $changes = self::getContainer()->get(LiveChanges::class);
        $changes->record(1, 'queue');
        $changes->confirm();
        $changes->record(2, 'queue');
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->dispatch(new WorkerMessageFailedEvent(new Envelope(new \stdClass()), 'async', new \RuntimeException()));
        $changes->confirm();
        $dispatcher->dispatch(new WorkerMessageHandledEvent(new Envelope(new \stdClass()), 'async'));

        self::assertSame([], RecordingHub::updates());
    }

    public function testWithoutASecretEverythingIsOff(): void
    {
        $client = self::client('off');
        $client->request('GET', '/page');

        self::assertSame('', self::url($client));
        self::assertSame([], $client->getResponse()->headers->getCookies());
        self::assertFalse(self::getContainer()->get(LiveUpdates::class)->publish('urn:test:a', []));
        $client->request('GET', '/change');
        self::assertSame([], RecordingHub::updates());
    }

    public function testAHubThatIsDownIsLoggedAndLeftAloneForAWhile(): void
    {
        $calls = 0;
        $down = true;
        $hub = self::createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function () use (&$calls, &$down): string {
            ++$calls;

            return $down ? throw new \RuntimeException('Failed to send an update.', previous: new \RuntimeException('Connection refused')) : 'id';
        });
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = $context['message'];
            }
        };
        $clock = new MockClock();
        $updates = new LiveUpdates(static fn (): HubInterface => $hub, 'secret', $clock, $logger);

        self::assertFalse($updates->publish('a', []));
        self::assertFalse($updates->publish('b', []));
        self::assertSame(1, $calls);
        self::assertSame(['Connection refused'], $logger->messages);

        $down = false;
        $clock->sleep(10);
        self::assertTrue($updates->publish('c', []));
        self::assertTrue($updates->publish('d', []));
        self::assertSame(3, $calls);
    }

    public function testDataThatCannotBeSentIsAMistakeInTheApp(): void
    {
        self::bootKernel();

        $this->expectException(\JsonException::class);
        self::getContainer()->get(LiveUpdates::class)->publish('a', ['name' => "\xB1"]);
    }

    public function testTopics(): void
    {
        $topics = new Topics('urn:game');

        self::assertSame('urn:game:race:12:chat', $topics->name('race', 12, 'chat'));
        self::assertSame('urn:game:user:7:messages', $topics->user(new User(7), 'messages'));
        self::assertSame('urn:game:user:7', $topics->user(7));
        $this->expectException(\LogicException::class);
        $topics->user(new User(null));
    }

    #[TestWith([['public_path' => 'https://hub.example.com/.well-known/mercure']])]
    #[TestWith([['public_path' => '//hub.example.com/mercure']])]
    #[TestWith([['issuer' => 'app']])]
    #[TestWith([['audience' => 'https://app.example.com']])]
    public function testConfigurationThatCannotWork(array $config): void
    {
        $extension = (new StijnhauLiveUpdateBundle())->getContainerExtension();
        self::assertNotNull($extension);

        $this->expectException(InvalidConfigurationException::class);
        $extension->load([['topic_prefix' => 'urn:test'] + $config], new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test', 'kernel.build_dir' => sys_get_temp_dir()])));
    }

    private static function client(string $environment = 'test'): KernelBrowser
    {
        $client = self::createClient(['environment' => $environment]);

        return $client->loginUser(new User(1));
    }

    private static function url(KernelBrowser $client): string
    {
        return html_entity_decode(trim((string) $client->getResponse()->getContent()));
    }

    private static function cookie(KernelBrowser $client): Cookie
    {
        $cookies = array_values(array_filter($client->getResponse()->headers->getCookies(), static fn (Cookie $cookie): bool => str_contains(strtolower($cookie->getName()), 'mercure')));
        self::assertCount(1, $cookies);

        return $cookies[0];
    }

    /** @return array<string, mixed> */
    private static function claims(Cookie $cookie): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/'), true), true, flags: \JSON_THROW_ON_ERROR);
    }
}
