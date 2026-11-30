<?php

namespace App\Services;

use RuntimeException;

class AppUpdateException extends RuntimeException
{
    public function __construct(
        string $error,
        int $status = 422,
        private readonly array $details = []
    ) {
        parent::__construct($error, $status);
    }

    public function error(): string
    {
        return $this->getMessage();
    }

    public function status(): int
    {
        return $this->getCode() ?: 422;
    }

    public function details(): array
    {
        return $this->details;
    }
}
