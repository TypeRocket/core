<?php
declare(strict_types=1);

namespace Utility;

use PHPUnit\Framework\TestCase;
use TypeRocket\Utility\Money;

class MoneyTest extends TestCase
{
    public function testNormalizationAndFormattingPreserveExactAmounts(): void
    {
        $money = Money::make();

        $this->assertSame('12.30', $money->normalize('  +0012.3  '));
        $this->assertSame('-0.01', $money->normalize('-.01', 'eur'));
        $this->assertSame('0.00', $money->normalize('-0.0'));
        $this->assertSame('12', $money->normalize(12, 'JPY'));
        $this->assertSame('9007199254740993.09', $money->normalize('9007199254740993.09'));
        $this->assertSame('$9,007,199,254,740,993.09', $money->format('9007199254740993.09'));
        $this->assertSame('-€1,234.50', $money->format('-1234.5', 'EUR'));
        $this->assertSame('¥1,234', $money->format('1234', 'JPY'));
    }

    public function testNormalizationRejectsUnsupportedAmounts(): void
    {
        $money = Money::make();

        foreach(['', '.', '-', '1e3', '1,234.50', '1.001', 1.25, true, []] as $amount) {
            $this->assertNull($money->normalize($amount));
        }

        $this->assertNull($money->normalize('1.1', 'JPY'));
        $this->assertNull($money->format('1', 'XXX'));
    }

    public function testWordPressFiltersCanReplaceTheClassAndAddACurrency(): void
    {
        $replacement = get_class(new class extends Money {});
        $classFilter = static fn() => $replacement;
        $currencyFilter = static fn(array $currencies) => $currencies + ['KWD' => 3];
        add_filter('typerocket_money_class', $classFilter);
        add_filter('typerocket_money_currencies', $currencyFilter);

        try {
            $money = Money::make();

            $this->assertInstanceOf($replacement, $money);
            $this->assertSame('42.010', $money->normalize('42.01', 'KWD'));
            $this->assertSame('KWD 42.010', $money->format('42.01', 'KWD'));
        } finally {
            remove_filter('typerocket_money_class', $classFilter);
            remove_filter('typerocket_money_currencies', $currencyFilter);
        }
    }
}
