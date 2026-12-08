<?php

namespace Tests;

use App\Sms\SmsSender;
use RuntimeException;

class FakeSms implements SmsSender
{
    /** @var array<int, array{string, string}> */
    public array $sent = [];

    public bool $down = false;

    public function send(string $phone, string $message): void
    {
        if ($this->down) {
            throw new RuntimeException('opérateur indisponible');
        }
        $this->sent[] = [$phone, $message];
    }

    public function lastCode(): string
    {
        preg_match('/\b\d{6}\b/', end($this->sent)[1], $m);

        return $m[0];
    }
}
