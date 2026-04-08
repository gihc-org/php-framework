<?php
declare(strict_types=1);

use Modolus\Declaration;
use Modolus\TagNode;
use Modolus\TagScope;
use Modolus\TagRenderer;

$decl = new Declaration('layout');

// The layout module has no routes and no pipeline stages.
// It exists solely to register the shared structural tags used by all templates.

// ─── <layout:page title="…"> … </layout:page> ────────────────────────────────
// Root template wrapper. Renders the full HTML document.
// Children are rendered into the <main> element.
// The title attribute supports {{ scope.key }} interpolation.
$decl->tag('layout:page', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $rawTitle = $node->attrs['title'] ?? 'Modolus';
    $title    = htmlspecialchars($renderer->interpolate($rawTitle, $scope), ENT_QUOTES);
    $body     = $renderer->children($node, $scope);

    return <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="UTF-8" />
      <meta name="viewport" content="width=device-width, initial-scale=1.0" />
      <title>{$title}</title>
      <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', system-ui, sans-serif; background: #0f0f0f; color: #e8e8e8; line-height: 1.7; }
        a { color: #7dd3fc; text-decoration: none; }
        a:hover { text-decoration: underline; }
        nav { background: #1a1a2e; padding: 1rem 2rem; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #2d2d44; }
        nav .brand { font-weight: 700; font-size: 1.1rem; color: #e8e8e8; }
        nav ul { list-style: none; display: flex; gap: 2rem; }
        nav ul a { color: #a0a0b0; font-size: 0.95rem; }
        nav ul a:hover { color: #e8e8e8; text-decoration: none; }
        main { max-width: 860px; margin: 0 auto; padding: 3rem 1.5rem; }
        footer { text-align: center; padding: 2rem; color: #555; font-size: 0.85rem; border-top: 1px solid #1e1e30; margin-top: 4rem; }
        .hero { padding: 5rem 1.5rem; text-align: center; background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%); border-bottom: 1px solid #2d2d44; }
        .hero-name { font-size: 3rem; font-weight: 800; margin-bottom: 0.5rem; }
        .hero-tagline { font-size: 1.3rem; color: #a0b0c0; margin-bottom: 0.5rem; }
        .hero-location { color: #6b7280; margin-bottom: 1.5rem; }
        .btn { display: inline-block; padding: 0.65rem 1.5rem; border-radius: 6px; font-weight: 600; transition: opacity 0.2s; }
        .btn-primary { background: #3b82f6; color: #fff; }
        .btn-primary:hover { opacity: 0.85; text-decoration: none; }
        .main-content { display: grid; grid-template-columns: 1fr 1fr; gap: 2rem; margin-top: 2rem; }
        @media (max-width: 640px) { .main-content { grid-template-columns: 1fr; } .hero-name { font-size: 2rem; } }
        .about, .skills { background: #1a1a2e; border: 1px solid #2d2d44; border-radius: 10px; padding: 1.5rem; }
        .about h2, .skills h2 { font-size: 1.2rem; margin-bottom: 1rem; color: #7dd3fc; }
        .about p { color: #c0c8d8; font-size: 0.95rem; margin-bottom: 0.7rem; }
        .skill-list { list-style: none; }
        .skill-item { display: flex; align-items: center; gap: 0.75rem; margin-bottom: 0.6rem; }
        .skill-name { width: 100px; font-size: 0.9rem; color: #c0c8d8; flex-shrink: 0; }
        .skill-bar { flex: 1; height: 6px; background: #2d3748; border-radius: 3px; overflow: hidden; }
        .skill-fill { height: 100%; background: #3b82f6; border-radius: 3px; }
        .skill-pct { font-size: 0.8rem; color: #6b7280; width: 35px; text-align: right; }
        .blog-intro { color: #8899aa; margin-bottom: 2rem; }
        .post-list { display: flex; flex-direction: column; gap: 1.5rem; }
        .post-card { background: #1a1a2e; border: 1px solid #2d2d44; border-radius: 10px; padding: 1.5rem; transition: border-color 0.2s; }
        .post-card:hover { border-color: #3b82f6; }
        .post-card-title { font-size: 1.3rem; margin-bottom: 0.25rem; }
        .post-card-title a { color: #e8e8e8; }
        .post-card-date { font-size: 0.8rem; color: #6b7280; display: block; margin-bottom: 0.75rem; }
        .post-card-excerpt { color: #9aa5b4; font-size: 0.95rem; margin-bottom: 0.75rem; }
        .read-more { font-size: 0.85rem; color: #7dd3fc; }
        .post-full { max-width: 680px; }
        .back-link { font-size: 0.85rem; color: #7dd3fc; display: inline-block; margin-bottom: 1.5rem; }
        .post-full-title { font-size: 2rem; font-weight: 700; margin-bottom: 0.5rem; }
        .post-full-date { font-size: 0.85rem; color: #6b7280; display: block; margin-bottom: 2rem; }
        .post-full-body { color: #c8d0dc; line-height: 1.8; font-size: 1.05rem; }
        .post-full-footer { margin-top: 2.5rem; padding-top: 1.5rem; border-top: 1px solid #2d2d44; }
        .blog-list-section h1 { font-size: 2rem; margin-bottom: 0.5rem; }
        .post-count { color: #6b7280; font-size: 0.9rem; }
        section { margin-bottom: 1rem; }
        h1 { font-size: 1.8rem; margin-bottom: 0.75rem; }
        h2 { font-size: 1.3rem; margin-bottom: 0.5rem; }
      </style>
    </head>
    <body>
      <nav>
        <span class="brand">Adam Nowak</span>
        <ul>
          <li><a href="/">Home</a></li>
          <li><a href="/blog">Blog</a></li>
        </ul>
      </nav>
      <main>{$body}</main>
      <footer>Built with Modolus — a signal-pipe framework in pure PHP.</footer>
    </body>
    </html>
    HTML;
});

// ─── <layout:section class="…"> … </layout:section> ──────────────────────────
$decl->tag('layout:section', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $class = htmlspecialchars($node->attrs['class'] ?? '', ENT_QUOTES);
    $inner = $renderer->children($node, $scope);
    $cls   = $class ? " class=\"{$class}\"" : '';
    return "<section{$cls}>{$inner}</section>";
});

// ─── <layout:heading level="2"> … </layout:heading> ──────────────────────────
$decl->tag('layout:heading', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $level = (int) ($node->attrs['level'] ?? 2);
    $level = max(1, min(6, $level));
    $inner = $renderer->children($node, $scope);
    return "<h{$level}>{$inner}</h{$level}>";
});

return $decl;
