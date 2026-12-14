<?php

namespace Config;

use App\Filters\ApiAuth;
use App\Filters\ApiPermission;
use App\Filters\McpAuth;
use App\Filters\McpCors;
use App\Filters\McpRequestLog;
use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\Cors;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;
use CodeIgniter\Shield\Filters\SessionAuth;

class Filters extends BaseFilters
{
    /**
     * Configures aliases for Filter classes to
     * make reading things nicer and simpler.
     *
     * @var array<string, class-string|list<class-string>>
     *
     * [filter_name => classname]
     * or [filter_name => [classname1, classname2, ...]]
     */
    public array $aliases = [
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'cors'          => Cors::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,
        // Sessão web padrão do Shield (redireciona para /login se não autenticado).
        'session'       => SessionAuth::class,
        // Mesma checagem de sessão, mas responde com JSON 401/403 — usado pelas rotas api/v1/*.
        'apiauth'       => ApiAuth::class,
        'mcpauth'       => McpAuth::class,
        'mcpcors'       => McpCors::class,
        'mcplog'        => McpRequestLog::class,
        // Exige uma permissão do Shield e responde com JSON 403 (ex.: apipermission:documentacao.editar).
        'apipermission' => ApiPermission::class,
    ];

    /**
     * List of special required filters.
     *
     * The filters listed here are special. They are applied before and after
     * other kinds of filters, and always applied even if a route does not exist.
     *
     * Filters set by default provide framework functionality. If removed,
     * those functions will no longer work.
     *
     * @see https://codeigniter.com/user_guide/incoming/filters.html#provided-filters
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'forcehttps', // Force Global Secure Requests
            'pagecache',  // Web Page Caching
        ],
        'after' => [
            'pagecache',   // Web Page Caching
            'performance', // Performance Metrics
            'toolbar',     // Debug Toolbar
        ],
    ];

    /**
     * List of filter aliases that are always
     * applied before and after every request.
     *
     * @var array{
     *     before: array<string, array{except: list<string>|string}>|list<string>,
     *     after: array<string, array{except: list<string>|string}>|list<string>
     * }
     */
    public array $globals = [
        'before' => [
            'cors' => [
                'except' => [
                    'mcp',
                    'mcp/.well-known/*',
                    'oauth/*',
                    '.well-known/*',
                ],
            ],
            // 'honeypot',
            // 'csrf',
            // 'invalidchars',
        ],
        'after' => [
            // 'honeypot',
            // 'secureheaders',
        ],
    ];

    /**
     * List of filter aliases that works on a
     * particular HTTP method (GET, POST, etc.).
     *
     * Example:
     * 'POST' => ['foo', 'bar']
     *
     * If you use this, you should disable auto-routing because auto-routing
     * permits any HTTP method to access a controller. Accessing the controller
     * with a method you don't expect could bypass the filter.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * List of filter aliases that should run on any
     * before or after URI patterns.
     *
     * Example:
     * 'isLoggedIn' => ['before' => ['account/*', 'profiles/*']]
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [
        'mcpcors' => [
            'before' => ['mcp', 'mcp/.well-known/*', 'oauth/*', '.well-known/*'],
            'after'  => ['mcp', 'mcp/.well-known/*', 'oauth/*', '.well-known/*'],
        ],
        // Diagnóstico: registra pedidos/respostas do MCP e do OAuth em writable/logs/mcp-requests-*.log.
        'mcplog' => [
            'after' => ['mcp', 'mcp/*', 'oauth/*', '.well-known/*'],
        ],
    ];
}
