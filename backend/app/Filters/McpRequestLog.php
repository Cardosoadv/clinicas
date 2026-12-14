<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Registro de diagnóstico das requisições ao MCP, ao OAuth e à descoberta
 * (.well-known) em writable/logs/mcp-requests-AAAA-MM-DD.log, independente do
 * threshold do Logger. Serve para ver exatamente o que clientes como o Gemini
 * pedem e o que recebem. Segredos (senha, code, tokens, client_secret) são mascarados.
 */
class McpRequestLog implements FilterInterface
{
    private const MAX = 1500;

    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): void
    {
        self::registrar($request, $response);
    }

    /** Também chamado por filtros que respondem antes do controller (401 do McpAuth, preflight do McpCors). */
    public static function registrar(RequestInterface $request, ResponseInterface $response): void
    {
        try {
            $linha = [
                'ts'       => date('c'),
                'ip'       => $request->getIPAddress(),
                'method'   => strtoupper($request->getMethod()),
                'uri'      => self::mascarar((string) $request->getUri()->getPath() . (($q = $request->getUri()->getQuery()) !== '' ? '?' . $q : '')),
                'ua'       => $request->getHeaderLine('User-Agent'),
                'req_ct'   => $request->getHeaderLine('Content-Type'),
                'accept'   => $request->getHeaderLine('Accept'),
                'mcp_ver'  => $request->getHeaderLine('MCP-Protocol-Version'),
                'auth'     => $request->getHeaderLine('Authorization') !== '' ? strtok($request->getHeaderLine('Authorization'), ' ') . ' ***' : '',
                'req_body' => self::mascarar(mb_substr((string) $request->getBody(), 0, self::MAX)),
                'status'   => $response->getStatusCode(),
                'res_ct'   => $response->getHeaderLine('Content-Type'),
                'location' => self::mascarar($response->getHeaderLine('Location')),
                'res_body' => self::mascarar(mb_substr((string) $response->getBody(), 0, self::MAX)),
            ];

            @file_put_contents(
                WRITEPATH . 'logs/mcp-requests-' . date('Y-m-d') . '.log',
                json_encode($linha, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable $e) {
            // Diagnóstico nunca pode derrubar a requisição.
        }
    }

    /** Mascara valores sensíveis em JSON, form-urlencoded e query strings. */
    public static function mascarar(string $texto): string
    {
        $chaves = 'password|code|code_verifier|access_token|refresh_token|client_secret|token';
        $texto  = preg_replace('/("(?:' . $chaves . ')"\s*:\s*")[^"]*(")/i', '$1***$2', $texto) ?? $texto;

        return preg_replace('/((?:^|[?&])(?:' . $chaves . ')=)[^&\s"]*/i', '$1***', $texto) ?? $texto;
    }
}
