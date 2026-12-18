<?php
declare(strict_types=1);
namespace MiniErp\Tests\unit\purchasing;
use MiniErp\purchasing\Quantity;
use MiniErp\shared\AppError;
use PHPUnit\Framework\TestCase;
final class QuantityTest extends TestCase
{
    public function testPositiveWholeNumbersArePreserved(): void
    {
        foreach ([1, 2.0, 9999999999] as $value) self::assertSame((int) $value, Quantity::fromInput($value));
        self::assertSame(2, Quantity::fromStored('2.000'));
    }
    public function testFractionalAndInvalidInputsAreRejectedWithoutRounding(): void
    {
        foreach ([2.4, 0.5, 0, -1, 10000000000, '2', null, INF, NAN] as $value) {
            try { Quantity::fromInput($value); self::fail('Invalid quantity accepted'); }
            catch (AppError $error) { self::assertSame('VALIDATION_ERROR', $error->errorCode); }
        }
    }
    public function testLegacyFractionsAreRejected(): void
    {
        $this->expectException(AppError::class);
        Quantity::fromStored('2.4');
    }
}
