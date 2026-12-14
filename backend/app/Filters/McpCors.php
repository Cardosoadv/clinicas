<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * CORS aberto para os endpoints MCP e OAuth 2.1 (sem cookie de sessão,
 * autenticados por Bearer token).
 *
 * O filtro global `cors` da API REST restringe origens ao frontend React e não
 * libera `Authorization`, `MCP-Protocol-Version` nem `Mcp-Session-Id`; clientes
 * MCP externos (Claude, Gemini, MCP Inspector) precisam desses headers liberados.
 */
class McpCors implements FilterInterface
{
    public const ALLOW_METHODS  = 'POST, GET, DELETE, OPTIONS';
    public const ALLOW_HEADERS  = 'Content-Type, Authorization, Accept, Mcp-Session-Id, MCP-Protocol-Version';
    public const EXPOSE_HEADERS = 'WWW-Authenticate, Mcp-Session-Id, MCP-Protocol-Version';

    public function before(RequestInterface $request, $arguments = null)
    {
        $response = self::applyHeaders(service('response'));

        if (strtoupper($request->getMethod()) === 'OPTIONS') {
            $response->setStatusCode(204)->setBody('');
            McpRequestLog::registrar($request, $response);

            return $response;
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): ResponseInterface
    {
        return self::applyHeaders($response);
    }

    public static function applyHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->setHeader('Access-Control-Allow-Origin', '*')
            ->setHeader('Access-Control-Allow-Methods', self::ALLOW_METHODS)
            ->setHeader('Access-Control-Allow-Headers', self::ALLOW_HEADERS)
            ->setHeader('Access-Control-Expose-Headers', self::EXPOSE_HEADERS)
            ->setHeader('Access-Control-Max-Age', '7200');
    }
}
