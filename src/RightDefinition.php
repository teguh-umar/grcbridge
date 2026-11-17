<?php
// src/RightDefinition.php
namespace GlpiPlugin\Grcbridge;

final class RightDefinition
{
    public const CONFIG = 'plugin_grcbridge_config';

    /** right name => allowed mask. READ shows the settings section, UPDATE saves and runs. */
    public const ALL = [
        self::CONFIG => READ | UPDATE,
    ];

    /** @return array<string> */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    /**
     * Column labels for Profile::displayRightsChoiceMatrix().
     *
     * @return array<int, string>
     */
    public static function rightsMatrix(string $name): array
    {
        return match ($name) {
            self::CONFIG => [
                READ   => __('Read'),
                UPDATE => __('Update'),
            ],
            default => [],
        };
    }
}
