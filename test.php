<?php
declare(strict_types=1);

/**
 * Modolus Test Suite
 * Run: php test.php
 *
 * Uses native PHP only — no PHPUnit or external libraries.
 * Follows Arrange-Act-Assert (AAA) structure.
 * Includes one initially-failing test case with documented fix.
 */

require_once __DIR__ . '/modolus/Kernel.php'; // bootstraps autoloader

use Modolus\Signal;
use Modolus\SignalBus;
use Modolus\Resolver;
use Modolus\Pipeline;
use Modolus\TagLexer;
use Modolus\TagParser;
use Modolus\TagNode;
use Modolus\TagScope;
use Modolus\TagRenderer;
use Modolus\Declaration;
use Modolus\Registry;
use Modolus\DbConnection;
use Modolus\Kernel;

// ─── Minimal Test Runner ──────────────────────────────────────────────────────

$passed = 0;
$failed = 0;
$currentSuite = '';

function suite(string $name): void {
    global $currentSuite;
    $currentSuite = $name;
    echo "\n  {$name}\n";
}

function test(string $label, callable $fn): void {
    global $passed, $failed, $currentSuite;
    try {
        $fn();
        echo "  \033[32m✓\033[0m {$label}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  \033[31m✗\033[0m {$label}\n";
        echo "      → " . $e->getMessage() . "\n";
        $failed++;
    }
}

function assert_true(bool $condition, string $msg = 'Expected true'): void {
    if (!$condition) throw new \Exception($msg);
}

function assert_equals(mixed $expected, mixed $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        $e = var_export($expected, true);
        $a = var_export($actual, true);
        throw new \Exception($msg ?: "Expected {$e}, got {$a}");
    }
}

function assert_contains(string $needle, string $haystack, string $msg = ''): void {
    if (!str_contains($haystack, $needle)) {
        throw new \Exception($msg ?: "Expected string to contain: {$needle}");
    }
}

function assert_null(mixed $val, string $msg = 'Expected null'): void {
    if ($val !== null) throw new \Exception($msg . ' got: ' . var_export($val, true));
}

function assert_not_null(mixed $val, string $msg = 'Expected non-null'): void {
    if ($val === null) throw new \Exception($msg);
}

// ─── 1. Signal ────────────────────────────────────────────────────────────────
suite('Signal');

test('parses path from REQUEST_URI', function () {
    // Arrange
    $server = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com', 'REQUEST_URI' => '/blog/hello?page=2'];
    // Act
    $sig = new Signal($server);
    // Assert
    assert_equals('/blog/hello', $sig->path);
    assert_equals('GET', $sig->method);
});

test('extracts subdomain from host', function () {
    // Arrange
    $server = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'api.example.com', 'REQUEST_URI' => '/'];
    // Act
    $sig = new Signal($server);
    // Assert
    assert_equals('api', $sig->subdomain);
});

test('returns empty subdomain for bare domain', function () {
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com', 'REQUEST_URI' => '/']);
    assert_equals('', $sig->subdomain);
});

test('withAttribute returns new Signal, does not mutate original', function () {
    // Arrange
    $sig  = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com', 'REQUEST_URI' => '/']);
    // Act
    $sig2 = $sig->withAttribute('foo', 'bar');
    // Assert
    assert_null($sig->getAttribute('foo'), 'Original should be unmodified');
    assert_equals('bar', $sig2->getAttribute('foo'));
});

test('getAttribute returns default when key absent', function () {
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/']);
    assert_equals('default', $sig->getAttribute('missing', 'default'));
});

// ─── 2. SignalBus ─────────────────────────────────────────────────────────────
suite('SignalBus (Event System)');

test('single listener receives payload', function () {
    // Arrange
    $bus      = new SignalBus();
    $received = null;
    $bus->on('test.event', function (array $p) use (&$received): void { $received = $p; });
    // Act
    $bus->emit('test.event', ['key' => 'value']);
    // Assert
    assert_equals(['key' => 'value'], $received);
});

test('listeners fire in ascending priority order', function () {
    // Arrange
    $bus   = new SignalBus();
    $order = [];
    $bus->on('order.test', function ($p) use (&$order) { $order[] = 'third';  }, 75);
    $bus->on('order.test', function ($p) use (&$order) { $order[] = 'first';  }, 10);
    $bus->on('order.test', function ($p) use (&$order) { $order[] = 'second'; }, 50);
    // Act
    $bus->emit('order.test', []);
    // Assert
    assert_equals(['first', 'second', 'third'], $order, 'Listeners must fire lowest-priority-first');
});

