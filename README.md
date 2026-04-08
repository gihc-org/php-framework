# Modolus

A minimal PHP framework built from scratch, demonstrating original system design under strict constraints.

**No MVC. No external libraries. Pure PHP 8.1+.**

---

## Project Structure

```
modolus/                   Framework core
  autoload.php             Namespace autoloader (Modolus\ and App\)
  Signal.php               Immutable HTTP request value object
  SignalBus.php            Per-request event bus
  Resolver.php             Deterministic route scoring
  Pipeline.php             Ordered stage runner
  Declaration.php          Module registration builder (fluent API)
  Registry.php             Collects all module declarations
  TagLexer.php             Template tokeniser (char-by-char state machine)
  TagParser.php            Token → AST tree
  TagNode.php              AST node value object
  TagScope.php             Immutable render scope (dot-notation access)
  TagRenderer.php          AST walker and tag dispatcher
  DbConnection.php         SQLite wrapper with auto-init

app/
  modules/
    layout/module.php      Shared structural tags (layout:page, etc.)
    home/module.php        Homepage route, pipeline stages, tags
    blog/module.php        Blog routes, pipeline stages, tags, SQLite
  db/schema.sql            Blog schema + seed data

data/                      SQLite databases (created at runtime, git-ignored)

docker/
  apache.conf              Apache vhost — front-controller routing
  entrypoint.sh            Sætter data/-rettigheder før Apache starter

Dockerfile                 PHP 8.3 + Apache image
docker-compose.yml         Podman/Docker Compose config
index.php                  Single entry point
test.php                   Test suite (run with: php test.php)
```

---

## How to Run

### With Podman (anbefalet)

**Requirements:** `podman`, `podman-docker`, `podman-compose`

```bash
# Byg image og start container
podman-compose up --build

# Eller i baggrunden
podman-compose up -d --build

# Se logs
podman-compose logs -f

# Stop
podman-compose down
```

SQLite-databasen gemmes i `./data/` og overlever container-genstarter.
Rettigheder på `data/` sættes automatisk af `docker/entrypoint.sh` ved opstart — ingen manuel `chown` nødvendig.

**Efter kodeændringer** skal imaget genbygges:

```bash
podman-compose down
podman-compose up --build -d
```

### Med PHP direkte

**Requirements:** PHP 8.1+ med SQLite3-extension.

```bash
# Ubuntu 24.04
sudo add-apt-repository ppa:ondrej/php
sudo apt install php8.3-cli php8.3-sqlite3

php -S localhost:8080
```

### Sider

| URL                                         | Side              |
|---------------------------------------------|-------------------|
| `http://localhost:8080/`                    | Adams hjemmeside  |
| `http://localhost:8080/blog`                | Blogindlæg-liste  |
| `http://localhost:8080/blog/on-constraints` | Enkelt indlæg     |

Databasen oprettes automatisk ved første request. Ingen setup kræves.

### Kør tests

```bash
# Med Podman (container skal køre)
podman exec modulus_web_1 php /var/www/html/test.php

# Med PHP direkte
php test.php
```

> Container-navnet kan verificeres med `podman ps`.

---

## Architecture: Signal-Pipe

Modolus uses a **Signal-Pipe** architecture — not MVC, and not a renamed variant of it.

The key distinction: in MVC, a request is dispatched to a *controller* which owns the response. In Signal-Pipe, a request becomes an immutable **Signal** that flows through a **Pipeline** of pure stage functions. No single object "handles" the request. Stages transform the Signal and return a new one — they do not write output directly.

This means:
- Multiple stages can contribute to a single response without coupling
- Any stage can be added, removed, or reordered without touching others
- Errors are data (attached to the Signal), not exceptions that crash the pipeline

### Request Lifecycle

