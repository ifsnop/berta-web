<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * A request that cannot be accepted as it is (bad input or a conflict). The API turns it into a 4xx answer.
 */
class InvalidRequest extends \RuntimeException
{
    /** @param array<string, mixed> $details more fields for the JSON answer, next to 'error' */
    public function __construct(string $message, public readonly int $httpStatus = 400, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
