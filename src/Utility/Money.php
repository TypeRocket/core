<?php
namespace TypeRocket\Utility;

class Money
{
    private const CURRENCIES = [
        'USD' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'CAD' => 2,
        'AUD' => 2,
        'JPY' => 0,
        'CHF' => 2,
    ];

    public static function make(): self
    {
        /** Filters the Money subclass used to normalize and format amounts. */
        $class = apply_filters('typerocket_money_class', static::class);

        return is_string($class) && is_a($class, self::class, true) ? new $class() : new static();
    }

    /**
     * Get the accepted currency codes and their decimal places.
     *
     * @return array<string, int>
     */
    public function currencies(): array
    {
        /** Filters the supported ISO currency codes and minor-unit precision. */
        $currencies = apply_filters('typerocket_money_currencies', self::CURRENCIES);

        return array_filter(
            is_array($currencies) ? $currencies : self::CURRENCIES,
            static fn($places, $code) => is_string($code) && preg_match('/\A[A-Z]{3}\z/', $code)
                && is_int($places) && $places >= 0 && $places <= 20,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Normalize a plain decimal amount to the currency's precision using strings.
     */
    public function normalize(mixed $amount, string $currency = 'USD'): ?string
    {
        $places = $this->currencies()[strtoupper($currency)] ?? null;
        if($places === null || (!is_string($amount) && !is_int($amount))) {
            return null;
        }

        if(!preg_match('/\A([+-]?)([0-9]*)(?:\.([0-9]+))?\z/', trim((string) $amount), $parts)) {
            return null;
        }

        $fraction = $parts[3] ?? '';
        if(($parts[2] === '' && $fraction === '') || strlen($fraction) > $places) {
            return null;
        }

        $whole = ltrim($parts[2], '0') ?: '0';
        $sign = $parts[1] === '-' && ($whole !== '0' || ltrim($fraction, '0') !== '') ? '-' : '';

        return $sign . $whole . ($places ? '.' . str_pad($fraction, $places, '0') : '');
    }

    /**
     * Format an exact decimal string with readable grouping and a currency symbol or code.
     */
    public function format(mixed $amount, string $currency = 'USD'): ?string
    {
        $currency = strtoupper($currency);
        $amount = $this->normalize($amount, $currency);
        if($amount === null) {
            return null;
        }

        $sign = str_starts_with($amount, '-') ? '-' : '';
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-'), 2), 2, '');
        $whole = strrev(implode(',', str_split(strrev($whole), 3)));
        $symbol = match ($currency) {
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'CAD' => 'CA$',
            'AUD' => 'A$',
            'JPY' => '¥',
            default => $currency . ' ',
        };

        return $sign . $symbol . $whole . ($fraction !== '' ? '.' . $fraction : '');
    }
}
