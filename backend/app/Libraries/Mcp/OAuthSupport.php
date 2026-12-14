<?php

declare(strict_types=1);

namespace App\Libraries\Mcp;

use CodeIgniter\HTTP\RequestInterface;

/** Funções puras do fluxo OAuth 2.1 do MCP (PKCE, redirect_uri, URLs). */
final class OAuthSupport
{
    public const SCOPE = 'mcp';

    /** Tempo de vida do código de autorização, em segundos. */
    public const CODE_TTL = 300;

    /** Validade do refresh token, em segundos; renovada a cada uso (sem rotação, como pede o Gemini). */
    public const REFRESH_TTL = 365 * 86400;

    /** Grants aceitos pelo Authorization Server. */
    public const GRANT_TYPES = ['authorization_code', 'refresh_token'];

    /** Challenge PKCE S256 de um code_verifier (RFC 7636). */
    public static function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** Exige https, exceto em loopback (clientes locais / testes). */
    public static function redirectUriPermitida(string $uri): bool
    {
        $partes = parse_url($uri);
        if ($partes === false || empty($partes['scheme']) || empty($partes['host']) || isset($partes['fragment'])) {
            return false;
        }

        if ($partes['scheme'] === 'https') {
            return true;
        }

        return $partes['scheme'] === 'http' && in_array($partes['host'], ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }

    /**
     * PKCE é obrigatório para clientes públicos (sem segredo); clientes confidenciais podem dispensá-lo.
     *
     * @return string|null Mensagem de erro ou null se válido.
     */
    public static function validarPkce(bool $clienteConfidencial, string $challenge, string $method): ?string
    {
        if ($challenge === '') {
            return $clienteConfidencial ? null : 'PKCE (code_challenge com method S256) é obrigatório para clientes públicos.';
        }

        return strtoupper($method) === 'S256' ? null : 'Apenas code_challenge_method=S256 é suportado.';
    }

    /**
     * URL base pública da aplicação (sem index.php e sem barra final).
     * Usa base_url() em vez de site_url() para nunca incluir /index.php mesmo
     * se app.indexPage estiver definido no .env do servidor.
     */
    public static function baseUrl(string $path = ''): string
    {
        $base = rtrim(base_url(), '/');

        return $path === '' ? $base : $base . '/' . ltrim($path, '/');
    }

    /** URL de metadados do recurso protegido (RFC 9728), anunciada no WWW-Authenticate. */
    public static function metadataUrl(): string
    {
        return self::baseUrl('.well-known/oauth-protected-resource');
    }

    /**
     * Lê o header Authorization com fallback para variáveis CGI/FastCGI e
     * redirects internos do Apache (HTTP_AUTHORIZATION / REDIRECT_HTTP_AUTHORIZATION).
     */
    public static function authorizationHeader(RequestInterface $request): string
    {
        $header = $request->getHeaderLine('Authorization');
        if ($header !== '') {
            return $header;
        }

        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
                return $_SERVER[$key];
            }
        }

        return '';
    }
}
