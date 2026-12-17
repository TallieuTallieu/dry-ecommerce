<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\I18n;

use dry\Dry;
use dry\http\Response;
use dry\i18n\FileTranslator;
use dry\i18n\Translator;
use ReflectionClass;

/**
 * The words the package shows, in the request's language: the project's
 * `app/i18n/<language>.inc.php`, then the package's own file (English for a
 * language it has none for), then dry's. See
 * docs/payment.md#translating-the-packages-words.
 */
final class Translations
{
    /**
     * One chain per project root and language: each file is read once.
     *
     * @var array<string, Translator>
     */
    private static array $chains = [];

    /**
     * Static only, like {@see \Tnt\Ecommerce\Money}.
     */
    private function __construct() {}

    /**
     * The chain for `Response::$language`, of dry's own translators. A file
     * that does not exist is left out of it.
     *
     * @return Translator
     */
    public static function forCurrentLanguage(): Translator
    {
        $language = Response::$language;
        // Unset outside a booted dry, as in a unit test: no project file then.
        $root = isset(Dry::$root) ? Dry::$root : null;

        return self::$chains[$root . '|' . $language] ??= self::chain([
            $root === null ? '' : $root . '/app/i18n/' . $language . '.inc.php',
            self::packageFile($language),
            dirname(
                (string) (new ReflectionClass(
                    FileTranslator::class
                ))->getFileName()
            ) .
            '/data/' .
            $language .
            '.inc.php',
        ]);
    }

    /**
     * The word for a key: the given translator's when it has the key, else
     * the chain's, else the plain code — never dry's `[missing]`. Values
     * fill a `%s` in it.
     *
     * @param string $key
     * @param string $code Shown when nobody has the key.
     * @param Translator|null $translator Asked before the chain.
     * @param string ...$values
     * @return string
     */
    public static function word(
        string $key,
        string $code,
        ?Translator $translator = null,
        string ...$values
    ): string {
        foreach ([$translator, self::forCurrentLanguage()] as $words) {
            if ($words !== null && $words->has($key)) {
                // Formatted here: dry's chain hands no values to a parent.
                return $values === []
                    ? $words->get($key)
                    : sprintf($words->get($key), ...$values);
            }
        }

        return $code;
    }

    /**
     * @param string $language
     * @return string
     */
    private static function packageFile(string $language): string
    {
        $file = __DIR__ . '/data/' . $language . '.inc.php';

        return is_file($file) ? $file : __DIR__ . '/data/en.inc.php';
    }

    /**
     * The files that exist as one translator, the first asked first.
     *
     * @param list<string> $files
     * @return Translator
     */
    private static function chain(array $files): Translator
    {
        $chain = null;

        foreach (array_reverse($files) as $file) {
            if (is_file($file)) {
                $chain = new FileTranslator($file, $chain);
            }
        }

        // The package's own file is always there.
        assert($chain !== null);

        return $chain;
    }
}
