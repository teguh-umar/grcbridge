<?php
// src/RightDefinition.php
namespace GlpiPlugin\Grcbridge;

final class RightDefinition
{
    public const CONFIG = 'plugin_grcbridge_config';

    /** @return array<string> */
    public static function names(): array
    {
        return [self::CONFIG];
    }
}
