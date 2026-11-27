<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

/**
 * Texts of the library (designer interface, history, run view, messages the engine writes) in English, Ukrainian, Polish, German,
 * Lithuanian, Latvian, Estonian, Finnish and Crimean Tatar (Latin script).
 * Add a language or change any text:
 *
 *   $translator->extend('es', require 'my-flow-designer-es.php');   // same structure as resources/lang/en.php
 *   $translator->extend('en', ['designer' => ['types' => ['task' => 'To-do']]]);
 *
 * Keys are dotted paths: 'outcome.done', 'designer.types.task'. In schema texts use 'flow::outcome.done'.
 */
final class Translator
{
    /** @var array<string, array<string, mixed>> */
    private array $lines = [];

    public function __construct(private string $fallback = 'en', ?string $directory = null)
    {
        $directory ??= dirname(__DIR__, 2) . '/resources/lang';
        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $this->extend(basename($file, '.php'), (array) require $file);
        }
    }

    /** @param array<string, mixed> $lines */
    public function extend(string $locale, array $lines): void
    {
        $this->lines[$locale] = array_replace_recursive($this->lines[$locale] ?? [], $lines);
    }

    public function setFallback(string $locale): void
    {
        $this->fallback = $locale;
    }

    /** @return list<string> */
    public function locales(): array
    {
        return array_keys($this->lines);
    }

    public function has(string $key, ?string $locale = null): bool
    {
        return is_string($this->find($key, $locale ?? $this->fallback));
    }

    /** @param array<string, string|int|float> $replace :name placeholders */
    public function get(string $key, array $replace = [], ?string $locale = null): string
    {
        $locale ??= $this->fallback;
        $line = $this->find($key, $locale);
        if (!is_string($line)) {
            $line = $this->find($key, $this->fallback);
        }
        if (!is_string($line)) {
            return $key;
        }
        if ($replace !== []) {
            uksort($replace, static fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
            foreach ($replace as $name => $value) {
                $line = str_replace(':' . $name, (string) $value, $line);
            }
        }

        return $line;
    }

    /**
     * A whole section (e.g. 'designer') for a locale, with missing keys taken from the fallback language.
     *
     * @return array<string, mixed>
     */
    public function section(string $section, string $locale): array
    {
        $base = (array) ($this->lines[$this->fallback][$section] ?? []);
        $own = (array) ($this->lines[$locale][$section] ?? []);

        return array_replace_recursive($base, $own);
    }

    private function find(string $key, string $locale): mixed
    {
        $value = $this->lines[$locale] ?? null;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        return $value;
    }
}
