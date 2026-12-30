<?php
namespace APDA\Calculator;

if (!defined('ABSPATH')) {
    exit;
}

// APDA bylaws §5.12 A, B, E. Keep the same ordinary varsity scale as
// black-rod/rust/src/points.rs. This is a projection, not an eligibility check.
function point_scale(): array {
    $bands = [];
    for ($minimum = 0; $minimum <= 80; $minimum += 8) {
        $step = intdiv($minimum - 16, 8);
        $teams = match ($minimum) {
            0 => [0, 0, 0, 0, 0],
            8 => [8, 4, 0, 0, 0],
            default => [12 + $step, 8 + $step, 3 + 0.75 * $step, 0.5 * $step, max(0, 0.75 * ($step - 6))],
        };
        $speakers = [];
        for ($i = 0; $i < 8; ++$i) {
            $speakers[] = max(0, $teams[0] - 2.5 * $i);
        }
        $bands[] = ['minimum' => $minimum, 'team' => $teams, 'speaker' => $speakers];
    }
    return $bands;
}

function field_size($value): ?int {
    if (!is_string($value) || !preg_match('/^[0-9]{1,4}$/D', $value) || (int) $value === 0) {
        return null;
    }
    return (int) $value;
}

function band_for(array $bands, int $size, bool $four_schools): array {
    $selected = $bands[0];
    foreach ($bands as $band) {
        if ($band['minimum'] > $size || ($four_schools && $band['minimum'] > 8)) {
            break;
        }
        $selected = $band;
    }
    return $selected;
}
