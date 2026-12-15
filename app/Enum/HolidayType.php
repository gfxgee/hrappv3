<?php

namespace App\Enum;

/**
 * Philippine holiday classes, which payroll pays differently: a regular
 * holiday at 200% and a special non-working day at 130%.
 */
enum HolidayType: string
{
    case REGULAR = 'regular';
    case SPECIAL = 'special';

    public function label(): string
    {
        return match ($this) {
            self::REGULAR => 'Regular holiday',
            self::SPECIAL => 'Special non-working day',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])
            ->all();
    }
}
