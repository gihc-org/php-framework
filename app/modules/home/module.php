<?php
declare(strict_types=1);

use Modolus\Declaration;
use Modolus\Signal;
use Modolus\SignalBus;
use Modolus\TagNode;
use Modolus\TagScope;
use Modolus\TagRenderer;

$decl = new Declaration('home');

// ─── Route ───────────────────────────────────────────────────────────────────
$decl->route('/', ['GET'], '', 'route.home.index');

// ─── Pipeline Stage ──────────────────────────────────────────────────────────
$decl->stage('home.build', function (Signal $signal, SignalBus $bus): Signal {
    $bus->emit('home.viewed', ['path' => $signal->path]);

    return $signal
        ->withAttribute('template', __DIR__ . '/templates/home.html')
        ->withAttribute('scope', [
            'developer' => [
                'name'     => 'Adam Nowak',
                'tagline'  => 'I build things from scratch.',
                'location' => 'Warsaw, Poland',
                'email'    => 'adam@example.dev',
                'github'   => 'github.com/adamnowak',
            ],
            'skills' => [
                ['name' => 'PHP',        'level' => 90],
                ['name' => 'Go',         'level' => 75],
                ['name' => 'PostgreSQL', 'level' => 80],
                ['name' => 'Linux',      'level' => 85],
                ['name' => 'TypeScript', 'level' => 70],
            ],
        ]);
}, priority: 10);

// ─── Tag Handlers ─────────────────────────────────────────────────────────────

// <home:hero />  — full-width intro section
$decl->tag('home:hero', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $name    = $scope->get('developer.name', 'Developer');
    $tagline = $scope->get('developer.tagline', '');
    $loc     = $scope->get('developer.location', '');
    return <<<HTML
    <section class="hero">
      <div class="hero-inner">
        <h1 class="hero-name">{$name}</h1>
        <p class="hero-tagline">{$tagline}</p>
        <p class="hero-location">📍 {$loc}</p>
        <div class="hero-links">
          <a href="/blog" class="btn btn-primary">Read my blog →</a>
        </div>
      </div>
    </section>
    HTML;
});

// <home:skills />  — skill bar list
$decl->tag('home:skills', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $skills = $scope->get('skills', []);
    $items  = '';
    foreach ($skills as $skill) {
        $name  = htmlspecialchars($skill['name'] ?? '', ENT_QUOTES);
        $level = (int) ($skill['level'] ?? 0);
        $items .= <<<HTML
        <li class="skill-item">
          <span class="skill-name">{$name}</span>
          <div class="skill-bar"><div class="skill-fill" style="width:{$level}%"></div></div>
          <span class="skill-pct">{$level}%</span>
        </li>
        HTML;
    }
    return <<<HTML
    <section class="skills">
      <h2>Skills</h2>
      <ul class="skill-list">{$items}</ul>
    </section>
    HTML;
});

// <home:about />  — short bio card
$decl->tag('home:about', function (TagNode $node, TagScope $scope, TagRenderer $renderer): string {
    $github = htmlspecialchars($scope->get('developer.github', ''), ENT_QUOTES);
    $email  = htmlspecialchars($scope->get('developer.email', ''), ENT_QUOTES);
    return <<<HTML
    <section class="about">
      <h2>About Me</h2>
      <p>
        I am a software developer who believes in understanding systems at their
        foundations before adding abstraction. I work primarily in PHP and Go,
        with a strong interest in system design and minimal tooling.
      </p>
      <p>
        When I am not writing code I am reading about programming language theory,
        hiking, or making terrible coffee.
      </p>
      <p>
        <a href="https://{$github}">GitHub</a> ·
        <a href="mailto:{$email}">Email</a>
      </p>
    </section>
    HTML;
});

return $decl;
