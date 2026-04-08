<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Deterministic route resolver using a multi-dimensional specificity scoring system.
 *
 * SCORING ALGORITHM
 * =================
 * Each route declaration is scored against the incoming Signal on five dimensions,
 * combined with bit-shift weights so no lower dimension can overflow a higher one:
 *
 *   TOTAL = (segment_score  << 20)
 *         + (method_score   << 15)
 *         + (subdomain_score << 10)
 *         + (literal_depth  <<  5)
 *         + explicit_bonus
 *
 * Dimension 1 — Segment Score:
 *   Pattern and path split on '/'. Segment-by-segment comparison:
 *   - literal match: +3  |  param {name}: +1  |  * wildcard: +0
 *   Count mismatch (excluding trailing *) → null (no match).
 *
 * Dimension 2 — Method Score:
 *   Exact match: +3  |  wildcard ['*']: +1  |  mismatch → null.
 *
 * Dimension 3 — Subdomain Score:
 *   Exact match: +3  |  '' (any): +1  |  mismatch → null.
 *
 * Dimension 4 — Literal Depth:
 *   Count of non-param, non-wildcard segments. Deeper literal paths win ties.
 *
 * Dimension 5 — Explicit Bonus (0-31):
 *   Set per-route via declaration to force tie-breaking.
 *
 * CONCRETE CONFLICT EXAMPLE:
 *   Request: GET /blog/hello-world, no subdomain
 *   Route A: pattern=/blog/{slug}, methods=[GET], sub=''
 *     seg=(3+1)=4 → (4<<20)=4194304; method=3→(3<<15)=98304; sub=1→(1<<10)=1024; lit=1→(1<<5)=32 → TOTAL=4,293,664
 *   Route B: pattern=/{any}, methods=[GET], sub=''
 *     seg=(1)=1 → (1<<20)=1048576; method=3→98304; sub=1→1024; lit=0 → TOTAL=1,147,904
 *   Winner: Route A (higher score). If /blog/hello-world exact route existed, it would score
 *   seg=(3+3)=6 → (6<<20)=6291456, lit=2→64 → TOTAL=6,390,848 and beat both. Deterministic.
 *
 * TIE-BREAK: equal scores → sort by moduleId alphabetically, first wins.
 */
final class Resolver
{
    private array $routes = [];

    /**
     * Register a route. Route is an array with keys:
     *   pattern   string   e.g. '/blog/{slug}' or '/' or '/api/*'
     *   methods   array    e.g. ['GET'] or ['GET','POST'] or ['*']
     *   subdomain string   exact subdomain to match, '' = any, or specific like 'api'
     *   module    string   module id owning this route
     *   signal    string   signal name to emit when matched
     *   bonus     int      explicit tie-break bonus (0-31), default 0
     */
    public function register(array $route): void
    {
        $this->routes[] = $route;
    }

    /**
     * Returns best-matching route with extracted params, or null if nothing matches.
     * Shape: ['route' => array, 'params' => array, 'score' => int]
     */
    public function resolve(Signal $signal): ?array
    {
        $candidates = [];

        foreach ($this->routes as $route) {
            $scored = $this->score($signal, $route);
            if ($scored !== null) {
                $candidates[] = $scored;
            }
        }

        if (empty($candidates)) {
            return null;
        }

        // Sort descending by score, then alphabetically by module for equal scores
        usort($candidates, fn($a, $b) =>
            $b['score'] <=> $a['score']
                ?: ($a['route']['module'] ?? '') <=> ($b['route']['module'] ?? '')
        );

        return $candidates[0];
    }

    private function score(Signal $signal, array $route): ?array
    {
        $methodScore    = $this->scoreMethod($signal->method, $route['methods'] ?? ['GET']);
        if ($methodScore === null) return null;

        $subScore       = $this->scoreSubdomain($signal->subdomain, $route['subdomain'] ?? '');
        if ($subScore === null) return null;

        $pathResult     = $this->scorePath($signal->path, $route['pattern'] ?? '/');
        if ($pathResult === null) return null;

        [$segScore, $litDepth, $params] = $pathResult;

        $bonus  = min(31, max(0, (int)($route['bonus'] ?? 0)));
        $total  = ($segScore << 20) + ($methodScore << 15) + ($subScore << 10) + ($litDepth << 5) + $bonus;

        return ['route' => $route, 'params' => $params, 'score' => $total];
    }

    private function scoreMethod(string $requestMethod, array $routeMethods): ?int
    {
        if (in_array('*', $routeMethods, true)) return 1;
        if (in_array($requestMethod, $routeMethods, true)) return 3;
        return null;
    }

    private function scoreSubdomain(string $requestSub, string $routeSub): ?int
    {
        if ($routeSub === '') return 1;             // matches any subdomain
        if ($routeSub === $requestSub) return 3;   // exact match
        return null;
    }

    /** Returns [segScore, litDepth, params] or null on mismatch. */
    private function scorePath(string $requestPath, string $pattern): ?array
    {
        $pSegs = $this->segments($pattern);
        $rSegs = $this->segments($requestPath);

        $trailingWild = (end($pSegs) === '*');
        if ($trailingWild) {
            array_pop($pSegs);
        }

        if (!$trailingWild && count($rSegs) !== count($pSegs)) return null;
        if ($trailingWild && count($rSegs) < count($pSegs)) return null;

        $segScore = 0;
        $litDepth = 0;
        $params   = [];

        foreach ($pSegs as $i => $seg) {
            if ($seg === '*') {
                // inline wildcard segment
            } elseif (str_starts_with($seg, '{') && str_ends_with($seg, '}')) {
                $params[trim($seg, '{}')] = $rSegs[$i];
                $segScore += 1;
            } elseif ($seg === $rSegs[$i]) {
                $segScore += 3;
                $litDepth++;
            } else {
                return null;
            }
        }

        return [$segScore, $litDepth, $params];
    }

    private function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), fn($s) => $s !== ''));
    }
}
