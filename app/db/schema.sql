CREATE TABLE IF NOT EXISTS posts (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    slug       TEXT    NOT NULL UNIQUE,
    title      TEXT    NOT NULL,
    body       TEXT    NOT NULL,
    created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

INSERT OR IGNORE INTO posts (slug, title, body, created_at) VALUES
    ('hello-world',
     'Hello, World',
     'This is my first post. I''m Adam — a developer who enjoys building things from scratch. There is something deeply satisfying about understanding a system at its lowest level before adding abstraction. This blog will document that journey.',
     '2026-03-15 10:00:00'),
    ('on-constraints',
     'On Constraints as Creative Force',
     'The best designs I''ve produced came from tight constraints. A limited API surface forces clarity. A strict line count forces you to delete the unimportant. This post explores how artificial limits sharpen thinking and produce more elegant solutions.',
     '2026-03-22 14:30:00'),
    ('signal-pipe-architecture',
     'Designing the Signal-Pipe Architecture',
     'I spent a week designing a framework that deliberately avoids every pattern I know. No MVC. No repositories. No controllers. What emerged was something I call Signal-Pipe: requests become signals, modules become listeners, templates become ASTs. Here''s how it works.',
     '2026-04-01 09:15:00');
