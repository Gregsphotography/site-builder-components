<?php

declare(strict_types=1);

namespace SiteBuilder\Components\Design;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Content\JsonObject;
use SiteBuilder\Core\Content\Node;
use SiteBuilder\Core\Contracts\AppearanceStyle;
use SiteBuilder\Core\Design\ThemeIdentity;

/** Site-wide values are typed; editors cannot supply CSS, font URLs or selectors. */
final class StandardAppearanceStyle implements AppearanceStyle
{
    private const FONTS = [
        'system' => 'system-ui, -apple-system, BlinkMacSystemFont, sans-serif',
        'serif' => 'Georgia, Times New Roman, serif',
        'humanist' => 'Trebuchet MS, Verdana, sans-serif',
        'mono' => 'ui-monospace, SFMono-Regular, monospace',
    ];

    private const NUMBERS = [
        'body_size' => [14, 22], 'heading_scale' => [80, 140], 'line_height' => [120, 200],
        'content_width' => [640, 1600], 'section_space' => [16, 128], 'radius' => [0, 48],
        'border_width' => [0, 4], 'button_space' => [8, 32],
    ];

    public function __construct(private StandardDesignTheme $theme) {}

    public function id(): string
    {
        return 'standard.base';
    }

    public function presets(): array
    {
        return $this->theme->presets();
    }

    public function fontOptions(): array
    {
        return array_map(fn (array $font): string => $font['label'], $this->fonts());
    }

    public function theme(string $preset): ThemeIdentity
    {
        if (! array_key_exists($preset, $this->presets())) {
            throw ValidationException::withMessages(['preset' => 'Choose an available site style.']);
        }

        return new ThemeIdentity($this->id(), $this->theme->version(), $preset);
    }

    public function layout(?string $existingLayout): ?string
    {
        $layout = $existingLayout ?? config('site-builder.layout');

        return in_array($layout, ['components.default', 'components.minimal', 'components.business', 'components.editorial', 'site-builder-components::layouts.site', 'site-builder-components::layouts.minimal', 'site-builder-components::layouts.business', 'site-builder-components::layouts.editorial'], true)
            ? 'components.default' : null;
    }

    public function settings(string $preset, array $settings): array
    {
        $this->theme($preset);
        $colors = ['text', 'surface', 'accent', 'accent_text'];
        $fonts = ['font_body', 'font_heading'];
        if (array_diff(array_keys($settings), [...$colors, ...$fonts, ...array_keys(self::NUMBERS)]) !== []) {
            throw ValidationException::withMessages(['settings' => 'Choose only supported appearance settings.']);
        }
        $normalized = [];
        foreach ($settings as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (in_array($key, $colors, true)) {
                if (! is_string($value) || ! preg_match('/^#[0-9a-fA-F]{6}$/D', $value)) {
                    throw ValidationException::withMessages(['settings.'.$key => 'Enter a six-digit colour such as #174e65.']);
                }
                $normalized[$key] = strtolower($value);
            } elseif (in_array($key, $fonts, true)) {
                if (! is_string($value) || ! array_key_exists($value, $this->fonts())) {
                    throw ValidationException::withMessages(['settings.'.$key => 'Choose an available font family.']);
                }
                $normalized[$key] = $value;
            } else {
                [$min, $max] = self::NUMBERS[$key];
                $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
                if ($integer === false) {
                    throw ValidationException::withMessages(['settings.'.$key => 'Choose a whole number between '.$min.' and '.$max.'.']);
                }
                $normalized[$key] = $integer;
            }
        }
        $palette = $this->theme->palette($preset);
        $text = $normalized['text'] ?? $palette['text'];
        $surface = $normalized['surface'] ?? $palette['surface'];
        $accent = $normalized['accent'] ?? $palette['accent'];
        $accentText = $normalized['accent_text'] ?? $palette['accent-text'];
        if ($this->contrast($text, $surface) < 4.5 || $this->contrast($accent, $surface) < 4.5 || $this->contrast($accentText, $accent) < 4.5) {
            throw ValidationException::withMessages(['settings' => 'Choose colours with enough contrast for body text, links and buttons.']);
        }

        return $normalized;
    }

