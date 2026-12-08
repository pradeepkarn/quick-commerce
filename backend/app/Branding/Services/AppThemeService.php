<?php

namespace App\Branding\Services;

use App\Branding\DTOs\BrandingData;
use App\Branding\Models\AppTheme;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

class AppThemeService
{
    public const HEADER_STYLES = ['solid', 'gradient', 'pattern'];

    public const DEFAULT_PRIMARY = '#6C2BD9';

    public const DEFAULT_ACCENT = '#C6F432';

    public const DARK_INK = '#1A1523';

    public const WHITE = '#FFFFFF';

    /**
     * @return list<array{key: string, label: string, primary: string, accent: string, headerStyle: string}>
     */
    public function presets(): array
    {
        return [
            [
                'key' => 'waahshop_purple',
                'label' => 'WaahShop Purple',
                'primary' => '#6C2BD9',
                'accent' => '#C6F432',
                'headerStyle' => 'solid',
            ],
            [
                'key' => 'fresh_green',
                'label' => 'Fresh Green',
                'primary' => '#15803D',
                'accent' => '#BEF264',
                'headerStyle' => 'gradient',
            ],
            [
                'key' => 'festive',
                'label' => 'Festive',
                'primary' => '#C2410C',
                'accent' => '#FDE047',
                'headerStyle' => 'pattern',
            ],
        ];
    }

