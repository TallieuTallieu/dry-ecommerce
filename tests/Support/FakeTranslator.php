<?php

declare(strict_types=1);

namespace Tests\Support;

use dry\i18n\Translator;

/**
 * A translator holding a fixed set of keys, and nothing else.
 */
final class FakeTranslator implements Translator
{
    /**
     * @param array<string, string> $translations
     */
    public function __construct(private readonly array $translations) {}

    /**
     * @param string $key
     * @return bool
     */
    public function has($key)
    {
        return isset($this->translations[$key]);
    }

    /**
     * @param string $key
     * @return string
     */
    public function get($key)
    {
        return $this->translations[$key] ?? $key;
    }
}
