<?php
declare(strict_types=1);

/** Pure colour selection rules for a proposed tenant brand. */
final class BrandPalette
{
    /** @return array{primary:string,secondary:string,tint:string,ink:string,notes:array<int,string>} */
    public static function build(array $candidates): array
    {
        $valid = [];
        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) continue;
            $hex = TenantBrand::hex($candidate);
            if ($hex !== '' && !in_array($hex, $valid, true)) $valid[] = $hex;
        }
        $out = ['primary' => '', 'secondary' => '', 'tint' => '', 'ink' => '#111111', 'notes' => []];
        if (!$valid) return $out;

        $preferred = array_values(array_filter($valid, function (string $hex): bool {
            return !self::nearWhite($hex) && !self::nearGrey($hex);
        }));
        if ($preferred) $valid = $preferred;

        $primaryIndex = null;
        foreach ($valid as $index => $hex) {
            if (!self::pale($hex)) { $primaryIndex = $index; break; }
        }
        if ($primaryIndex === null) return $out;

        $original = $valid[$primaryIndex];
        // Neutral fallbacks still become UI colours, so they need the same WCAG
        // readability normalisation as chromatic brand candidates.
        $primary = TenantBrand::readable($original);
        $out['primary'] = $primary;
        $out['tint'] = TenantBrand::mix($primary, '#FFFFFF', 0.90);
        if ($primary !== $original) $out['notes'][] = 'darkened for readability';

        $close = false;
        foreach ($valid as $index => $hex) {
            if ($index === $primaryIndex || self::pale($hex)) continue;
            if (TenantBrand::contrast($primary, $hex) >= 1.5 && self::hueDistance($primary, $hex) >= 20.0) {
                $out['secondary'] = $hex;
                break;
            }
            $close = true;
        }
        if ($out['secondary'] === '' && $close) $out['notes'][] = 'secondary colours were too close';
        return $out;
    }

    public static function greyscaleSafe(string $primary): bool
    {
        $hex = TenantBrand::hex($primary);
        return $hex !== '' && (1.0 - TenantBrand::luminance($hex)) >= 0.25;
    }

    private static function nearWhite(string $hex): bool
    {
        return TenantBrand::luminance($hex) > 0.92;
    }

    private static function nearGrey(string $hex): bool
    {
        $rgb = self::rgb($hex);
        return max($rgb) - min($rgb) < 12;
    }

    private static function pale(string $hex): bool
    {
        return TenantBrand::luminance($hex) > 0.72;
    }

    private static function hueDistance(string $a, string $b): float
    {
        $d = abs(self::hue($a) - self::hue($b));
        return min($d, 360.0 - $d);
    }

    private static function hue(string $hex): float
    {
        $rgb = self::rgb($hex);
        $r = $rgb[0] / 255; $g = $rgb[1] / 255; $b = $rgb[2] / 255;
        $max = max($r, $g, $b); $min = min($r, $g, $b); $delta = $max - $min;
        if ($delta == 0.0) return 0.0;
        if ($max === $r) $h = fmod(($g - $b) / $delta, 6.0);
        elseif ($max === $g) $h = (($b - $r) / $delta) + 2.0;
        else $h = (($r - $g) / $delta) + 4.0;
        $h *= 60.0;
        return $h < 0 ? $h + 360.0 : $h;
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');
        return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
    }
}
