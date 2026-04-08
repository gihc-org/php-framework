<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Converts a flat token array (from TagLexer) into a tree of TagNode objects.
 *
 * Uses a recursive-descent stack to handle nesting.
 * Non-namespaced content (TEXT tokens, raw HTML between tags) becomes TagNode::html().
 * Namespaced tags become TagNode::element() with children parsed recursively.
 *
 * Malformed templates (unclosed tags) do not throw — the parser consumes what it can.
 * This matches browser-style lenient parsing for template authoring convenience.
 */
final class TagParser
{
    private array $tokens = [];
    private int   $pos    = 0;

    /** @return TagNode[] */
    public function parse(array $tokens): array
    {
        $this->tokens = $tokens;
        $this->pos    = 0;
        return $this->parseChildren(null);
    }

    /**
     * Parse children until we hit a CLOSE_TAG matching $parentKey, or end of tokens.
     * @return TagNode[]
     */
    private function parseChildren(?string $parentKey): array
    {
        $nodes    = [];
        $htmlBuf  = '';

        while ($this->pos < count($this->tokens)) {
            $token = $this->tokens[$this->pos];

            if ($token['type'] === 'TEXT') {
                $htmlBuf .= $token['raw'];
                $this->pos++;
                continue;
            }

            if ($token['type'] === 'CLOSE_TAG') {
                $key = $token['ns'] . ':' . $token['local'];
                if ($key === $parentKey) {
                    $this->pos++; // consume the close tag
                    break;        // return to parent parser
                }
                // Unmatched close tag — treat as text passthrough
                $htmlBuf .= '</' . $token['ns'] . ':' . $token['local'] . '>';
                $this->pos++;
                continue;
            }

            // OPEN_TAG or SELF_CLOSE_TAG — flush buffered HTML first
            if ($htmlBuf !== '') {
                $nodes[]  = TagNode::html($htmlBuf);
                $htmlBuf  = '';
            }

            if ($token['type'] === 'SELF_CLOSE_TAG') {
                $nodes[] = TagNode::element(
                    $token['ns'],
                    $token['local'],
                    $token['attrs'],
                    []
                );
                $this->pos++;
                continue;
            }

            if ($token['type'] === 'OPEN_TAG') {
                $this->pos++;
                $tagKey   = $token['ns'] . ':' . $token['local'];
                $children = $this->parseChildren($tagKey);
                $nodes[]  = TagNode::element(
                    $token['ns'],
                    $token['local'],
                    $token['attrs'],
                    $children
                );
                continue;
            }

            // Unknown token type — skip
            $this->pos++;
        }

        if ($htmlBuf !== '') {
            $nodes[] = TagNode::html($htmlBuf);
        }

        return $nodes;
    }
}
