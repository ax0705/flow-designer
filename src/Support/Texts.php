<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Config;

/**
 * Texts in schemas: a plain string, texts by locale (['en' => 'Review', 'uk' => 'Розглянути']) or a translation key —
 * 'flow::…' (library texts) or your own keys resolved by Config::$textResolver.
 *
 * Placeholders: {subject} — whom/what the process is about, {data.field} — data of the start event,
 * {vars.actor_name} — who acted last, {last.field} — data of the last system action / event.
 */
final class Texts
{
    public const PLACEHOLDER = '/\{([a-z_]+(?:\.[a-z0-9_]+)*)\}/i';

    public function __construct(private readonly Config $config, private readonly Translator $translator)
    {
    }

    /** Text in a language (falls back to the default languages). @param array<string, mixed> $context */
    public function of(mixed $value, array $context = [], ?string $locale = null): string
    {
        $locale ??= $this->config->locale;
        if (is_array($value)) {
            $fallback = $this->config->fallbackLocale();
            $text = $value[$locale] ?? $value[$this->config->locales[0]] ?? $value[$fallback] ?? null;
            if ($text === null) {
                $first = reset($value);
                $text = $first === false ? '' : $first;
            }
            $text = (string) $text;
        } elseif (is_string($value) && str_starts_with($value, 'flow::')) {
            $text = $this->translator->get(substr($value, 6), [], $locale);
        } elseif (is_string($value) && $this->config->textResolver !== null) {
            $text = ($this->config->textResolver)($value, $locale) ?? $value;
        } else {
            $text = is_scalar($value) ? (string) $value : '';
        }

        return $context === [] ? $text : self::fill($text, $context);
    }

    /**
     * The same text in every configured locale (notifications — each person gets their own language).
     *
     * @param array<string, mixed> $context
     * @return array<string, string>
     */
    public function all(mixed $value, array $context = []): array
    {
        $out = [];
        foreach ($this->config->locales as $locale) {
            $out[$locale] = $this->of($value, $context, $locale);
        }

        return $out;
    }

    /** Library text with :placeholders. @param array<string, string|int|float> $replace */
    public function trans(string $key, array $replace = [], ?string $locale = null): string
    {
        return $this->translator->get($key, $replace, $locale ?? $this->config->locale);
    }

    public function translator(): Translator
    {
        return $this->translator;
    }

    /** Replace {placeholders}; unknown ones stay as they are. @param array<string, mixed> $context */
    public static function fill(string $text, array $context): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, static function (array $m) use ($context): string {
            $value = self::path($context, $m[1]);

            return is_scalar($value) ? (string) $value : $m[0];
        }, $text);
    }

    /** Value at a dotted path ("data.status") or null. @param array<string, mixed> $context */
    public static function path(array $context, string $path): mixed
    {
        $value = $context;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        return $value;
    }
}
