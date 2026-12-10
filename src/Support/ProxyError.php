<?php

namespace ReverseProxy\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use ReverseProxy\Exceptions\ProxyException;
use Throwable;

class ProxyError
{
    public static function userMessage(Throwable $exception, bool $verbose = false): string
    {
        if ($exception instanceof ProxyException) {
            return $exception->getMessage();
        }

        if ($exception instanceof LockTimeoutException) {
            return trans('reverse-proxy::strings.errors.busy');
        }

        report($exception);

        return $verbose ? $exception->getMessage() : trans('reverse-proxy::strings.notifications.failed_generic');
    }
}
