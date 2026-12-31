<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Domain\FizzBuzzRequest;
use App\Http\ExceptionListener;
use App\Http\FizzBuzzController;
use App\Http\NoStoreListener;
use App\Http\ProblemResponder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[CoversClass(FizzBuzzController::class)]
#[CoversClass(ExceptionListener::class)]
#[CoversClass(NoStoreListener::class)]
#[CoversClass(ProblemResponder::class)]
final class FizzBuzzEndpointTest extends WebTestCase
{
    private const string NOMINAL = '/fizzbuzz?int1=3&int2=5&limit=15&str1=fizz&str2=buzz';

    public function testReturnsTheSequenceAsJson(): void
    {
        $client = self::createClient();
        $client->request('GET', self::NOMINAL);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame(
            '["1","2","fizz","4","buzz","fizz","7","8","fizz","buzz","11","fizz","13","14","fizzbuzz"]',
            $client->getResponse()->getContent(),
        );
    }

    public function testWritesNonAsciiCharactersAsTheyAre(): void
    {
        $client = self::createClient();
        $client->request('GET', '/fizzbuzz', ['int1' => '2', 'int2' => '3', 'limit' => '3', 'str1' => 'fïzz', 'str2' => '🐝']);

        self::assertSame('["1","fïzz","🐝"]', $client->getResponse()->getContent());
    }

    // The default protections of JsonResponse against embedding in HTML still apply.
    public function testKeepsHtmlCharactersEscaped(): void
    {
        $client = self::createClient();
        $client->request('GET', '/fizzbuzz', ['int1' => '1', 'int2' => '2', 'limit' => '1', 'str1' => '<\'&">', 'str2' => 'b']);

        self::assertSame('["\\u003C\\u0027\\u0026\\u0022\\u003E"]', $client->getResponse()->getContent());
    }

    public function testKeepsTheParsedRequestForLaterListeners(): void
    {
        $client = self::createClient();
        $client->request('GET', self::NOMINAL);

        self::assertEquals(
            new FizzBuzzRequest(3, 5, 15, 'fizz', 'buzz'),
            $client->getRequest()->attributes->get('fizzbuzz_request'),
        );
    }

    public function testAcceptsTheLimitConfiguredInTheEnvironment(): void
    {
        $client = self::createClient();
        $client->request('GET', '/fizzbuzz?int1=3&int2=5&limit=10000&str1=fizz&str2=buzz');

        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function limitVariables(): iterable
    {
        yield 'largest limit' => ['FIZZBUZZ_MAX_LIMIT'];
        yield 'largest string length' => ['FIZZBUZZ_MAX_STRING_LENGTH'];
        yield 'connection timeout' => ['DATABASE_CONNECT_TIMEOUT'];
        yield 'rate limit' => ['RATE_LIMIT_PER_MINUTE'];
        yield 'database retry delay' => ['DATABASE_RETRY_AFTER'];
    }

    // Compose forwards a variable set to nothing as an empty string.
    #[DataProvider('limitVariables')]
    public function testAnEmptyVariableMeansItsDefault(string $variable): void
    {
        $configured = $_ENV[$variable];
        $_ENV[$variable] = '';

        try {
            $client = self::createClient();
            $client->request('GET', self::NOMINAL);

            self::assertResponseStatusCodeSame(200);
            // A successful response does not prove that these two were read with a valid value: the
            // connection is only used after the response, and the test limit differs from the default.
            if ('DATABASE_CONNECT_TIMEOUT' === $variable) {
                $options = self::getContainer()->get(Connection::class)->getParams()['driverOptions'] ?? [];
                self::assertSame(2, $options[\PDO::ATTR_TIMEOUT] ?? null);
            }
            if ('RATE_LIMIT_PER_MINUTE' === $variable) {
                self::assertResponseHeaderSame('RateLimit-Limit', '120');
            }
        } finally {
            $_ENV[$variable] = $configured;
        }
    }

    public function testRejectsInvalidParametersWithAProblem(): void
    {
        $client = self::createClient();
        $client->request('GET', '/fizzbuzz?int1[]=3&int2=5&limit=10001&str1=fizz&str2='.str_repeat('a', 33));

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Bad Request',
            'status' => 400,
            'detail' => 'The query parameters are invalid.',
            'errors' => [
                ['field' => 'int1', 'message' => 'must be a string'],
                ['field' => 'limit', 'message' => 'must be at most 10000'],
                ['field' => 'str2', 'message' => 'must be 1 to 32 characters long'],
            ],
        ], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
        self::assertFalse($client->getRequest()->attributes->has('fizzbuzz_request'));
    }
}