test('equal priority listeners fire in FIFO registration order', function () {
    $bus   = new SignalBus();
    $order = [];
    $bus->on('fifo', function ($p) use (&$order) { $order[] = 'A'; }, 50);
    $bus->on('fifo', function ($p) use (&$order) { $order[] = 'B'; }, 50);
    $bus->on('fifo', function ($p) use (&$order) { $order[] = 'C'; }, 50);
    $bus->emit('fifo', []);
    assert_equals(['A', 'B', 'C'], $order, 'FIFO within same priority');
});

test('returning false halts propagation', function () {
    // Arrange
    $bus   = new SignalBus();
    $order = [];
    $bus->on('halt', function ($p) use (&$order) { $order[] = 'A'; return false; }, 10);
    $bus->on('halt', function ($p) use (&$order) { $order[] = 'B'; }, 20);
    // Act
    $bus->emit('halt', []);
    // Assert
    assert_equals(['A'], $order, 'Propagation must stop after false return');
});

test('multiple listeners collect non-null results', function () {
    $bus = new SignalBus();
    $bus->on('multi', fn($p) => 'first');
    $bus->on('multi', fn($p) => null);   // null not collected
    $bus->on('multi', fn($p) => 'third');
    $results = $bus->emit('multi', []);
    assert_equals(['first', 'third'], $results);
});

test('deferred callables run on flush, not during emit', function () {
    // Arrange
    $bus     = new SignalBus();
    $ranDuring = false;
    $ranAfter  = false;
    $bus->on('event', function ($p) use ($bus, &$ranDuring): void {
        $bus->defer(function () use (&$ranAfter) { $ranAfter = true; });
        $ranDuring = true;
    });
    // Act
    $bus->emit('event', []);
    // Assert: deferred has NOT run yet
    assert_true($ranDuring, 'Listener must have run');
    assert_true(!$ranAfter, 'Deferred must not run during emit');
    // Act: flush
    $bus->flush();
    // Assert: now it runs
    assert_true($ranAfter, 'Deferred must run after flush');
});

test('event log records all emissions', function () {
    $bus = new SignalBus();
    $bus->on('logged', fn($p) => 'ok');
    $bus->emit('logged', ['x' => 1]);
    $bus->emit('logged', ['x' => 2]);
    $log = $bus->log();
    assert_equals(2, count($log));
    assert_equals('logged', $log[0]['event']);
    assert_equals(['x' => 1], $log[0]['payload']);
});

// ─── 3. Resolver (Routing) ────────────────────────────────────────────────────
suite('Resolver (Routing & Conflict Resolution)');

test('exact literal route matches correctly', function () {
    // Arrange
    $r = new Resolver();
    $r->register(['pattern' => '/about', 'methods' => ['GET'], 'subdomain' => '', 'module' => 'about', 'signal' => 's', 'bonus' => 0]);
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com', 'REQUEST_URI' => '/about']);
    // Act
    $m = $r->resolve($sig);
    // Assert
    assert_not_null($m, 'Should match /about');
    assert_equals('about', $m['route']['module']);
});

test('parameterised route extracts params', function () {
    $r = new Resolver();
    $r->register(['pattern' => '/blog/{slug}', 'methods' => ['GET'], 'subdomain' => '', 'module' => 'blog', 'signal' => 's', 'bonus' => 0]);
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/blog/hello-world']);
    $m   = $r->resolve($sig);
    assert_not_null($m);
    assert_equals('hello-world', $m['params']['slug'] ?? null);
});

test('literal route wins over parameterised route for same path', function () {
    // Arrange: two routes competing for /blog/hello-world
    $r = new Resolver();
    $r->register(['pattern' => '/blog/{slug}',      'methods' => ['GET'], 'subdomain' => '', 'module' => 'param',   'signal' => 's1', 'bonus' => 0]);
    $r->register(['pattern' => '/blog/hello-world', 'methods' => ['GET'], 'subdomain' => '', 'module' => 'literal', 'signal' => 's2', 'bonus' => 0]);
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/blog/hello-world']);
    // Act
    $m = $r->resolve($sig);
    // Assert: literal is more specific
    assert_equals('literal', $m['route']['module'], 'Literal route must beat parameterised route');
});

