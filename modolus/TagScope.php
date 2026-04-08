<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Immutable key-value scope passed through the template rendering tree.
 *
 * Each tag handler receives the current scope and may create a child scope
 * (via with()) when rendering its children. Parent scope is never mutated.
 * This enforces the stateless module guarantee at the rendering layer.
 *
 * Supports dot-notation traversal: get('post.title') walks ['post']['title'].
 */
final class TagScope
{
    private array $data;

    public function __construct(array $data = [])
    {
        $this->data = $data;
    }

    /**
     * Get a value by key. Supports dot-notation: 'post.title'.
     * Returns $default if the key path doesn't exist.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $parts = explode('.', $key);
        $val   = $this->data;

        foreach ($parts as $part) {
            if (!is_array($val) || !array_key_exists($part, $val)) {
                return $default;
            }
            $val = $val[$part];
        }

        return $val;
    }

    /**
     * Returns a new TagScope with additional keys merged on top.
     * Existing keys are preserved unless overridden.
     */
    public function with(array $extra): self
    {
        return new self(array_merge($this->data, $extra));
    }

    /** Returns the full data array (for testing). */
    public function all(): array
    {
        return $this->data;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }
}
