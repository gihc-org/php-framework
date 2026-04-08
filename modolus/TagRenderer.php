<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Walks a TagNode tree and produces an HTML string.
 *
 * Tag handler signature:
 *   fn(TagNode $node, TagScope $scope, TagRenderer $renderer): string
 *
 * Handlers call $renderer->children($node, $scope) to recursively render
 * their child nodes, enabling layout/slot composition patterns.
 *
 * {{ key }} and {{ key.path }} inside TEXT/HTML content is resolved against
 * the TagScope via string interpolation (not PHP execution, not eval).
 * Attribute values starting with {{ are interpolated via interpolate().
 *
 * Unknown tags render as HTML comments in debug mode, empty string otherwise.
 */
final class TagRenderer
{
    /** @var array<string, callable> keyed by 'ns:local' */
    private array $handlers = [];
    private bool  $debug;

    public function __construct(bool $debug = false)
    {
        $this->debug = $debug;
    }

    public function registerTag(string $key, callable $handler): void
    {
        $this->handlers[$key] = $handler;
    }

    /** @param TagNode[] $nodes */
    public function render(array $nodes, TagScope $scope): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= $this->renderNode($node, $scope);
        }
        return $out;
    }

    public function renderNode(TagNode $node, TagScope $scope): string
    {
        if ($node->type === TagNode::TEXT || $node->type === TagNode::HTML) {
            return $this->interpolate($node->content, $scope);
        }

        if ($node->type === TagNode::ELEMENT) {
            $key = $node->tagKey();
            if (isset($this->handlers[$key])) {
                return ($this->handlers[$key])($node, $scope, $this);
            }
            if ($this->debug) {
                return "<!-- unregistered tag: {$key} -->" . $this->children($node, $scope);
            }
            return $this->children($node, $scope);
        }

        return '';
    }

    /**
     * Render children of a node with a given scope.
     * Tag handlers call this to compose their output.
     */
    public function children(TagNode $node, TagScope $scope): string
    {
        return $this->render($node->children, $scope);
    }

    /**
     * Interpolate {{ key }} and {{ key.path }} placeholders in a string.
     * Values are HTML-escaped. Missing keys are left as-is.
     */
    public function interpolate(string $text, TagScope $scope): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([\w.]+)\s*\}\}/',
            function (array $m) use ($scope): string {
                $val = $scope->get($m[1]);
                if ($val === null) return $m[0];
                return htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            },
            $text
        );
    }

    /**
     * Interpolate an attribute value from scope if it's a {{ }} expression.
     * Used by tag handlers that want dynamic attribute values.
     */
    public function attr(TagNode $node, string $key, string $default, TagScope $scope): string
    {
        $raw = $node->attrs[$key] ?? $default;
        if ($raw === true) return 'true';
        return $this->interpolate((string) $raw, $scope);
    }
}
