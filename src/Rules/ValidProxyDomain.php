<?php

namespace ReverseProxy\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use ReverseProxy\Exceptions\ProxyException;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\DomainValidator;

class ValidProxyDomain implements ValidationRule
{
    public function __construct(private readonly ?ServerProxy $ignore = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            app(DomainValidator::class)->validate((string) $value, $this->ignore);
        } catch (ProxyException $exception) {
            $fail($exception->getMessage());
        }
    }
}
