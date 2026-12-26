<?php

namespace App\Tests\Dto;

use App\Dto\ReplyRate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReplyRateTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, ?string}>
     */
    public static function rates(): iterable
    {
        yield 'too few requests' => [2, 2, null];
        yield 'all answered' => [3, 3, 'almost'];
        yield '90%' => [10, 9, 'almost'];
        yield '89%' => [100, 89, 'usually'];
        yield '80%' => [5, 4, 'usually'];
        yield '79%' => [100, 79, 'often'];
        yield '50%' => [4, 2, 'often'];
        yield '33%' => [3, 1, 'sometimes'];
        yield '20%' => [5, 1, 'sometimes'];
        yield '10%' => [10, 1, 'rarely'];
        yield 'none answered' => [4, 0, 'rarely'];
    }

    #[DataProvider('rates')]
    public function testShownLevel(int $received, int $answered, ?string $level): void
    {
        self::assertSame($level, new ReplyRate($received, $answered)->getShownLevel());
    }
}
