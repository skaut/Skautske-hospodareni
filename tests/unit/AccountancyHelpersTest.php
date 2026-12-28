<?php

declare(strict_types=1);

namespace App\Model\Cashbook;

use App\Helpers\AccountancyHelpers;
use App\Model\Utils\MoneyFactory;
use Cake\Chronos\ChronosDate;
use Codeception\Test\Unit;
use InvalidArgumentException;
use Money\Money;

class AccountancyHelpersTest extends Unit
{
    public function testDateRangeOnlyOneArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AccountancyHelpers::dateRange([new ChronosDate('2019-08-01')]);
    }

    public function testDateRangeToMuchArguments(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AccountancyHelpers::dateRange([
            new ChronosDate('2019-08-01'),
            new ChronosDate('2019-08-02'),
            new ChronosDate('2019-08-03'),
        ]);
    }

    /** @return mixed[] */
    public function getDateRanges(): array
    {
        return [
            [new ChronosDate('2019-08-01'), '1. 8. 2019'],
            [new ChronosDate('2019-08-02'), '1. - 2. 8. 2019'],
            [new ChronosDate('2019-09-01'), '1. 8. - 1. 9. 2019'],
            [new ChronosDate('2020-01-01'), '1. 8. 2019 - 1. 1. 2020'],
        ];
    }

    /** @dataProvider getDateRanges */
    public function testDateRange(ChronosDate $end, string $expectedResult): void
    {
        $res = AccountancyHelpers::dateRange([
            new ChronosDate('2019-08-01'),
            $end,
        ]);
        $this->assertSame($expectedResult, $res);
    }

    /** @return mixed[] */
    public function getPrices(): array
    {
        return [
            [1.12, '1,12'],
            [2.451, '2,45'],
            [3.459, '3,46'],
            ['4', '4,00'],
            ['5a', '5,00'],
            ['a6', '0,00'],
            [MoneyFactory::fromFloat(7.65), '7,65'],
            [null, ' '],
        ];
    }

    /** @dataProvider getPrices */
    public function testPrice(float|string|Money|null $price, string $expected): void
    {
        $this->assertSame($expected, AccountancyHelpers::price($price));
    }

    /** @return mixed[] */
    public function getNumbers(): array
    {
        // Pozor: num() odděluje tisíce obyčejnou mezerou, price() nedělitelnou.
        return [
            [1, '1'],
            ['2.2', '2,20'],
            ['33345', '33 345'],
            [4.5, '4,50'],
            ['5,5', '5'],
        ];
    }

    /** @dataProvider getNumbers */
    public function testNum(int|float|string $number, string $expected): void
    {
        $this->assertSame($expected, AccountancyHelpers::num($number));
    }

    /** @return mixed[] */
    public function getDecimals(): array
    {
        return [
            [12.5, '12,5'],
            [120.0, '120'],
            [0.01, '0,01'],
            [1234.5, '1 234,5'],
            [10.0, '10'],
        ];
    }

    /** @dataProvider getDecimals */
    public function testDecimal(float $number, string $expected): void
    {
        $this->assertSame($expected, AccountancyHelpers::decimal($number));
    }

    public function testPostCode(): void
    {
        $this->assertSame('110 00', AccountancyHelpers::postCode('A1 10FJV0 0'));
        $this->assertSame('moje psc', AccountancyHelpers::postCode('moje psc'));
    }

    public function testOpenGroupStateUsesContrastingBadge(): void
    {
        $this->assertSame(
            '<span class=\'badge text-bg-success\'>Otevřená</span>',
            AccountancyHelpers::groupState('open'),
        );
    }

    public function testPriceToString(): void
    {
        $this->assertSame('Jedna', AccountancyHelpers::priceToString(1.0));
        $this->assertSame('Dvacetsedm', AccountancyHelpers::priceToString(27.0));
        $this->assertSame('Třicetpět', AccountancyHelpers::priceToString(35.2));
        $this->assertSame('Jednostotisícdevětsetpadesátosm', AccountancyHelpers::priceToString(100958.0));
        $this->assertSame('PŘÍLIŠ VYSOKÉ ČÍSLO', AccountancyHelpers::priceToString(8777666.0));
    }

    public function testPriceFormatsMoneyWithoutFloatArtifacts(): void
    {
        $this->assertSame('-0,19', AccountancyHelpers::price(Money::CZK(-19)));
        $this->assertSame('1', AccountancyHelpers::price(Money::CZK(50), false));
        $this->assertSame('0', AccountancyHelpers::price(Money::CZK(-49), false));
    }

    public function testNumAcceptsMoneyAndShowsDecimalsOnlyWhenNeeded(): void
    {
        $this->assertSame('1 500', AccountancyHelpers::num(Money::CZK(150000)));
        $this->assertSame('1 500,50', AccountancyHelpers::num(Money::CZK(150050)));
        $this->assertSame('-1 500', AccountancyHelpers::num(Money::CZK(-150000)));
        $this->assertSame('-0,19', AccountancyHelpers::num(Money::CZK(-19)));
        $this->assertSame('0', AccountancyHelpers::num(MoneyFactory::zero()));
    }

    public function testPriceToStringAcceptsMoney(): void
    {
        $this->assertSame('Dvacetsedm', AccountancyHelpers::priceToString(Money::CZK(2700)));
        $this->assertSame('Třicetpět', AccountancyHelpers::priceToString(Money::CZK(3520)));
    }
}
