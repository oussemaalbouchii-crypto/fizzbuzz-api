<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\RateLimitListener;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

#[CoversClass(RateLimitListener::class)]
final class RateLimitTest extends WebTestCase
{
    private const string FIZZ_BUZZ = '/fizzbuzz?int1=3&int2=5&limit=15&str1=fizz&str2=buzz';

    private KernelBrowser $client;

    private mixed $configuredLimit;

    protected function setUp(): void
    {
        // Read when the container needs it: the other tests keep the value of phpunit.dist.xml.
        $this->configuredLimit = $_ENV['RATE_LIMIT_PER_MINUTE'];
        $_ENV['RATE_LIMIT_PER_MINUTE'] = '2';
        $this->client = self::createClient();
        // The requests of one test must share the state of the limiter: a single kernel serves them, and
        // its pool survives the reset of the services between two requests. It goes with the test.
        $this->client->disableReboot();
        self::getContainer()->set('cache.rate_limits', new class extends ArrayAdapter {
            public function reset(): void
            {
            }
        });
        self::getContainer()->get(Connection::class)->executeStatement('TRUNCATE fizzbuzz_request_stats');
    }

    protected function tearDown(): void
    {
        $_ENV['RATE_LIMIT_PER_MINUTE'] = $this->configuredLimit;

        parent::tearDown();
    }

    public function testTellsWhatIsLeft(): void
    {
        $this->client->request('GET', self::FIZZ_BUZZ);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('RateLimit-Limit', '2');
        self::assertResponseHeaderSame('RateLimit-Remaining', '1');
        self::assertFalse($this->client->getResponse()->headers->has('Retry-After'));
    }

    public function testRejectsTheRequestsAboveTheLimit(): void
    {
        $this->client->request('GET', self::FIZZ_BUZZ);
        $this->client->request('GET', self::FIZZ_BUZZ);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('RateLimit-Remaining', '0');

        $this->client->request('GET', self::FIZZ_BUZZ, server: ['HTTP_X_REQUEST_ID' => 'limited']);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('X-Request-Id', 'limited');
        self::assertResponseHeaderSame('RateLimit-Limit', '2');
        self::assertResponseHeaderSame('RateLimit-Remaining', '0');
        $retryAfter = (string) $this->client->getResponse()->headers->get('Retry-After');
        self::assertMatchesRegularExpression('/^[1-9][0-9]*\z/', $retryAfter);
        self::assertLessThanOrEqual(120, (int) $retryAfter);
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Too Many Requests', 'status' => 429, 'detail' => 'Too many requests, retry later.'],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
        self::assertFalse($this->client->getRequest()->attributes->has('fizzbuzz_request'));
        self::assertSame(2, self::getContainer()->get(Connection::class)->fetchOne('SELECT hits FROM fizzbuzz_request_stats'));
    }

    public function testCountsStatisticsAndRejectedQueriesInTheSameLimit(): void
    {
        $this->client->request('GET', '/stats');
        self::assertResponseHeaderSame('RateLimit-Remaining', '1');
        $this->client->request('GET', '/fizzbuzz');
        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('RateLimit-Remaining', '0');

        $this->client->request('GET', '/stats');
        self::assertResponseStatusCodeSame(429);
    }

    public function testLimitsNeitherHealthNorUnknownRoutes(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->client->request('GET', '/health');
            self::assertResponseStatusCodeSame(200);
            self::assertFalse($this->client->getResponse()->headers->has('RateLimit-Limit'));
            $this->client->request('GET', '/nope');
            self::assertResponseStatusCodeSame(404);
        }

