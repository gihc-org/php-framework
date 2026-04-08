<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Immutable value object representing an HTTP request.
 * Pipeline stages communicate by returning new Signal instances with added attributes.
 * This is the sole carrier of state through the pipeline — no shared mutable storage.
 */
final class Signal
{
    public readonly string $method;
    public readonly string $path;
    public readonly string $subdomain;
    public readonly array  $query;
    public readonly array  $body;
    public readonly string $rawBody;
    private array $attributes;

    public function __construct(
        array  $server,
        array  $get    = [],
        array  $post   = [],
        string $rawBody = ''
    ) {
        $this->method   = strtoupper($server['REQUEST_METHOD'] ?? 'GET');
        $this->rawBody  = $rawBody;
        $this->query    = $get;
        $this->body     = $post;
        $this->attributes = [];

        $uri            = $server['REQUEST_URI'] ?? '/';
        $this->path     = '/' . ltrim(parse_url($uri, PHP_URL_PATH) ?? '/', '/');
        $this->subdomain = self::parseSubdomain($server['HTTP_HOST'] ?? '');
    }

    /** Returns a new Signal with an additional attribute set. */
    public function withAttribute(string $key, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;
        return $clone;
    }

    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function hasAttribute(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    /** Returns all attributes (for debugging / testing). */
    public function allAttributes(): array
    {
        return $this->attributes;
    }

    private static function parseSubdomain(string $host): string
    {
        $host  = explode(':', $host)[0]; // strip port
        $parts = explode('.', $host);
        // Treat 'localhost' and bare IP addresses as having no subdomain
        if (count($parts) <= 2 || filter_var($host, FILTER_VALIDATE_IP)) {
            return '';
        }
        return implode('.', array_slice($parts, 0, -2));
    }
}
