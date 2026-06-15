<?php

namespace ReverseProxy\Support;

use InvalidArgumentException;
use ReverseProxy\Exceptions\ProxyException;
use Throwable;

class ProxyError
{
    public static function userMessage(Throwable $exception): string
    {
        if ($exception instanceof ProxyException || $exception instanceof InvalidArgumentException) {
            return $exception->getMessage();
        }

        report($exception);

        return trans('reverse-proxy::strings.notifications.failed_generic');
    }
}