        $this->client->request('GET', self::FIZZ_BUZZ);
        self::assertResponseHeaderSame('RateLimit-Remaining', '1');
    }

    public function testLimitsEachClientSeparately(): void
    {
        $this->client->request('GET', '/stats');
        $this->client->request('GET', '/stats');
        $this->client->request('GET', '/stats', server: ['REMOTE_ADDR' => '203.0.113.7']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('RateLimit-Remaining', '1');
    }

    public function testTakesTheClientAddressFromATrustedProxyOnly(): void
    {
        // 127.0.0.1, the address of the test client, is the default trusted proxy.
        foreach (['198.51.100.1', '198.51.100.1', '198.51.100.2'] as $client) {
            $this->client->request('GET', '/stats', server: ['HTTP_X_FORWARDED_FOR' => $client]);
            self::assertResponseStatusCodeSame(200);
        }

        foreach (['198.51.100.3' => 200, '198.51.100.4' => 200, '198.51.100.5' => 429] as $client => $status) {
            $this->client->request('GET', '/stats', server: ['REMOTE_ADDR' => '203.0.113.8', 'HTTP_X_FORWARDED_FOR' => $client]);
            self::assertResponseStatusCodeSame($status);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLimits(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'not a number' => ['abc'];
    }

    // Letting every request through would do the opposite of what "0" may have been written for.
    #[DataProvider('invalidLimits')]
    public function testAnInvalidLimitIsAnErrorAndNotNoLimit(string $limit): void
    {
        $_ENV['RATE_LIMIT_PER_MINUTE'] = $limit;
        $this->client->catchExceptions(false);
        $this->expectExceptionMessage('RATE_LIMIT_PER_MINUTE');

        $this->client->request('GET', self::FIZZ_BUZZ);
    }

    #[DataProvider('invalidLimits')]
    public function testAnInvalidLimitBreaksTheLimitedEndpointsOnly(string $limit): void
    {
        $_ENV['RATE_LIMIT_PER_MINUTE'] = $limit;

        foreach ([self::FIZZ_BUZZ => 500, '/stats' => 500, '/health' => 200] as $path => $status) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame($status);
        }
    }

    public function testLetsTheRequestThroughWhenTheStorageFails(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $context];
            }
        };
        $failure = new CacheException('APCu is not enabled.');
        $listener = new RateLimitListener(static fn (): RateLimiterFactoryInterface => throw $failure, $logger);
        $event = $this->requestEvent();

        $listener->onRequest($event);

        self::assertFalse($event->hasResponse());
        self::assertSame([['error', ['exception' => $failure]]], $logger->records);
    }

    public function testDoesNotSwallowProgrammingErrors(): void
    {
        $listener = new RateLimitListener(static fn (): RateLimiterFactoryInterface => throw new \TypeError('bug'), new NullLogger());

        $this->expectException(\TypeError::class);

        $listener->onRequest($this->requestEvent());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function clientAddresses(): iterable
    {
        yield 'IPv4, whole' => ['203.0.113.7', '203.0.113.7'];
        yield 'IPv6, its /64' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'];
        yield 'IPv6, same /64' => ['2001:DB8:1:2::ffff', '2001:db8:1:2::/64'];
        yield 'IPv6, next /64' => ['2001:db8:1:3::1', '2001:db8:1:3::/64'];
        yield 'IPv4 mapped in IPv6' => ['::ffff:203.0.113.7', '203.0.113.7'];
        yield 'not an address' => ['unknown', 'unknown'];
    }

    #[DataProvider('clientAddresses')]
    public function testDerivesTheKeyFromTheClientAddress(string $address, string $key): void
    {
        self::assertSame($key, RateLimitListener::keyOf($address));
    }

    public function testSharesOneLimitWithinAnIpv6Subnet(): void
    {
        foreach (['2001:db8::1' => 200, '2001:db8::2' => 200, '2001:db8::3' => 429, '2001:db8:0:1::1' => 200] as $address => $status) {
            $this->client->request('GET', '/stats', server: ['REMOTE_ADDR' => $address]);
            self::assertResponseStatusCodeSame($status);
        }
    }

    private function requestEvent(): RequestEvent
    {
        return new RequestEvent(
            self::$kernel ?? self::fail('No kernel.'),
            new Request(attributes: ['_route' => 'fizzbuzz']),
            HttpKernelInterface::MAIN_REQUEST,
        );
    }
}
