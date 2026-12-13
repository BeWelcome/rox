<?php

namespace App\Tests\Entity;

use App\Entity\Language;
use PHPUnit\Framework\TestCase;

/**
 * Some language names are stored with HTML entities: the name is given decoded, Twig escapes it once.
 */
final class LanguageNameTest extends TestCase
{
    public function testTheNameIsDecoded(): void
    {
        self::assertSame('français', new Language()->setName('fran&ccedil;ais')->getName());
        self::assertSame('English', new Language()->setName('English')->getName());
    }
}