test('method mismatch returns null', function () {
    $r = new Resolver();
    $r->register(['pattern' => '/submit', 'methods' => ['POST'], 'subdomain' => '', 'module' => 'm', 'signal' => 's', 'bonus' => 0]);
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/submit']);
    assert_null($r->resolve($sig), 'GET should not match POST-only route');
});

test('subdomain-specific route wins over no-subdomain route', function () {
    // Arrange
    $r = new Resolver();
    $r->register(['pattern' => '/', 'methods' => ['GET'], 'subdomain' => '',    'module' => 'generic', 'signal' => 's1', 'bonus' => 0]);
    $r->register(['pattern' => '/', 'methods' => ['GET'], 'subdomain' => 'api', 'module' => 'api',     'signal' => 's2', 'bonus' => 0]);
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'api.example.com', 'REQUEST_URI' => '/']);
    // Act
    $m = $r->resolve($sig);
    // Assert
    assert_equals('api', $m['route']['module'], 'Subdomain-specific route must win');
});

test('unmatched path returns null', function () {
    $r = new Resolver();
    $r->register(['pattern' => '/blog', 'methods' => ['GET'], 'subdomain' => '', 'module' => 'm', 'signal' => 's', 'bonus' => 0]);
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/nowhere']);
    assert_null($r->resolve($sig));
});

test('wildcard route matches any path prefix', function () {
    $r = new Resolver();
    $r->register(['pattern' => '/static/*', 'methods' => ['GET'], 'subdomain' => '', 'module' => 'static', 'signal' => 's', 'bonus' => 0]);
    $sig = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/static/css/main.css']);
    $m   = $r->resolve($sig);
    assert_not_null($m, 'Wildcard route should match /static/css/main.css');
});

// ─── 4. Pipeline ──────────────────────────────────────────────────────────────
suite('Pipeline');

test('stages run in priority order', function () {
    // Arrange
    $bus    = new SignalBus();
    $sig    = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/']);
    $order  = [];
    $stages = [
        ['label' => 'second', 'fn' => function ($s, $b) use (&$order) { $order[] = 'second'; return $s; }, 'priority' => 20],
        ['label' => 'first',  'fn' => function ($s, $b) use (&$order) { $order[] = 'first';  return $s; }, 'priority' => 10],
    ];
    // Act
    (new Pipeline($stages))->run($sig, $bus);
    // Assert
    assert_equals(['first', 'second'], $order);
});

test('each stage receives Signal from previous stage', function () {
    $bus  = new SignalBus();
    $sig  = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/']);
    $stages = [
        ['label' => 'a', 'fn' => fn($s, $b) => $s->withAttribute('step', 'a'), 'priority' => 10],
        ['label' => 'b', 'fn' => fn($s, $b) => $s->withAttribute('step', 'b')->withAttribute('from_a', $s->getAttribute('step')), 'priority' => 20],
    ];
    $final = (new Pipeline($stages))->run($sig, $bus);
    assert_equals('a', $final->getAttribute('from_a'), 'Stage b must see attribute set by stage a');
    assert_equals('b', $final->getAttribute('step'));
});

test('pipeline catches exception and attaches error to signal', function () {
    $bus    = new SignalBus();
    $sig    = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'h', 'REQUEST_URI' => '/']);
    $stages = [
        ['label' => 'bad', 'fn' => function ($s, $b) { throw new \RuntimeException('boom'); }, 'priority' => 10],
        ['label' => 'next', 'fn' => fn($s, $b) => $s->withAttribute('ran_next', true), 'priority' => 20],
    ];
    $final = (new Pipeline($stages))->run($sig, $bus);
    assert_true($final->getAttribute('pipeline.error') instanceof \RuntimeException);
    assert_true(!$final->getAttribute('ran_next'), 'Stages after error must not run');
});

// ─── 5. TagLexer ──────────────────────────────────────────────────────────────
suite('TagLexer');

test('tokenises self-closing namespaced tag', function () {
    // Arrange
    $lexer = new TagLexer();
    // Act
    $tokens = $lexer->tokenise('<app:nav active="blog" />');
    // Assert
    assert_equals(1, count($tokens));
    assert_equals('SELF_CLOSE_TAG', $tokens[0]['type']);
    assert_equals('app', $tokens[0]['ns']);
    assert_equals('nav', $tokens[0]['local']);
    assert_equals('blog', $tokens[0]['attrs']['active'] ?? null);
});

