<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use App\Filters\McpAuth;
use App\Filters\McpCors;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Router\RouteCollection;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class McpRotasTest extends CIUnitTestCase
{
    private const TOKEN = 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';

    protected function tearDown(): void
    {
        putenv('mcp.apiToken');
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        parent::tearDown();
    }

    public function testRotaMcpUsaFiltroMcpAuthENaoApiAuth(): void
    {
        $routes = new RouteCollection(service('locator'), config('Modules'), config('Routing'));
        require APPPATH . 'Config/Routes.php';

        $this->assertSame(['mcpauth'], (array) $routes->getRoutesOptions('mcp', 'POST')['filter']);
        $this->assertSame(['mcpauth'], (array) $routes->getRoutesOptions('mcp', 'DELETE')['filter']);
        $this->assertSame('\App\Controllers\V1\Mcp::handle', $routes->getRoutes('POST')['mcp']);
        $this->assertSame('\App\Controllers\V1\Mcp::notAllowed', $routes->getRoutes('DELETE')['mcp']);
    }

    private function request(?string $authorization, string $method = 'POST'): IncomingRequest
    {
        $request = service('incomingrequest', null, false);
        $request->setMethod($method);
        if ($authorization !== null) {
            $request->setHeader('Authorization', $authorization);
        }

        return $request;
    }

    public function testRotasOAuthSaoPublicas(): void
    {
        $routes = new RouteCollection(service('locator'), config('Modules'), config('Routing'));
        require APPPATH . 'Config/Routes.php';

        foreach (['oauth/register', 'oauth/authorize', 'oauth/token'] as $caminho) {
            $this->assertArrayNotHasKey('filter', $routes->getRoutesOptions($caminho, $caminho === 'oauth/authorize' ? 'GET' : 'POST'));
        }
        $this->assertArrayHasKey('.well-known/oauth-protected-resource', $routes->getRoutes('GET'));
        $this->assertArrayHasKey('.well-known/oauth-authorization-server', $routes->getRoutes('GET'));
        $this->assertArrayHasKey('.well-known/openid-configuration', $routes->getRoutes('GET'));
        $this->assertArrayHasKey('mcp/.well-known/oauth-protected-resource', $routes->getRoutes('GET'));
        $this->assertArrayHasKey('mcp/.well-known/oauth-authorization-server', $routes->getRoutes('GET'));
        $this->assertArrayHasKey('mcp/.well-known/openid-configuration', $routes->getRoutes('GET'));
        $this->assertArrayNotHasKey('filter', $routes->getRoutesOptions('mcp/.well-known/oauth-authorization-server', 'GET'));
    }

    public function testSemHeaderResponde401ComDescobertaOAuthSemIndexPhpECors(): void
    {
        putenv('mcp.apiToken');

        $res = (new McpAuth())->before($this->request(null));

        $this->assertSame(401, $res->getStatusCode());
        $www = $res->getHeaderLine('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata="', $www);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource', $www);
        $this->assertStringNotContainsString('index.php', $www);
        $this->assertStringContainsString('scope="mcp"', $www);
        $this->assertSame('*', $res->getHeaderLine('Access-Control-Allow-Origin'));

        $body = json_decode((string) $res->getBody(), true);
        $this->assertSame('2.0', $body['jsonrpc']);
        $this->assertSame(-32001, $body['error']['code']);
    }

    public function testTokenEstaticoCurtoDemaisNaoEhAceito(): void
    {
        putenv('mcp.apiToken=curto');

        $this->assertSame(401, (new McpAuth())->before($this->request('Bearer curto'))->getStatusCode());
    }

    public function testRejeitaTokenAusenteOuErrado(): void
    {
        putenv('mcp.apiToken=' . self::TOKEN);

        $this->assertSame(401, (new McpAuth())->before($this->request(null))->getStatusCode());
        $this->assertSame(401, (new McpAuth())->before($this->request('Basic ' . self::TOKEN))->getStatusCode());
    }

    public function testAceitaTokenCorreto(): void
    {
        putenv('mcp.apiToken=' . self::TOKEN);

        $this->assertNull((new McpAuth())->before($this->request('Bearer ' . self::TOKEN)));
    }

    public function testAceitaAuthorizationViaRedirectHttpAuthorization(): void
    {
        putenv('mcp.apiToken=' . self::TOKEN);
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;

        $this->assertNull((new McpAuth())->before($this->request(null)));
    }

    public function testMcpCorsRespondePreflight204ComHeadersNecessarios(): void
    {
        $res = (new McpCors())->before($this->request(null, 'OPTIONS'));

        $this->assertNotNull($res);
        $this->assertSame(204, $res->getStatusCode());
        $this->assertSame('*', $res->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('Authorization', $res->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertStringContainsString('MCP-Protocol-Version', $res->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertStringContainsString('DELETE', $res->getHeaderLine('Access-Control-Allow-Methods'));
    }

    public function testFiltrosAplicamMcpCorsEmVezDoCorsRestritoDoSpa(): void
    {
        $filters = config('Filters');

        $this->assertContains('mcp', $filters->globals['before']['cors']['except']);
        $this->assertContains('oauth/*', $filters->globals['before']['cors']['except']);
        $this->assertContains('.well-known/*', $filters->globals['before']['cors']['except']);
        $this->assertArrayHasKey('mcpcors', $filters->filters);
    }
}
