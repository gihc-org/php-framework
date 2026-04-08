<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Immutable AST node produced by TagParser.
 *
 * Three node types:
 *   TEXT    - raw text, may contain {{ key }} interpolation placeholders
 *   ELEMENT - a namespaced custom tag: <ns:local attrs>children</ns:local>
 *   HTML    - non-namespaced markup passed through verbatim
 *
 * TagRenderer walks the tree and dispatches each ELEMENT node to its
 * registered handler. TEXT nodes are interpolated against TagScope.
 * HTML nodes are output unchanged.
 */
final class TagNode
{
    public const TEXT    = 'text';
    public const ELEMENT = 'element';
    public const HTML    = 'html';

    public readonly string $type;

    // TEXT / HTML fields
    public readonly string $content;

    // ELEMENT fields
    public readonly string $ns;
    public readonly string $localName;
    public readonly array  $attrs;      // string => string|true
    /** @var TagNode[] */
    public readonly array  $children;

    private function __construct() {}

    public static function text(string $content): self
    {
        $n          = new self();
        $n->type    = self::TEXT;
        $n->content = $content;
        $n->ns = $n->localName = '';
        $n->attrs = $n->children = [];
        return $n;
    }

    public static function html(string $content): self
    {
        $n          = new self();
        $n->type    = self::HTML;
        $n->content = $content;
        $n->ns = $n->localName = '';
        $n->attrs = $n->children = [];
        return $n;
    }

    /** @param TagNode[] $children */
    public static function element(string $ns, string $localName, array $attrs, array $children): self
    {
        $n            = new self();
        $n->type      = self::ELEMENT;
        $n->ns        = $ns;
        $n->localName = $localName;
        $n->attrs     = $attrs;
        $n->children  = $children;
        $n->content   = '';
        return $n;
    }

    public function tagKey(): string
    {
        return $this->ns . ':' . $this->localName;
    }
}