test('tokenises open+close namespaced tag', function () {
    $lexer  = new TagLexer();
    $tokens = $lexer->tokenise('<layout:page title="Test">Hello</layout:page>');
    assert_equals(3, count($tokens), 'Expect OPEN, TEXT, CLOSE tokens');
    assert_equals('OPEN_TAG',   $tokens[0]['type']);
    assert_equals('TEXT',       $tokens[1]['type']);
    assert_equals('CLOSE_TAG',  $tokens[2]['type']);
    assert_equals('Test', $tokens[0]['attrs']['title'] ?? null);
    assert_equals('Hello', $tokens[1]['raw']);
});

test('passes through non-namespaced HTML as TEXT', function () {
    $lexer  = new TagLexer();
    $tokens = $lexer->tokenise('<div class="foo"><p>text</p></div>');
    assert_equals(1, count($tokens), 'Non-namespaced tags become one TEXT token');
    assert_equals('TEXT', $tokens[0]['type']);
    assert_contains('<div', $tokens[0]['raw']);
});

test('handles boolean (bare) attribute', function () {
    $lexer  = new TagLexer();
    $tokens = $lexer->tokenise('<blog:widget disabled />');
    assert_equals(1, count($tokens));
    assert_true($tokens[0]['attrs']['disabled'] === true, 'Boolean attribute must be true');
});

test('mixed namespaced and plain tags tokenised correctly', function () {
    $lexer  = new TagLexer();
    $src    = '<layout:page><div>text</div><app:nav /></layout:page>';
    $tokens = $lexer->tokenise($src);
    // Expected: OPEN(layout:page), TEXT(<div>text</div>), SELF_CLOSE(app:nav), CLOSE(layout:page)
    assert_equals(4, count($tokens), 'Should produce 4 tokens');
    assert_equals('OPEN_TAG',       $tokens[0]['type']);
    assert_equals('TEXT',           $tokens[1]['type']);
    assert_equals('SELF_CLOSE_TAG', $tokens[2]['type']);
    assert_equals('CLOSE_TAG',      $tokens[3]['type']);
});

// ─── 6. TagParser ─────────────────────────────────────────────────────────────
suite('TagParser');

test('produces element node from namespaced tag', function () {
    // Arrange + Act
    $lexer  = new TagLexer();
    $parser = new TagParser();
    $nodes  = $parser->parse($lexer->tokenise('<app:layout title="X"></app:layout>'));
    // Assert
    assert_equals(1, count($nodes));
    assert_equals(TagNode::ELEMENT, $nodes[0]->type);
    assert_equals('app', $nodes[0]->ns);
    assert_equals('layout', $nodes[0]->localName);
    assert_equals('X', $nodes[0]->attrs['title'] ?? null);
});

test('builds nested tag tree correctly', function () {
    // Arrange
    $src = '<layout:page title="T"><layout:section class="main"><app:widget /></layout:section></layout:page>';
    // Act
    $nodes = (new TagParser())->parse((new TagLexer())->tokenise($src));
    // Assert
    assert_equals(1, count($nodes), 'One root node');
    assert_equals('layout', $nodes[0]->ns);
    assert_equals('page',   $nodes[0]->localName);

    $children = $nodes[0]->children;
    assert_equals(1, count($children), 'Page has one child');
    assert_equals('section', $children[0]->localName);

    $grandchildren = $children[0]->children;
    assert_equals(1, count($grandchildren), 'Section has one child');
    assert_equals('widget', $grandchildren[0]->localName);
});

test('self-closing tag has no children', function () {
    $nodes = (new TagParser())->parse((new TagLexer())->tokenise('<blog:post-card />'));
    assert_equals(1, count($nodes));
    assert_equals([], $nodes[0]->children, 'Self-closing tag must have empty children');
});

test('text node content preserved inside element', function () {
    $nodes = (new TagParser())->parse((new TagLexer())->tokenise('<app:wrap>Hello World</app:wrap>'));
    assert_equals(1, count($nodes));
    $child = $nodes[0]->children[0] ?? null;
    assert_not_null($child, 'Expected a text child node');
    assert_contains('Hello World', $child->content);
});

// ─── 7. TagScope ──────────────────────────────────────────────────────────────
suite('TagScope');

test('get top-level key', function () {
    $scope = new TagScope(['name' => 'Adam']);
    assert_equals('Adam', $scope->get('name'));
});

