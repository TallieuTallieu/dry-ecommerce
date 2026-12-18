<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use InvalidArgumentException;

/**
 * `ecommerce.models` names something the package cannot build in place of
 * its own model. Thrown while the service provider registers, before any
 * model is changed. See docs/orders.md#a-projects-own-models.
 */
final class UnsupportedModel extends InvalidArgumentException
{
    /**
     * @param string $key The `ecommerce.models` key refused, or '' for the
     *                    setting as a whole.
     * @param string $message
     */
    private function __construct(private readonly string $key, string $message)
    {
        parent::__construct($message);
    }

    /**
     * The setting is not a map of keys to class names.
     *
     * @param mixed $models What the setting holds.
     * @return self
     */
    public static function notAMap(mixed $models): self
    {
        return new self(
            '',
            sprintf(
                'ecommerce.models has to be an array of model keys to class ' .
                    'names, not %s.',
                get_debug_type($models)
            )
        );
    }

    /**
     * A key the package has no model for.
     *
     * @param int|string $key
     * @param list<string> $known
     * @return self
     */
    public static function unknownKey(int|string $key, array $known): self
    {
        return new self(
            (string) $key,
            sprintf(
                'ecommerce.models has no model called "%s". The keys are: %s.',
                $key,
                implode(', ', $known)
            )
        );
    }

    /**
     * A value that is not a class name.
     *
     * @param string $key
     * @param mixed $value
     * @return self
     */
    public static function notAClassName(string $key, mixed $value): self
    {
        return new self(
            $key,
            sprintf(
                'ecommerce.models.%s has to be a class name, not %s.',
                $key,
                $value === '' ? 'an empty string' : get_debug_type($value)
            )
        );
    }

    /**
     * A class name no class answers to.
     *
     * @param string $key
     * @param string $class
     * @return self
     */
    public static function missing(string $key, string $class): self
    {
        return new self(
            $key,
            sprintf(
                'ecommerce.models.%s names %s, and there is no such class.',
                $key,
                $class
            )
        );
    }

    /**
     * A class that does not extend the package's model.
     *
     * @param string $key
     * @param string $class
     * @param string $model The package's model.
     * @return self
     */
    public static function notAModelOf(
        string $key,
        string $class,
        string $model
    ): self {
        return new self(
            $key,
            sprintf(
                'ecommerce.models.%s names %s, which does not extend %s.',
                $key,
                $class,
                $model
            )
        );
    }

    /**
     * A class the package cannot build: abstract, say.
     *
     * @param string $key
     * @param string $class
     * @return self
     */
    public static function notInstantiable(string $key, string $class): self
    {
        return new self(
            $key,
            sprintf(
                'ecommerce.models.%s names %s, which cannot be built: it is ' .
                    'abstract or its constructor is not public.',
                $key,
                $class
            )
        );
    }

    /**
     * A class that reads another table than the package's model.
     *
     * @param string $key
     * @param string $class
     * @param string $model The package's model.
     * @param string $constant TABLE, CONNECTION or DATABASE.
     * @return self
     */
    public static function otherTable(
        string $key,
        string $class,
        string $model,
        string $constant
    ): self {
        return new self(
            $key,
            sprintf(
                'ecommerce.models.%s names %s, whose %s is not that of %s. ' .
                    'The package reads its own tables by name, so the ' .
                    'class has to keep them.',
                $key,
                $class,
                $constant,
                $model
            )
        );
    }

    /**
     * The `ecommerce.models` key refused, or '' when the setting as a whole
     * was.
     */
    public function getKey(): string
    {
        return $this->key;
    }
}
