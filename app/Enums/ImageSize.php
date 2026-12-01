<?php

namespace App\Enums;

enum ImageSize: string
{
    case Square = '1024x1024';
    case Landscape = '1536x1024';
    case Portrait = '1024x1536';

    public const DEFAULT = self::Square;

    public function label(): string
    {
        return match ($this) {
            self::Square => 'Square (1024×1024)',
            self::Landscape => 'Landscape (1536×1024)',
            self::Portrait => 'Portrait (1024×1536)',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case) => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