```
index.php
  └─ new Signal($_SERVER, ...)            immutable request snapshot
  └─ new Kernel → handle(signal)
       ├─ require modules/*/module.php    build Registry (fresh every request)
       ├─ new SignalBus                   fresh event bus
       ├─ Resolver.resolve(signal)        score all routes, pick winner
       │    └─ returns: {route, params, score}
       ├─ signal.withAttribute(...)       attach route params + module id
       ├─ Pipeline(module stages).run()   stages transform signal in priority order
       │    └─ each stage: fn(Signal, Bus): Signal
       │    └─ may: query DB, emit events, set template path, set scope data
       ├─ bus.flush()                     run deferred callables
       └─ render
            ├─ file_get_contents(template)
            ├─ TagLexer → tokens
            ├─ TagParser → AST (TagNode tree)
            └─ TagRenderer → HTML string → echo
```

---

## Modules

A module is a PHP file (`module.php`) that returns a `Declaration` object. It has no state — it is rebuilt from scratch every request.

```php
// app/modules/example/module.php
<?php
use Modolus\Declaration;

$decl = new Declaration('example');

$decl->route('/hello', ['GET']);

$decl->stage('example.respond', function (Signal $signal, SignalBus $bus): Signal {
    return $signal->withAttribute('raw_output', '<h1>Hello</h1>');
}, priority: 10);

$decl->tag('example:greeting', function ($node, $scope, $renderer): string {
    return '<p>Hello, ' . htmlspecialchars($scope->get('name', 'World')) . '!</p>';
});

$decl->on('some.event', function (array $payload): void {
    // react to an event
});

return $decl;
```

### How modules interact without shared state

Modules cannot call each other directly. They communicate through two mechanisms:

1. **Events on the Bus** — a stage emits `$bus->emit('blog.post_viewed', [...])`. Any module that registered a listener with `$decl->on('blog.post_viewed', ...)` will react. Neither side knows the other exists.

2. **Tag composition** — the blog module's template can use `<layout:page>` (registered by the layout module) because the `TagRenderer` is built from all modules' merged tag handlers. Modules never import each other.

---

## Routing

Routes are registered per-module with a pattern, methods, and optional subdomain:

```php
$decl->route('/blog/{slug}', ['GET']);
$decl->route('/api/posts',   ['GET', 'POST'], subdomain: 'api');
```

### Conflict Resolution Algorithm

When multiple routes could match a request, Modolus assigns each a numeric score using bit-shifted dimension weights — ensuring no lower dimension can ever overflow a higher one:

```
score = (segment_score   << 20)
      + (method_score    << 15)
      + (subdomain_score << 10)
      + (literal_depth   <<  5)
      + explicit_bonus
```

**Segment score:** literal match = +3, param `{x}` = +1, wildcard = +0 per segment  
**Method score:** exact match = +3, wildcard `['*']` = +1  
**Subdomain score:** exact = +3, any (`''`) = +1  
**Literal depth:** count of non-param segments (deeper literal paths rank higher)  
**Explicit bonus:** 0–31, set manually to force a tie-break

**Example — request `GET /blog/hello-world`, no subdomain:**

| Route                          | Score      | Why                                    |
|-------------------------------|------------|----------------------------------------|
| `/blog/hello-world` (literal) | 6,390,848  | seg=(3+3)=6, lit=2 → highest          |
| `/blog/{slug}` (param)        | 4,293,664  | seg=(3+1)=4, lit=1                     |
| `/{any}` (shallow param)      | 1,147,904  | seg=(1)=1, lit=0 → lowest             |

Winner: `/blog/hello-world`. Deterministic regardless of registration order.

Equal scores are broken alphabetically by `moduleId`. This is documented behaviour, not a silent fallback.

---

## Events

The `SignalBus` is a per-request event bus. It is created fresh for every request — no static state.

### Registration

```php
$decl->on('blog.post_viewed', function (array $payload): void {
    // $payload contains whatever the emitter passed
}, priority: 30);  // lower number = runs first
```

### Execution Order

Listeners fire in **ascending priority order** (lower int = first). Within the same priority, **FIFO** (registration order, which is filesystem glob order — alphabetical by module directory name).

```
Priority 10 → 20 → 30 → 50 (default) → 80 → 100
              ↑ runs first              ↑ runs last
```

A listener returning `false` halts all subsequent listeners for that emission (propagation stop).