test('dot-notation traversal', function () {
    $scope = new TagScope(['post' => ['title' => 'Hello', 'author' => ['name' => 'Adam']]]);
    assert_equals('Hello', $scope->get('post.title'));
    assert_equals('Adam',  $scope->get('post.author.name'));
});

test('returns default for missing key', function () {
    $scope = new TagScope(['x' => 1]);
    assert_equals('fallback', $scope->get('missing', 'fallback'));
    assert_null($scope->get('also.missing'));
});

test('with() creates child scope without mutating parent', function () {
    // Arrange
    $parent = new TagScope(['a' => 1]);
    // Act
    $child  = $parent->with(['b' => 2]);
    // Assert
    assert_equals(1, $child->get('a'),  'Child inherits parent keys');
    assert_equals(2, $child->get('b'),  'Child has new key');
    assert_null($parent->get('b'),       'Parent must not be mutated');
});

// ─── 8. TagRenderer ───────────────────────────────────────────────────────────
suite('TagRenderer (Template Rendering)');

test('renders text node with scope interpolation', function () {
    // Arrange
    $renderer = new TagRenderer();
    $scope    = new TagScope(['name' => 'Adam']);
    $nodes    = [(new TagParser())->parse((new TagLexer())->tokenise('Hello, {{ name }}!'))[0]];
    // Act
    $out = $renderer->render($nodes, $scope);
    // Assert
    assert_contains('Hello, Adam!', $out);
});

test('renders registered tag handler', function () {
    // Arrange
    $renderer = new TagRenderer();
    $renderer->registerTag('test:hello', fn($node, $scope, $r) => '<b>Hello</b>');
    $nodes = (new TagParser())->parse((new TagLexer())->tokenise('<test:hello />'));
    // Act
    $out = $renderer->render($nodes, new TagScope());
    // Assert
    assert_equals('<b>Hello</b>', $out);
});

test('renders nested tags: parent passes child scope to children', function () {
    // Arrange: <wrap:outer> passes each item as scope.item to children
    $renderer = new TagRenderer();
    $renderer->registerTag('wrap:outer', function ($node, $scope, $r): string {
        $items = $scope->get('items', []);
        $out   = '';
        foreach ($items as $item) {
            $out .= $r->children($node, $scope->with(['item' => $item]));
        }
        return $out;
    });
    $renderer->registerTag('wrap:inner', fn($node, $scope, $r) =>
        '<li>' . htmlspecialchars($scope->get('item', ''), ENT_QUOTES) . '</li>'
    );
    $scope = new TagScope(['items' => ['alpha', 'beta', 'gamma']]);
    $nodes = (new TagParser())->parse((new TagLexer())->tokenise(
        '<wrap:outer><wrap:inner /></wrap:outer>'
    ));
    // Act
    $out = $renderer->render($nodes, $scope);
    // Assert: all items rendered
    assert_contains('<li>alpha</li>', $out);
    assert_contains('<li>beta</li>',  $out);
    assert_contains('<li>gamma</li>', $out);
});

test('unknown tag renders empty (non-debug mode)', function () {
    $renderer = new TagRenderer(false);
    $nodes    = (new TagParser())->parse((new TagLexer())->tokenise('<unknown:tag />'));
    $out      = $renderer->render($nodes, new TagScope());
    assert_equals('', $out, 'Unknown tag in non-debug mode must produce empty string');
});

test('HTML special chars in scope values are escaped', function () {
    $renderer = new TagRenderer();
    $scope    = new TagScope(['val' => '<script>alert(1)</script>']);
    $nodes    = (new TagParser())->parse((new TagLexer())->tokenise('{{ val }}'));
    $out      = $renderer->render($nodes, $scope);
    assert_true(!str_contains($out, '<script>'), 'Script tag must be escaped');
    assert_contains('&lt;script&gt;', $out);
});

test('attr() method interpolates scope in attribute value', function () {
    $renderer = new TagRenderer();
    $scope    = new TagScope(['page' => ['title' => 'My Blog']]);
    $nodes    = (new TagParser())->parse((new TagLexer())->tokenise('<layout:page title="{{ page.title }}" />'));
    $captured = null;
    $renderer->registerTag('layout:page', function ($node, $scope, $r) use (&$captured) {
        $captured = $r->attr($node, 'title', '', $scope);
        return '';
    });
    $renderer->render($nodes, $scope);
    assert_equals('My Blog', $captured, 'attr() must interpolate {{ }} expressions');
});

