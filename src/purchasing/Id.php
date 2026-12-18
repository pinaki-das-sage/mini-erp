<?php
declare(strict_types=1);

namespace MiniErp\purchasing;

use MiniErp\shared\AppError;

final class Id
{
    public const MAX = 999999999999999;

    public static function fromInput(mixed $value, string $field = 'id'): int
    {
        if (!is_int($value) || $value < 1 || $value > self::MAX) {
            throw new AppError('VALIDATION_ERROR', $field . ' must be a positive JSON integer of at most 15 digits.');
        }
        return $value;
    }

    public static function fromRoute(mixed $value, string $field = 'id'): int
    {
        if (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,14}\z/', $value)) {
            throw new AppError('VALIDATION_ERROR', $field . ' must be a positive integer of at most 15 digits.');
        }
        return (int) $value;
    }
}