### Deferred Queue (Simulated Async)

A stage may register work to execute *after* the pipeline completes:

```php
$bus->defer(fn() => /* logging, cache invalidation, etc. */);
```

Deferred callables run after `pipeline.after` is emitted but before output is flushed. This simulates "fire and forget" within PHP's synchronous model — useful for post-response side-effects that should not block the response.

### Built-in Events

| Event              | Emitted by | Payload                    |
|--------------------|------------|----------------------------|
| `pipeline.before`  | Kernel     | `signal`, `match`          |
| `pipeline.stage`   | Pipeline   | `label`, `signal`          |
| `pipeline.error`   | Pipeline   | `label`, `error`, `signal` |
| `pipeline.after`   | Kernel     | `signal`                   |

---

## Templating

Templates are plain HTML files with custom namespaced tags. No PHP executes inside templates.

```html
<layout:page title="My Blog">
  <layout:section class="content">
    <blog:post-list>
      <blog:post-card />
    </blog:post-list>
  </layout:section>
</layout:page>
```

### How It Works

1. **Lexer** (`TagLexer`) — character-by-character state machine. Identifies `<ns:tag>` tokens. Non-namespaced HTML (`<div>`, `<p>`, etc.) passes through as raw text — the lexer never touches it.

2. **Parser** (`TagParser`) — recursive-descent stack converts the token flat list into a `TagNode` tree. Each `<ns:tag>` becomes a `TagNode::ELEMENT` node with its children nested inside.

3. **Renderer** (`TagRenderer`) — walks the tree. For each `ELEMENT` node it looks up the registered handler by `ns:local` key and calls it. For `TEXT`/`HTML` nodes it outputs the content directly (with `{{ }}` interpolation).

### Tag Handler API

```php
$decl->tag('blog:post-card', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $title = htmlspecialchars($scope->get('post.title', ''), ENT_QUOTES);
    $inner = $renderer->children($node, $scope); // render children if any
    return "<article><h2>{$title}</h2>{$inner}</article>";
});
```

### Scope Interpolation

`{{ key }}` and `{{ key.path }}` in template text are resolved against the current `TagScope`. Values are HTML-escaped. Missing keys are left unchanged.

Attribute values can also be interpolated:

```html
<layout:page title="{{ post.title }}">
```

```php
// Inside the tag handler:
$title = $renderer->attr($node, 'title', 'Default', $scope);
```

### Nested Tags

A parent tag handler can pass a modified scope to its children, enabling iteration:

```html
<!-- Template -->
<blog:post-list>
  <blog:post-card />
</blog:post-list>
```

```php
// post-list handler iterates and renders children with each post as scope.post
$decl->tag('blog:post-list', function ($node, $scope, $renderer): string {
    $out = '';
    foreach ($scope->get('posts', []) as $post) {
        $out .= $renderer->children($node, $scope->with(['post' => $post]));
    }
    return $out;
});
```

---

## SQLite (Blog)

The blog database is created automatically on first request. No migration tool, no CLI setup.

`DbConnection` checks whether the database file exists before connecting. If it does not, it creates it and executes the schema string passed to the constructor. The schema uses `CREATE TABLE IF NOT EXISTS` and `INSERT OR IGNORE` so re-running against an existing database is always safe.

```php
$db = new DbConnection('/path/to/blog.sqlite', file_get_contents('schema.sql'));
$posts = $db->query('SELECT * FROM posts ORDER BY created_at DESC');
```

---

## Tests

```bash
php test.php
```

46 tests covering:

- `Signal` — parsing, immutability, attribute chaining
- `SignalBus` — listener ordering, FIFO, propagation halt, deferred queue, event log
- `Resolver` — exact match, param extraction, literal-vs-param conflict, method mismatch, subdomain specificity, wildcard routes
- `Pipeline` — priority order, attribute chaining between stages, exception capture
- `TagLexer` — self-closing tags, open/close pairs, boolean attributes, mixed content
- `TagParser` — element nodes, nesting depth, self-closing children, text preservation
- `TagScope` — dot-notation, missing keys, immutable `with()`
- `TagRenderer` — text interpolation, tag dispatch, nested tag composition, XSS escaping, attribute interpolation
- `Declaration / Registry` — route registration, tag handler merge (last-wins), listener binding
- `DbConnection` — file creation, schema init, no double-apply, query results, affected rows
- Integration — full end-to-end: home page, blog list, blog post, 404

