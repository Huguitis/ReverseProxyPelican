<?php

namespace ReverseProxy\Services;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use ReverseProxy\Exceptions\CommandException;

class CommandRunner
{
    public function run(string $command): ProcessResult
    {
        $timeout = (int) config('reverse-proxy.nginx.command_timeout', 120);

        $result = Process::timeout(max(1, $timeout))->run($command);

        if (! $result->successful()) {
            throw new CommandException(
                $command,
                trim($result->errorOutput()),
                trim($result->output()),
            );
        }

        return $result;
    }
}
