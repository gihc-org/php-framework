<?php
declare(strict_types=1);

use Modolus\DbConnection;
use Modolus\Declaration;
use Modolus\Signal;
use Modolus\SignalBus;
use Modolus\TagNode;
use Modolus\TagScope;
use Modolus\TagRenderer;

$decl  = new Declaration('blog');
$dbPath    = __DIR__ . '/../../../data/blog.sqlite';
$schema    = file_get_contents(__DIR__ . '/../../db/schema.sql');

// ─── Routes ───────────────────────────────────────────────────────────────────
$decl->route('/blog',         ['GET'], '', 'route.blog.list');
$decl->route('/blog/{slug}',  ['GET'], '', 'route.blog.post');

// ─── Pipeline: list all posts ─────────────────────────────────────────────────
$decl->stage('blog.list', function (Signal $signal, SignalBus $bus) use ($dbPath, $schema): Signal {
    if ($signal->getAttribute('route.signal') !== 'route.blog.list') {
        return $signal; // not our signal — pass through unchanged
    }

    $db    = new DbConnection($dbPath, $schema);
    $posts = $db->query('SELECT id, slug, title, body, created_at FROM posts ORDER BY created_at DESC');
    $db->close();

    $bus->emit('blog.list_viewed', ['count' => count($posts)]);

    return $signal
        ->withAttribute('template', __DIR__ . '/templates/list.html')
        ->withAttribute('scope', ['posts' => $posts]);
}, priority: 10);

// ─── Pipeline: single post ────────────────────────────────────────────────────
$decl->stage('blog.post', function (Signal $signal, SignalBus $bus) use ($dbPath, $schema): Signal {
    if ($signal->getAttribute('route.signal') !== 'route.blog.post') {
        return $signal;
    }

    $slug = $signal->getAttribute('route.params')['slug'] ?? '';
    $db   = new DbConnection($dbPath, $schema);
    $rows = $db->query('SELECT * FROM posts WHERE slug = ? LIMIT 1', [$slug]);
    $db->close();

    if (empty($rows)) {
        return $signal
            ->withAttribute('http.status', 404)
            ->withAttribute('raw_output', '<h1>Post Not Found</h1>');
    }

    $post = $rows[0];
    $bus->emit('blog.post_viewed', ['slug' => $slug, 'title' => $post['title']]);
    $bus->defer(fn() => null); // placeholder for async logging hook

    return $signal
        ->withAttribute('template', __DIR__ . '/templates/post.html')
        ->withAttribute('scope', ['post' => $post]);
}, priority: 10);

// ─── Tag: <blog:post-list>…</blog:post-list> ──────────────────────────────────
// Iterates over scope.posts and renders children with each post as scope.post
// This demonstrates nested tag composition: the template places <blog:post-card />
// inside <blog:post-list> and the list tag drives the loop.
$decl->tag('blog:post-list', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $posts = $scope->get('posts', []);
    if (empty($posts)) {
        return '<p class="no-posts">No posts yet.</p>';
    }
    $out = '<div class="post-list">';
    foreach ($posts as $post) {
        // Each iteration creates a child scope with the current post
        $childScope = $scope->with(['post' => $post]);
        // Render the children of <blog:post-list> (e.g. <blog:post-card />) with post scope
        $out .= $renderer->children($node, $childScope);
    }
    $out .= '</div>';
    return $out;
});

// ─── Tag: <blog:post-card /> ──────────────────────────────────────────────────
// Renders a single post preview card. Expects scope.post to be set.
// Typically used as a child of <blog:post-list>.
$decl->tag('blog:post-card', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $slug    = htmlspecialchars($scope->get('post.slug', ''), ENT_QUOTES);
    $title   = htmlspecialchars($scope->get('post.title', 'Untitled'), ENT_QUOTES);
    $date    = htmlspecialchars($scope->get('post.created_at', ''), ENT_QUOTES);
    $body    = $scope->get('post.body', '');
    $excerpt = htmlspecialchars(mb_substr($body, 0, 160), ENT_QUOTES);
    $short   = strlen($body) > 160 ? $excerpt . '…' : $excerpt;

    return <<<HTML
    <article class="post-card">
      <header>
        <h2 class="post-card-title">
          <a href="/blog/{$slug}">{$title}</a>
        </h2>
        <time class="post-card-date" datetime="{$date}">{$date}</time>
      </header>
      <p class="post-card-excerpt">{$short}</p>
      <a href="/blog/{$slug}" class="read-more">Read more →</a>
    </article>
    HTML;
});

// ─── Tag: <blog:post-detail /> ────────────────────────────────────────────────
// Renders full post. Expects scope.post.
$decl->tag('blog:post-detail', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $title = htmlspecialchars($scope->get('post.title', ''), ENT_QUOTES);
    $date  = htmlspecialchars($scope->get('post.created_at', ''), ENT_QUOTES);
    $body  = nl2br(htmlspecialchars($scope->get('post.body', ''), ENT_QUOTES));
    $back  = '<a href="/blog" class="back-link">← Back to blog</a>';

    return <<<HTML
    <article class="post-full">
      <header class="post-full-header">
        {$back}
        <h1 class="post-full-title">{$title}</h1>
        <time class="post-full-date" datetime="{$date}">{$date}</time>
      </header>
      <div class="post-full-body">{$body}</div>
      <footer class="post-full-footer">{$back}</footer>
    </article>
    HTML;
});

// ─── Tag: <blog:post-count /> ─────────────────────────────────────────────────
$decl->tag('blog:post-count', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $count = count($scope->get('posts', []));
    return "<span class=\"post-count\">{$count} post" . ($count !== 1 ? 's' : '') . '</span>';
});

// ─── Event listener: log post views (deferred / simulated async) ──────────────
$decl->on('blog.post_viewed', function (array $payload): void {
    // In a real system this might write to a views table or push to a queue.
    // Priority 80 = runs after main pipeline listeners but still within the request.
}, priority: 80);

return $decl;