    public function declarations(string $preset, array $settings): string
    {
        $settings = $this->settings($preset, $settings);
        $map = ['text' => '--sb-text', 'surface' => '--sb-surface', 'accent' => '--sb-accent', 'accent_text' => '--sb-accent-text'];
        $declarations = [];
        foreach ($map as $key => $property) {
            if (isset($settings[$key])) {
                $declarations[] = $property.':'.$settings[$key];
            }
        }
        if (isset($settings['text']) || isset($settings['surface'])) {
            $palette = $this->theme->palette($preset);
            $declarations[] = '--sb-muted:'.($settings['text'] ?? $palette['text']);
            $declarations[] = '--sb-subtle:'.($settings['surface'] ?? $palette['surface']);
            $declarations[] = '--sb-focus:'.($settings['accent'] ?? $palette['accent']);
        }
        foreach (['font_body' => '--sb-font-body', 'font_heading' => '--sb-font-heading'] as $key => $property) {
            if (isset($settings[$key])) {
                $declarations[] = $property.':'.$this->fonts()[$settings[$key]]['stack'];
            }
        }
        $numeric = ['body_size' => ['--sb-body-size', 'px'], 'content_width' => ['--sb-width', 'px'], 'section_space' => ['--sb-section-space', 'px'], 'radius' => ['--sb-radius', 'px'], 'border_width' => ['--sb-border-width', 'px'], 'button_space' => ['--sb-button-space', 'px']];
        foreach ($numeric as $key => [$property, $unit]) {
            if (isset($settings[$key])) {
                $declarations[] = $property.':'.$settings[$key].$unit;
            }
        }
        foreach (['heading_scale' => '--sb-heading-scale', 'line_height' => '--sb-body-leading'] as $key => $property) {
            if (isset($settings[$key])) {
                $declarations[] = $property.':'.number_format($settings[$key] / 100, 2, '.', '');
            }
        }

        return implode(';', $declarations);
    }

    public function starter(string $kind, string $locale): Document
    {
        if (! in_array($kind, ['header', 'footer'], true)) {
            throw ValidationException::withMessages(['kind' => 'Choose a header or footer.']);
        }
        $siteName = config('app.name');
        $siteName = is_string($siteName) && trim($siteName) !== '' ? $siteName : 'Website';
        $brand = new Node((string) Str::uuid(), 'standard.brand', props: new JsonObject(['variant' => 'both', 'width' => null, 'height' => null]), translations: new JsonObject([$locale => (object) ['name' => $siteName, 'logo' => null, 'alt' => '', 'url' => '/', 'page' => null]]));
        $navigation = new Node((string) Str::uuid(), 'standard.navigation', props: new JsonObject(['orientation' => $kind === 'header' ? 'horizontal' : 'stacked']), translations: new JsonObject([$locale => (object) ['label' => $kind === 'header' ? 'Main navigation' : 'Footer navigation', 'items' => []]]));

        return new Document([new Node((string) Str::uuid(), 'standard.container', children: [$brand, $navigation])]);
    }

    private function fonts(): array
    {
        $labels = ['system' => 'System sans', 'serif' => 'Serif', 'humanist' => 'Humanist sans', 'mono' => 'Monospace'];
        $fonts = [];
        foreach (self::FONTS as $id => $stack) {
            $fonts[$id] = ['label' => $labels[$id], 'stack' => $stack];
        }
        $configured = config('site-builder-components.appearance.fonts', []);
        if (! is_array($configured) || count($configured) > 100) {
            throw new \InvalidArgumentException('Appearance fonts require a bounded trusted configuration.');
        }
        foreach ($configured as $id => $font) {
            if (! is_string($id) || ! preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $id) || isset($fonts[$id]) || ! is_array($font)
                || ! is_string($font['label'] ?? null) || trim($font['label']) === '' || mb_strlen($font['label']) > 100
                || ! is_string($font['stack'] ?? null) || ! preg_match('/^[a-zA-Z0-9 _\-,\x22\x27]{1,200}$/D', $font['stack'])) {
                throw new \InvalidArgumentException('A trusted font needs a unique ID, label and safe local font-family stack.');
            }
            $fonts[$id] = ['label' => $font['label'], 'stack' => $font['stack']];
        }

        return $fonts;
    }

    private function contrast(string $a, string $b): float
    {
        $luminance = static function (string $color): float {
            $channels = [];
            foreach ([1, 3, 5] as $index) {
                $channel = hexdec(substr($color, $index, 2)) / 255;
                $channels[] = $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            }

            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $values = [$luminance($a), $luminance($b)];

        return (max($values) + 0.05) / (min($values) + 0.05);
    }
}
