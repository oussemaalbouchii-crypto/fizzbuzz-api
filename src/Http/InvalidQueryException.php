<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class InvalidQueryException extends BadRequestHttpException
{
    /**
     * @param list<array{field: string, message: string}> $violations
     */
    public function __construct(public readonly array $violations)
    {
        parent::__construct('The query parameters are invalid.');
    }
}
