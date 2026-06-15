<?php

namespace ReverseProxy\Exceptions;

use RuntimeException;

class CommandException extends RuntimeException
{
    public function __construct(
        public readonly string $command,
        public readonly string $errorOutput,
        public readonly string $commandOutput,
    ) {
        $detail = $errorOutput !== '' ? $errorOutput : ($commandOutput !== '' ? $commandOutput : 'unknown error');

        parent::__construct("Command \"{$command}\" failed: {$detail}");
    }

    public function detail(): string
    {
        return $this->errorOutput !== '' ? $this->errorOutput : $this->commandOutput;
    }
}
