<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Ja/Nein-Schalter aus der Umgebung (#216): nur ein klares Ja schaltet ein. */
class SwitchesTest extends TestCase
{
    #[DataProvider('values')]
    public function test_only_a_clear_yes_switches_on(string $value, bool $expected): void
    {
        $before = $_SERVER['IDENT_TRANSITIONS_ENABLED'] ?? null;
        $_SERVER['IDENT_TRANSITIONS_ENABLED'] = $value;
        try {
            $this->assertSame($expected, (require config_path('ident.php'))['transitions']['enabled']);
        } finally {
            if ($before === null) {
                unset($_SERVER['IDENT_TRANSITIONS_ENABLED']);
            } else {
                $_SERVER['IDENT_TRANSITIONS_ENABLED'] = $before;
            }
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function values(): array
    {
        return ['true' => ['true', true], '1' => ['1', true], 'on' => ['on', true], 'yes' => ['yes', true],
            'false' => ['false', false], '0' => ['0', false], 'off' => ['off', false], 'no' => ['no', false], 'leer' => ['', false], 'unbekannt' => ['vielleicht', false]];
    }
}
