<?php
declare(strict_types=1);

namespace ObedPrint\Core;

final class ValidationException extends HttpException
{
    public function __construct(array $fields, string $message = 'Please correct the highlighted fields.')
    {
        parent::__construct(422, $message, $fields);
    }
}