### Intentionally Failing Test (Documented Fix)

The test suite includes one test that documents a bug that existed in an early version of `TagScope`:

```
[FIXED] TagScope dot-notation was broken — now works correctly
```

**Original bug:** `TagScope::get('post.title')` treated the key as a flat string literal instead of traversing the array. It always returned `null` for nested paths.

**Fix:** `get()` now splits the key on `.` and traverses the array level by level:

```php
$parts = explode('.', $key);
$val   = $this->data;
foreach ($parts as $part) {
    if (!is_array($val) || !array_key_exists($part, $val)) return $default;
    $val = $val[$part];
}
```

The test file contains the original failing assertion (commented out) next to the passing one, so the before/after is clearly visible.

---

## Self-Evaluation

### Real Weaknesses

**1. Module.php files are `require`'d — structurally, not as templates**
The Kernel loops over `modules/*/module.php` and requires each one. This is PHP wiring code, not template rendering, but it still relies on `require` to load module registrations. A stricter approach would be a static manifest (JSON or PHP array) describing module metadata, with no execution. The trade-off: simplicity vs. purity.

**2. Per-request Registry rebuild is costly at scale**
Every request re-scans the filesystem and re-evaluates all `module.php` files. With OPcache enabled, the files are cached in bytecode and the overhead is small. Without OPcache (e.g., development with `opcache.enable_cli=0`), this adds measurable overhead per request. There is no built-in manifest cache.

**3. Signal attribute bag is untyped**
`signal->withAttribute('scope', [...])` accepts any value under any string key. Stages must agree by convention on key names like `'template'`, `'scope'`, `'http.status'`. A typo (`'temlpate'`) silently produces a blank page. Typed Signal extensions or a schema would prevent this, but would require a type hierarchy.

**4. Deferred queue is not true async**
`bus->defer()` runs before output, not after. For genuine post-response work (analytics, email) you would need `fastcgi_finish_request()` (SAPI-specific) or an external job queue. The current design simulates async within the synchronous PHP lifecycle only.

**5. Template scope is a flat dump**
The entire response scope is passed into the template as one array. There is no lazy evaluation, no partial hydration, no streaming. For a 10,000-post blog list, all rows are fetched into memory before rendering begins. A cursor-based approach would require generator support in the renderer.

**6. Tag conflict resolution is last-registered-wins**
If two modules register the same `<ns:tag>`, the last one loaded (alphabetically by module directory) silently wins. There is no warning. This is intentionally simple but can cause surprising behaviour in larger module trees.

**7. No subdomain routing without webserver cooperation**
Subdomain-based routes (e.g., `subdomain: 'api'`) require wildcard DNS and a webserver configuration that routes all subdomains to the same `index.php`. The framework cannot enforce or detect this — it will simply never match if the request does not arrive with the correct `Host` header.

**8. No streaming output**
The template renderer builds the entire HTML string in memory before writing it. For large responses this is inefficient. A streaming renderer using generators is possible but was out of scope for this implementation.

### Edge Cases to Watch

- A module stage returning a non-`Signal` value crashes with a `RuntimeException`. The Pipeline catches it and attaches it to the Signal as `pipeline.error`, but the developer gets a generic error page rather than a descriptive message.
- Circular event emission (listener A emits event B, listener B emits event A) will recurse until the stack overflows. There is no cycle detection.
- SQLite's single-writer lock means concurrent POST requests to the blog will queue. For a personal site with low concurrency this is acceptable; for anything else, switch to PostgreSQL via PDO.
- The `{{ }}` interpolation in text nodes uses a regex `preg_replace_callback`. It runs on every text node including large blocks of raw HTML passthrough. If templates are very large, consider caching the parsed AST.