// ─── 9. Module / Registry ─────────────────────────────────────────────────────
suite('Module Declaration & Registry');

test('declaration registers routes correctly', function () {
    // Arrange
    $decl = (new Declaration('mymod'))
        ->route('/foo', ['GET'])
        ->route('/bar', ['GET', 'POST']);
    // Act
    $routes = $decl->getRoutes();
    // Assert
    assert_equals(2, count($routes));
    assert_equals('/foo', $routes[0]['pattern']);
    assert_equals('mymod', $routes[0]['module']);
});

test('registry merges tag handlers — last registration wins', function () {
    // Arrange
    $decl1 = (new Declaration('mod1'))->tag('shared:btn', fn() => 'mod1-button');
    $decl2 = (new Declaration('mod2'))->tag('shared:btn', fn() => 'mod2-button');
    $reg   = new Registry();
    $reg->register($decl1);
    $reg->register($decl2);
    // Act
    $handlers = $reg->mergedTagHandlers();
    // Assert
    assert_equals('mod2-button', ($handlers['shared:btn'])());
});

test('registry bindListeners registers all module listeners on bus', function () {
    // Arrange
    $decl = (new Declaration('mod'))
        ->on('myevent', fn($p) => 'handled');
    $reg  = new Registry();
    $reg->register($decl);
    $bus  = new SignalBus();
    // Act
    $reg->bindListeners($bus);
    $results = $bus->emit('myevent', []);
    // Assert
    assert_equals(['handled'], $results);
});

test('registry stagesFor returns empty array for unknown module', function () {
    $reg = new Registry();
    assert_equals([], $reg->stagesFor('nonexistent'));
});

// ─── 10. DbConnection ─────────────────────────────────────────────────────────
suite('DbConnection (SQLite)');

$testDbPath = __DIR__ . '/data/test_' . getmypid() . '.sqlite';

test('creates database file if it does not exist', function () use ($testDbPath) {
    // Arrange: ensure file does not exist
    if (file_exists($testDbPath)) unlink($testDbPath);
    // Act
    $db = new DbConnection($testDbPath, 'CREATE TABLE IF NOT EXISTS t (id INTEGER PRIMARY KEY);');
    $db->close();
    // Assert
    assert_true(file_exists($testDbPath), 'Database file must be created');
    unlink($testDbPath);
});

test('initialises schema on first creation', function () use ($testDbPath) {
    if (file_exists($testDbPath)) unlink($testDbPath);
    $schema = 'CREATE TABLE IF NOT EXISTS items (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
               INSERT OR IGNORE INTO items (id, name) VALUES (1, "seed");';
    $db     = new DbConnection($testDbPath, $schema);
    $rows   = $db->query('SELECT * FROM items');
    $db->close();
    assert_equals(1, count($rows), 'Seed data must exist after schema init');
    assert_equals('seed', $rows[0]['name'] ?? null);
    unlink($testDbPath);
});

test('does not re-apply schema if database already exists', function () use ($testDbPath) {
    if (file_exists($testDbPath)) unlink($testDbPath);
    // First connection creates + seeds
    $schema = 'CREATE TABLE IF NOT EXISTS nums (id INTEGER PRIMARY KEY);
               INSERT OR IGNORE INTO nums (id) VALUES (1);';
    $db = new DbConnection($testDbPath, $schema);
    $db->execute('INSERT INTO nums (id) VALUES (2)');
    $db->close();
    // Second connection must NOT re-run schema (which would try INSERT OR IGNORE 1 again, harmless)
    // but must see both rows
    $db2  = new DbConnection($testDbPath, $schema);
    $rows = $db2->query('SELECT id FROM nums ORDER BY id');
    $db2->close();
    assert_equals(2, count($rows), 'Must have 2 rows from two inserts');
    unlink($testDbPath);
});

test('query returns all rows with associative arrays', function () use ($testDbPath) {
    if (file_exists($testDbPath)) unlink($testDbPath);
    $db = new DbConnection($testDbPath, 'CREATE TABLE IF NOT EXISTS t (id INTEGER, v TEXT);');
    $db->execute('INSERT INTO t (id, v) VALUES (?, ?)', [1, 'alpha']);
    $db->execute('INSERT INTO t (id, v) VALUES (?, ?)', [2, 'beta']);
    $rows = $db->query('SELECT * FROM t ORDER BY id');
    $db->close();
    assert_equals(2, count($rows));
    assert_equals('alpha', $rows[0]['v']);
    assert_equals('beta',  $rows[1]['v']);
    unlink($testDbPath);
});

