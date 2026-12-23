<?php

namespace App\Tests\Unit;

use App\Service\ProductColors;
use PHPUnit\Framework\TestCase;

// Filtre par couleur : nom d'un pixel, et choix des couleurs dominantes (fond neutre ignoré, noir et blanc plus exigeants)
final class ProductColorsTest extends TestCase
{
    public function testPixelNames(): void
    {
        self::assertSame('rouge', ProductColors::name(200, 30, 30));
        self::assertSame('rose', ProductColors::name(240, 150, 170));
        self::assertSame('bleu', ProductColors::name(30, 120, 200));
        self::assertSame('turquoise', ProductColors::name(40, 170, 160));
        self::assertSame('jaune', ProductColors::name(230, 200, 40));
        self::assertSame('noir', ProductColors::name(20, 20, 20));
        self::assertSame('blanc', ProductColors::name(250, 250, 248));
        self::assertNull(ProductColors::name(210, 190, 160), 'sable / beige : fond');
    }

    public function testDominantColors(): void
    {
        $counts = ['bleu' => 900, 'vert' => 300, 'jaune' => 100, 'noir' => 500, 'blanc' => 0, 'rouge' => 0];
        self::assertSame(['bleu', 'vert'], ProductColors::pick($counts, 2304), 'jaune sous 7 %, noir sous 35 %');
        self::assertSame(['noir', 'bleu'], ProductColors::pick(['noir' => 1200, 'bleu' => 400], 2304));
    }
}
