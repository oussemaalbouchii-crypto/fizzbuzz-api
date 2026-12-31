<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\ExceptionListener;
use App\Http\ProblemResponder;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\KernelEvents;

#[CoversClass(ExceptionListener::class)]
#[CoversClass(ProblemResponder::class)]
final class ErrorFormatTest extends WebTestCase
{
    public function testUnknownRouteIsAProblem(): void
    {
        $client = self::createClient();
        $client->request('GET', '/nope');

        $this->assertProblem($client, 404, 'Not Found', 'The requested resource does not exist.');
    }

    // The router of Symfony would redirect this, with an HTML body.
    public function testTrailingSlashIsAnUnknownRoute(): void
    {
        $client = self::createClient();
        $client->request('GET', '/fizzbuzz/?int1=3&int2=5&limit=15&str1=fizz&str2=buzz');

        $this->assertProblem($client, 404, 'Not Found', 'The requested resource does not exist.');
        self::assertFalse($client->getResponse()->headers->has('Location'));
    }

    // HEAD is redirected like GET. Its response has no body.
    public function testTrailingSlashIsNotRedirectedForHead(): void
    {
        $client = self::createClient();
        $client->request('HEAD', '/fizzbuzz/');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertFalse($client->getResponse()->headers->has('Location'));
    }

    public function testWrongMethodIsAProblemListingTheAllowedOnes(): void
    {
        $client = self::createClient();
        $client->request('POST', '/fizzbuzz');

        $this->assertProblem($client, 405, 'Method Not Allowed', 'This method is not allowed for this resource.');
        self::assertResponseHeaderSame('Allow', 'GET');
    }

    // The test kernel runs with debug on, the mode in which Symfony would show its exception page.
    public function testUnexpectedExceptionIsAProblemWithoutItsDetails(): void
    {
        $client = self::createClient();
        self::getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static fn (): never => throw new \RuntimeException('secret internal message'),
        );
        $client->request('GET', '/fizzbuzz');

        $this->assertProblem($client, 500, 'Internal Server Error', 'An unexpected error occurred.');
    }

    private function assertProblem(KernelBrowser $client, int $status, string $title, string $detail): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        // An exact comparison: nothing else, such as a message or a trace, may be in the body.
        self::assertSame(
            ['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail],
            json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }
}
