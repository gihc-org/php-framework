<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Template tokeniser — converts a raw HTML+tag string into a flat token array.
 *
 * Uses a character-by-character state machine. No regex on structural parsing.
 * (Regex is only used for {{ }} interpolation during rendering, not here.)
 *
 * Namespaced tags <ns:local ...> are identified by the pattern: <[a-z]+:[a-z]
 * Everything else (including <div>, <!-- comments -->, plain text) becomes TEXT.
 *
 * Token types:
 *   OPEN_TAG       <ns:local attrs>
 *   SELF_CLOSE_TAG <ns:local attrs />
 *   CLOSE_TAG      </ns:local>
 *   TEXT           any other content
 *
 * Attributes are key="value", key='value', or bare key (boolean true).
 */
final class TagLexer
{
    private string $src = '';
    private int    $pos = 0;
    private int    $len = 0;

    /** @return array[] Each: ['type'=>string, 'ns'=>string, 'local'=>string, 'attrs'=>array, 'raw'=>string] */
    public function tokenise(string $template): array
    {
        $this->src = $template;
        $this->pos = 0;
        $this->len = strlen($template);
        $tokens    = [];
        $text      = '';

        while ($this->pos < $this->len) {
            if ($this->src[$this->pos] === '<' && $this->isNamespacedTagAhead()) {
                if ($text !== '') {
                    $tokens[] = $this->textToken($text);
                    $text     = '';
                }
                $tokens[] = $this->readTag();
            } else {
                $text .= $this->src[$this->pos++];
            }
        }

        if ($text !== '') {
            $tokens[] = $this->textToken($text);
        }

        return $tokens;
    }

    /** Lookahead: checks whether current '<' starts a namespaced tag or close-tag. */
    private function isNamespacedTagAhead(): bool
    {
        $i = $this->pos + 1;
        if ($i >= $this->len) return false;

        // Could be closing tag </ns:
        if ($this->src[$i] === '/') {
            $i++;
        }

        // Expect lowercase letters followed by ':'
        $ns = '';
        while ($i < $this->len && ctype_lower($this->src[$i])) {
            $ns .= $this->src[$i++];
        }
        if ($ns === '' || $i >= $this->len || $this->src[$i] !== ':') return false;

        // Must have at least one char after ':'
        $i++;
        return $i < $this->len && ctype_lower($this->src[$i]);
    }

    private function readTag(): array
    {
        $start = $this->pos;
        $this->pos++; // consume '<'

        // Closing tag?
        $isClose = ($this->pos < $this->len && $this->src[$this->pos] === '/');
        if ($isClose) $this->pos++;

        $ns    = $this->readIdent();
        $this->pos++; // consume ':'
        $local = $this->readTagIdent();

        if ($isClose) {
            $this->skipWhitespace();
            if ($this->pos < $this->len && $this->src[$this->pos] === '>') $this->pos++;
            return ['type' => 'CLOSE_TAG', 'ns' => $ns, 'local' => $local, 'attrs' => [], 'raw' => ''];
        }

        $attrs     = $this->readAttributes();
        $this->skipWhitespace();
        $selfClose = false;

        if ($this->pos < $this->len && $this->src[$this->pos] === '/') {
            $selfClose = true;
            $this->pos++;
        }
        if ($this->pos < $this->len && $this->src[$this->pos] === '>') {
            $this->pos++;
        }

        $type = $selfClose ? 'SELF_CLOSE_TAG' : 'OPEN_TAG';
        return ['type' => $type, 'ns' => $ns, 'local' => $local, 'attrs' => $attrs, 'raw' => ''];
    }

    private function readAttributes(): array
    {
        $attrs = [];
        while ($this->pos < $this->len) {
            $this->skipWhitespace();
            $c = $this->src[$this->pos] ?? '';
            if ($c === '>' || $c === '/' || $c === '') break;

            $key = $this->readAttrIdent();
            if ($key === '') { $this->pos++; continue; }

            $this->skipWhitespace();
            if (($this->src[$this->pos] ?? '') === '=') {
                $this->pos++;
                $this->skipWhitespace();
                $attrs[$key] = $this->readQuotedString();
            } else {
                $attrs[$key] = true;
            }
        }
        return $attrs;
    }

    private function readIdent(): string
    {
        $s = '';
        while ($this->pos < $this->len && ctype_lower($this->src[$this->pos])) {
            $s .= $this->src[$this->pos++];
        }
        return $s;
    }

    private function readTagIdent(): string
    {
        $s = '';
        while ($this->pos < $this->len && (ctype_alnum($this->src[$this->pos]) || $this->src[$this->pos] === '-')) {
            $s .= $this->src[$this->pos++];
        }
        return $s;
    }

    private function readAttrIdent(): string
    {
        $s = '';
        while ($this->pos < $this->len) {
            $c = $this->src[$this->pos];
            if (ctype_alnum($c) || $c === '-' || $c === '_') {
                $s .= $c;
                $this->pos++;
            } else {
                break;
            }
        }
        return $s;
    }

    private function readQuotedString(): string
    {
        if ($this->pos >= $this->len) return '';
        $quote = $this->src[$this->pos++];
        if ($quote !== '"' && $quote !== "'") {
            // unquoted value — read until whitespace or >
            $s = $quote;
            while ($this->pos < $this->len && !ctype_space($this->src[$this->pos]) && $this->src[$this->pos] !== '>') {
                $s .= $this->src[$this->pos++];
            }
            return $s;
        }
        $s = '';
        while ($this->pos < $this->len && $this->src[$this->pos] !== $quote) {
            $s .= $this->src[$this->pos++];
        }
        if ($this->pos < $this->len) $this->pos++; // closing quote
        return $s;
    }

    private function skipWhitespace(): void
    {
        while ($this->pos < $this->len && ctype_space($this->src[$this->pos])) {
            $this->pos++;
        }
    }

    private function textToken(string $content): array
    {
        return ['type' => 'TEXT', 'ns' => '', 'local' => '', 'attrs' => [], 'raw' => $content];
    }
}
