<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\RequestIdListener;
use App\Http\RequestIdProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[CoversClass(RequestIdListener::class)]
#[CoversClass(RequestIdProcessor::class)]
final class RequestIdTest extends WebTestCase
{
    private const string FIZZ_BUZZ = '/fizzbuzz?int1=3&int2=5&limit=15&str1=fizz&str2=buzz';

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedIds(): iterable
    {
        yield 'every allowed character' => ['aZ09._-'];
        yield 'one character' => ['a'];
        yield '128 characters' => [str_repeat('a', 128)];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedIds(): iterable
    {
        yield 'empty' => [''];
        yield '129 characters' => [str_repeat('a', 129)];
        yield 'space' => ['a b'];
        yield 'trailing line feed' => ["abc\n"];
        yield 'non ASCII' => ['é'];
        yield 'quote' => ['a"b'];
    }

    #[DataProvider('acceptedIds')]
    public function testKeepsAValidId(string $id): void
    {
        $client = self::createClient();
        $client->request('GET', self::FIZZ_BUZZ, server: ['HTTP_X_REQUEST_ID' => $id]);

        self::assertResponseHeaderSame('X-Request-Id', $id);
    }

    #[DataProvider('rejectedIds')]
    public function testReplacesAnInvalidId(string $id): void
    {
        $client = self::createClient();
        $client->request('GET', self::FIZZ_BUZZ, server: ['HTTP_X_REQUEST_ID' => $id]);

        $this->assertGeneratedId((string) $client->getResponse()->headers->get('X-Request-Id'));
    }

    public function testGeneratesADifferentIdForEachRequest(): void
    {
        $client = self::createClient();
        $client->request('GET', self::FIZZ_BUZZ);
        $first = (string) $client->getResponse()->headers->get('X-Request-Id');
        $client->request('GET', self::FIZZ_BUZZ);
        $second = (string) $client->getResponse()->headers->get('X-Request-Id');

        $this->assertGeneratedId($first);
        $this->assertGeneratedId($second);
        self::assertNotSame($first, $second);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function errors(): iterable
    {
        yield 'invalid query' => ['GET', '/fizzbuzz', 400];
        yield 'unknown route' => ['GET', '/nope', 404];
        yield 'trailing slash' => ['GET', '/fizzbuzz/', 404];
        yield 'wrong method' => ['POST', '/fizzbuzz', 405];
    }

    #[DataProvider('errors')]
    public function testIsPresentOnErrors(string $method, string $uri, int $status): void
    {
        $client = self::createClient();
        $client->request($method, $uri, server: ['HTTP_X_REQUEST_ID' => 'from-the-client']);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('X-Request-Id', 'from-the-client');
    }

    public function testIsPresentWhenAnExceptionIsThrownBeforeItIsRead(): void
    {
        $client = self::createClient();
        $marker = 'early-'.bin2hex(random_bytes(8));
        self::getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static fn (RequestEvent $event): never => throw new \RuntimeException($marker),
            4096,
        );
        $client->request('GET', self::FIZZ_BUZZ);

        self::assertResponseStatusCodeSame(500);
        $id = (string) $client->getResponse()->headers->get('X-Request-Id');
        $this->assertGeneratedId($id);
        // The error is logged before the response exists: its record must carry the same id.
        self::assertStringContainsString('{"request_id":"'.$id.'"}', $this->loggedLine($marker));
    }

    public function testIsAddedToTheLogRecordsOfTheRequest(): void
    {
        $client = self::createClient();
        $marker = 'marker-'.bin2hex(random_bytes(8));
        self::getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::CONTROLLER,
            static function () use ($marker): void {
                self::getContainer()->get(LoggerInterface::class)->warning($marker);
            },
        );

        $client->request('GET', self::FIZZ_BUZZ, server: ['HTTP_X_REQUEST_ID' => 'logged-'.$marker]);

        self::assertStringContainsString('{"request_id":"logged-'.$marker.'"}', $this->loggedLine('.WARNING: '.$marker));
    }

    private function loggedLine(string $needle): string
    {
        $lines = array_values(array_filter(
            explode("\n", (string) file_get_contents(self::getContainer()->getParameter('kernel.logs_dir').'/test.log')),
            static fn (string $line): bool => str_contains($line, $needle),
        ));
        self::assertCount(1, $lines);

        return $lines[0];
    }

    private function assertGeneratedId(string $id): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $id);
    }
}
