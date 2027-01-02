<?php

declare(strict_types=1);

namespace App\Model\Payment;

use Nette\Utils\Strings;

final class VariableSymbol
{
    private const PATTERN = '^(?!0)[0-9]{1,10}$';

    /** @throws InvalidVariableSymbol */
    public function __construct(private readonly string $value)
    {
        if (! Strings::match($value, '/'.self::PATTERN.'/')) {
            throw new InvalidVariableSymbol($value);
        }
    }

    /** @throws InvalidVariableSymbol */
    public function increment(int $by = 1): self
    {
        return new VariableSymbol(
            (string) ($this->toInt() + $by),
        );
    }

    public static function areEqual(?VariableSymbol $first, ?VariableSymbol $second): bool
    {
        $firstInt = $first?->toInt();
        $secondInt = $second?->toInt();

        return $firstInt === $secondInt;
    }

    public function toInt(): int
    {
        return (int) $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