    public function activeTheme(): ?AppTheme
    {
        return AppTheme::query()
            ->where('is_active', true)
            ->whereNull('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    /** The scheduled theme whose dates include now, if any. */
    public function currentScheduledTheme(): ?AppTheme
    {
        $now = now();

        return AppTheme::query()
            ->whereNotNull('starts_at')
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->orderBy('starts_at')
            ->first();
    }

    /** The theme the app gets: a scheduled theme inside its dates, else the normal theme, else none. */
    public function servedTheme(): ?AppTheme
    {
        return $this->currentScheduledTheme() ?? $this->activeTheme();
    }

    /**
     * Scheduled themes, soonest first; ended ones last.
     *
     * @return Collection<int, AppTheme>
     */
    public function scheduledThemes(): Collection
    {
        return AppTheme::query()->whereNotNull('starts_at')
            ->orderByRaw('case when ends_at > ? then 0 else 1 end', [now()])
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Schedule a theme for a date range (UTC). Same checks as publishing; overlapping schedules are refused.
     *
     * @throws InvalidArgumentException
     */
    public function schedule(string $primaryHex, string $accentHex, string $headerStyle, \DateTimeInterface $startsAt, \DateTimeInterface $endsAt, ?int $adminId = null): AppTheme
    {
        [$primary, $accent] = $this->checkThemeInput($primaryHex, $accentHex, $headerStyle);

        if ($endsAt <= $startsAt) {
            throw new InvalidArgumentException('The end must be after the start.');
        }
        if ($endsAt <= now()) {
            throw new InvalidArgumentException('That date range is already over.');
        }

        $overlap = AppTheme::query()->whereNotNull('starts_at')
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->exists();
        if ($overlap) {
            throw new InvalidArgumentException('Another scheduled theme already covers some of these dates. Change the dates or delete the other schedule first.');
        }

        return AppTheme::query()->create([
            'primary_hex' => $primary,
            'accent_hex' => $accent,
            'header_style' => $headerStyle,
            'version' => (int) (AppTheme::query()->max('version') ?? 0) + 1,
            'is_active' => false,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'updated_by_admin_id' => $adminId,
        ]);
    }

    public function deleteSchedule(AppTheme $theme): void
    {
        if ($theme->isScheduled()) {
            $theme->delete();
        }
    }

    /**
     * @return array{
     *     version: int,
     *     colors: array{
     *         primary: array{'50': string, '100': string, '200': string, '300': string, '400': string, '500': string, '600': string, '700': string, '800': string, '900': string, DEFAULT: string},
     *         accent: array{'50': string, '100': string, '200': string, '300': string, '400': string, '500': string, '600': string, '700': string, '800': string, '900': string, DEFAULT: string}
     *     },
     *     headerStyle: string,
     *     logo: array{url: string|null, darkUrl: string|null}|null
     * }|null
     */
    public function forAppConfig(BrandingData $branding): ?array
    {
        $theme = $this->servedTheme();

        if (! $theme) {
            return null;
        }

        $lightLogo = $branding->logoUrl('customer', false, true);
        $darkLogo = $branding->logoUrl('customer', true, true);

        return [
            'version' => $theme->version,
            'colors' => [
                'primary' => $this->generateShades($theme->primary_hex),
                'accent' => $this->generateShades($theme->accent_hex),
            ],
            'headerStyle' => in_array($theme->header_style, self::HEADER_STYLES, true)
                ? $theme->header_style
                : 'solid',
            'logo' => ($lightLogo !== null || $darkLogo !== null)
                ? [
                    'url' => $lightLogo,
                    'darkUrl' => $darkLogo,
                ]
                : null,
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    public function publish(string $primaryHex, string $accentHex, string $headerStyle, ?int $adminId = null): AppTheme
    {
        [$primary, $accent] = $this->checkThemeInput($primaryHex, $accentHex, $headerStyle);

        $latestVersion = (int) (AppTheme::query()->max('version') ?? 0);

        AppTheme::query()->where('is_active', true)->whereNull('starts_at')->update(['is_active' => false]);

        return AppTheme::query()->create([
            'primary_hex' => $primary,
            'accent_hex' => $accent,
            'header_style' => $headerStyle,
            'version' => $latestVersion + 1,
            'is_active' => true,
            'updated_by_admin_id' => $adminId,
        ]);
    }

    public function resetToDefault(): void
    {
        AppTheme::query()->where('is_active', true)->whereNull('starts_at')->update(['is_active' => false]);
    }

    /**
     * @return array{0: string, 1: string} normalised primary and accent
     *
     * @throws InvalidArgumentException
     */
    private function checkThemeInput(string $primaryHex, string $accentHex, string $headerStyle): array
    {
        $primary = $this->normalizeHex($primaryHex);
        $accent = $this->normalizeHex($accentHex);

        if (! in_array($headerStyle, self::HEADER_STYLES, true)) {
            throw new InvalidArgumentException('Header style must be solid, gradient, or pattern.');
        }

        $contrast = $this->checkContrast($primary, $accent);
        if (! $contrast['passes']) {
            throw new InvalidArgumentException($contrast['message']);
        }

        return [$primary, $accent];
    }

    /**
     * @return array{
     *     passes: bool,
     *     message: string,
     *     whiteOnPrimary500: float,
     *     whiteOnPrimary600: float,
     *     inkOnAccent: float,
     *     accentOnPrimary: float,
     *     accentOnHeader: bool
     * }
     */
    public function checkContrast(string $primaryHex, string $accentHex): array
    {
        $primary = $this->normalizeHex($primaryHex);
        $accent = $this->normalizeHex($accentHex);
        $primaryShades = $this->generateShades($primary);

        $whiteOn500 = $this->contrastRatio(self::WHITE, $primaryShades['500']);
        $whiteOn600 = $this->contrastRatio(self::WHITE, $primaryShades['600']);
        $inkOnAccent = $this->contrastRatio(self::DARK_INK, $accent);
        // The app's header shows small accent text on the primary colour. When that is too faint the app uses white instead, so it doesn't block publishing.
        $accentOnPrimary = $this->contrastRatio($accent, $primaryShades['500']);

        $errors = [];

        if ($whiteOn500 < 4.5) {
            $errors[] = sprintf(
                'Primary colour (%s) has %.2f:1 contrast with white text (needs at least 4.5:1 for WCAG AA).',
                $primaryShades['500'],
                $whiteOn500
            );
        }

        if ($whiteOn600 < 4.5) {
            $errors[] = sprintf(
                'Primary-600 shade (%s) has %.2f:1 contrast with white text (needs at least 4.5:1 for WCAG AA).',
                $primaryShades['600'],
                $whiteOn600
            );
        }

        if ($inkOnAccent < 4.5) {
            $errors[] = sprintf(
                'Accent colour (%s) has %.2f:1 contrast with dark text (needs at least 4.5:1 for WCAG AA).',
                $accent,
                $inkOnAccent
            );
        }

        return [
            'passes' => $errors === [],
            'message' => $errors === []
                ? 'WCAG AA contrast passed.'
                : implode(' ', $errors),
            'whiteOnPrimary500' => round($whiteOn500, 2),
            'whiteOnPrimary600' => round($whiteOn600, 2),
            'inkOnAccent' => round($inkOnAccent, 2),
            'accentOnPrimary' => round($accentOnPrimary, 2),
            'accentOnHeader' => $accentOnPrimary >= 4.5,
        ];
    }

    /**
     * Generate Tailwind-style 50-900 shades plus DEFAULT from a base hex colour.
     *
     * @return array{
     *     '50': string,
     *     '100': string,
     *     '200': string,
     *     '300': string,
     *     '400': string,
     *     '500': string,
     *     '600': string,
     *     '700': string,
     *     '800': string,
     *     '900': string,
     *     DEFAULT: string
     * }
     */
    public function generateShades(string $baseHex): array
    {
        $base = $this->normalizeHex($baseHex);
        [$r, $g, $b] = $this->hexToRgb($base);

        $tint = fn (float $weight): string => $this->rgbToHex(
            (int) round($r + (255 - $r) * $weight),
            (int) round($g + (255 - $g) * $weight),
            (int) round($b + (255 - $b) * $weight),
        );

        $shade = fn (float $weight): string => $this->rgbToHex(
            (int) round($r * (1 - $weight)),
            (int) round($g * (1 - $weight)),
            (int) round($b * (1 - $weight)),
        );

        return [
            '50' => $tint(0.92),
            '100' => $tint(0.82),
            '200' => $tint(0.65),
            '300' => $tint(0.45),
            '400' => $tint(0.22),
            '500' => $base,
            '600' => $shade(0.14),
            '700' => $shade(0.28),
            '800' => $shade(0.44),
            '900' => $shade(0.60),
            'DEFAULT' => $base,
        ];
    }

    public function normalizeHex(string $hex): string
    {
        $trimmed = strtoupper(trim($hex));
        if (! str_starts_with($trimmed, '#')) {
            $trimmed = '#'.$trimmed;
        }

        if (preg_match('/^#[0-9A-F]{6}$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid hex colour '{$hex}'. Use #RRGGBB format.");
        }

        return $trimmed;
    }

    public function contrastRatio(string $hexA, string $hexB): float
    {
        $lumA = $this->relativeLuminance($hexA);
        $lumB = $this->relativeLuminance($hexB);

        $lighter = max($lumA, $lumB);
        $darker = min($lumA, $lumB);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    private function relativeLuminance(string $hex): float
    {
        [$r, $g, $b] = $this->hexToRgb($hex);

        $channels = array_map(static function (int $channel): float {
            $srgb = $channel / 255;

            return $srgb <= 0.03928
                ? $srgb / 12.92
                : (($srgb + 0.055) / 1.055) ** 2.4;
        }, [$r, $g, $b]);

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function hexToRgb(string $hex): array
    {
        $clean = ltrim($hex, '#');

        return [
            (int) hexdec(substr($clean, 0, 2)),
            (int) hexdec(substr($clean, 2, 2)),
            (int) hexdec(substr($clean, 4, 2)),
        ];
    }

    private function rgbToHex(int $r, int $g, int $b): string
    {
        return sprintf(
            '#%02X%02X%02X',
            max(0, min(255, $r)),
            max(0, min(255, $g)),
            max(0, min(255, $b))
        );
    }
}
