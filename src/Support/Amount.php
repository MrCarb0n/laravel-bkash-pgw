<?php

namespace Tiash\LaravelBkash\Support;

class Amount
{
    public static function format(float|int|string $amount): string
    {
        if (is_string($amount)) {
            $amount = trim($amount);
            if (!preg_match('/^(0|[1-9]\d*)(\.\d{1,2})?$/', $amount)) {
                throw new \InvalidArgumentException("Invalid amount: {$amount}");
            }
        } elseif (!is_finite((float) $amount) || (float) $amount < 0) {
            throw new \InvalidArgumentException("Invalid amount: {$amount}");
        } elseif (abs((float) $amount * 100 - round((float) $amount * 100)) > 1e-6) {
            // Fractional cents (e.g. 19.999) must not silently round to other money.
            throw new \InvalidArgumentException("Invalid amount: {$amount}");
        }

        return number_format((float) $amount, 2, '.', '');
    }

    public static function validate(float|int|string $amount): bool
    {
        try {
            return (float) self::format($amount) > 0;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