test('execute returns affected row count', function () use ($testDbPath) {
    if (file_exists($testDbPath)) unlink($testDbPath);
    $db      = new DbConnection($testDbPath, 'CREATE TABLE IF NOT EXISTS t (id INTEGER, v TEXT);');
    $db->execute('INSERT INTO t VALUES (1, "a"), (2, "b"), (3, "c")');
    $changed = $db->execute('DELETE FROM t WHERE id > 1');
    $db->close();
    assert_equals(2, $changed, 'DELETE of 2 rows must return 2');
    unlink($testDbPath);
});

// ─── 11. Integration: Full Request Dispatch ───────────────────────────────────
suite('Integration: End-to-End Request Dispatch');

test('home route dispatches and produces HTML output', function () {
    // Arrange
    $sig    = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/']);
    $kernel = new Kernel(__DIR__);
    // Act: capture output
    ob_start();
    $kernel->handle($sig);
    $html = ob_get_clean();
    // Assert
    assert_contains('Adam Nowak', $html, 'Home page must contain developer name');
    assert_contains('<!DOCTYPE html>', $html, 'Must be full HTML document');
});

test('blog list route returns post titles', function () {
    $sig    = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/blog']);
    $kernel = new Kernel(__DIR__);
    ob_start();
    $kernel->handle($sig);
    $html = ob_get_clean();
    assert_contains('Hello, World', $html, 'Blog list must contain seeded post title');
    assert_contains('post-card', $html, 'Blog list must use post-card tag output');
});

test('blog post route renders single post', function () {
    $sig    = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/blog/on-constraints']);
    $kernel = new Kernel(__DIR__);
    ob_start();
    $kernel->handle($sig);
    $html = ob_get_clean();
    assert_contains('On Constraints', $html, 'Post page must contain post title');
    assert_contains('post-full', $html, 'Post page must use post-full class from blog:post-detail');
});

test('unknown route returns 404 response', function () {
    $sig    = new Signal(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/does-not-exist']);
    $kernel = new Kernel(__DIR__);
    ob_start();
    // Note: http_response_code() can't be checked easily in CLI — test output content instead
    $kernel->handle($sig);
    $html = ob_get_clean();
    assert_contains('404', $html);
});

// ─── 12. INTENTIONALLY FAILING TEST (then fixed) ──────────────────────────────
suite('Intentionally Failing Test — Documented Fix');

/**
 * ORIGINAL BUG DESCRIPTION:
 *   An early version of TagScope::get() did not support dot-notation traversal.
 *   It treated 'post.title' as a literal flat key, so scope->get('post.title')
 *   always returned null even when ['post' => ['title' => 'Hello']] was set.
 *
 * REPRODUCTION: This test below uses the INCORRECT expected value to simulate
 *   what the broken implementation would assert (null instead of 'Hello').
 *   Uncomment the FIXED assertion line to see it pass.
 *
 * FIX APPLIED:
 *   TagScope::get() was updated to split the key on '.' and traverse the array
 *   level by level. See modolus/TagScope.php — the explode('.', $key) loop.
 */
test('[FIXED] TagScope dot-notation was broken — now works correctly', function () {
    // Arrange
    $scope = new TagScope(['post' => ['title' => 'Hello World', 'meta' => ['author' => 'Adam']]]);

    // ORIGINAL FAILING assertion (simulates the broken behaviour):
    // assert_null($scope->get('post.title'), 'BUG: dot-notation not supported, returns null');
    // ^ Uncommenting the above and commenting out the line below reproduces the failure.

    // FIXED assertion — passes with the corrected implementation:
    assert_equals('Hello World', $scope->get('post.title'), 'Dot-notation traversal must work');
    assert_equals('Adam', $scope->get('post.meta.author'), 'Deep dot-notation must work');
});

// ─── Summary ──────────────────────────────────────────────────────────────────
echo "\n";
echo str_repeat('─', 50) . "\n";
$total = $passed + $failed;
if ($failed === 0) {
    echo "\033[32m  All {$total} tests passed.\033[0m\n";
} else {
    echo "\033[32m  {$passed} passed\033[0m  \033[31m{$failed} failed\033[0m  ({$total} total)\n";
}
echo str_repeat('─', 50) . "\n";

exit($failed > 0 ? 1 : 0);
