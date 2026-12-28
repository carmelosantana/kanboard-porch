<?php

namespace Kanboard\Plugin\Porch\Schema;

use PDO;

/**
 * The tables, once for all three databases. Every statement can run twice, because two first requests can both start
 * at version zero.
 *
 * @param string $id the type of a generated key
 * @param string $long a text type that holds a whole page
 * @param string $end what follows the closing bracket
 */
function create_tables(PDO $pdo, string $id, string $long = 'TEXT', string $end = ''): void
{
    $owned = $end === '' ? '' : ', FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE';
    $project = 'project_id INTEGER NOT NULL' . ($end === '' ? ' REFERENCES projects(id) ON DELETE CASCADE' : ''); // MySQL ignores it beside a column
    $tables = [
        'porch_pages' => "id $id, $project, kind VARCHAR(24) NOT NULL, slug VARCHAR(63) NOT NULL UNIQUE, title VARCHAR(80) NOT NULL, intro TEXT NOT NULL,
            home VARCHAR(500) NOT NULL DEFAULT '', accent VARCHAR(7) NOT NULL DEFAULT '', indexed INTEGER NOT NULL DEFAULT 1, counts INTEGER NOT NULL DEFAULT 1, site_id INTEGER NULL,
            created_by INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, published_at INTEGER NULL, stopped_at INTEGER NULL" . $owned,
        // `held` is the host again once it is proven, so only one row can hold it. Removing the page or the project
        // leaves the row: a host that showed a page must never fall back to Kanboard's own login.
        'porch_domains' => "id $id, project_id INTEGER NOT NULL, page_id INTEGER NULL, host VARCHAR(253) NOT NULL, held VARCHAR(253) NULL UNIQUE, token CHAR(32) NOT NULL,
            created_by INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, proven_at INTEGER NULL, asked_at INTEGER NULL, found VARCHAR(8) NOT NULL DEFAULT '', points INTEGER NOT NULL DEFAULT 0, seen_at INTEGER NULL",
        'porch_cache' => "page_id INTEGER NOT NULL, place VARCHAR(190) NOT NULL, made_at INTEGER NOT NULL, answer $long NOT NULL, PRIMARY KEY (page_id, place)",
    ];
    foreach ($tables as $name => $columns) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($columns)$end");
    }
}

/** Index name => table and columns. @return array<string, array{string, string}> */
function indexes(): array
{
    return [
        'porch_pages_project' => ['porch_pages', 'project_id'],
        'porch_domains_page' => ['porch_domains', 'page_id'],
    ];
}
