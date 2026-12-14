<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use App\Database\Migrations\CreateMcpOAuthRefreshTokens;
use App\Database\Migrations\CreateMcpOAuthTables;
use App\Libraries\Mcp\OAuthSupport;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;

/**
 * Teste ponta a ponta do fluxo OAuth 2.1 + MCP (descoberta, CORS,
 * registro dinâmico RFC 7591, login/consentimento, troca PKCE e chamada /mcp).
 *
 * @internal
 */
final class McpOAuthFlowTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate   = true;
    protected $namespace = ['CodeIgniter\Settings', 'CodeIgniter\Shield'];
    protected $refresh   = true;

    protected function setUp(): void
    {
        parent::setUp();
        service('cache')->clean();

        require_once APPPATH . 'Database/Migrations/2026-11-16-100000_CreateMcpOAuthTables.php';
        $forge = Database::forge($this->db);
        (new CreateMcpOAuthTables($forge))->down();
        (new CreateMcpOAuthTables($forge))->up();

        require_once APPPATH . 'Database/Migrations/2026-12-14-180000_CreateMcpOAuthRefreshTokens.php';
        (new CreateMcpOAuthRefreshTokens($forge))->down();
        (new CreateMcpOAuthRefreshTokens($forge))->up();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        parent::tearDown();
    }

    private function criarUsuario(string $email = 'vet@clinica.test', string $senha = 'SenhaForte!2026'): User
    {
        $users = auth()->getProvider();
        $user  = new User([
            'username' => 'vet_teste',
            'email'    => $email,
            'password' => $senha,
            'active'   => 1,
        ]);
        $users->save($user);

        return $users->findById($users->getInsertID());
    }

    public function testDescobertaOAuthNaoContemIndexPhpEIncluiCors(): void
    {
        $resResource = $this->get('.well-known/oauth-protected-resource');
        $resResource->assertStatus(200);
        $this->assertSame('*', $resResource->response()->getHeaderLine('Access-Control-Allow-Origin'));

        $resource = json_decode((string) $resResource->response()->getBody(), true);
        $this->assertStringEndsWith('/mcp', $resource['resource']);
        $this->assertStringNotContainsString('index.php', $resource['resource']);
        $this->assertStringNotContainsString('index.php', $resource['authorization_servers'][0]);

        $resServer = $this->get('.well-known/oauth-authorization-server');
        $resServer->assertStatus(200);
        $this->assertSame('*', $resServer->response()->getHeaderLine('Access-Control-Allow-Origin'));

        $server = json_decode((string) $resServer->response()->getBody(), true);
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'registration_endpoint'] as $campo) {
            $this->assertStringNotContainsString('index.php', $server[$campo], "Campo {$campo} não pode conter index.php");
        }
        $this->assertSame($resource['authorization_servers'][0], $server['issuer']);
        $this->assertSame(['query'], $server['response_modes_supported']);
    }

    /**
     * O Gemini acrescenta /.well-known/... à URL do MCP. Se ali vier o HTML do
     * SPA (200), ele recusa o servidor com "Verifique o URL e tente de novo".
     */
    public function testDescobertaOAuthSobAUrlDoMcpRespondeJson(): void
    {
        $issuer = json_decode((string) $this->get('.well-known/oauth-authorization-server')->response()->getBody(), true)['issuer'];

        foreach (['oauth-authorization-server', 'openid-configuration'] as $doc) {
            $res = $this->get('mcp/.well-known/' . $doc);
            $res->assertStatus(200);
            $this->assertStringContainsString('application/json', $res->response()->getHeaderLine('Content-Type'));
            $this->assertSame('*', $res->response()->getHeaderLine('Access-Control-Allow-Origin'));

            $meta = json_decode((string) $res->response()->getBody(), true);
            $this->assertSame($issuer, $meta['issuer']);
            $this->assertContains('code', $meta['response_types_supported']);
            $this->assertArrayHasKey('registration_endpoint', $meta);
        }

        $res = $this->get('mcp/.well-known/oauth-protected-resource');
        $res->assertStatus(200);
        $this->assertStringEndsWith('/mcp', json_decode((string) $res->response()->getBody(), true)['resource']);
    }

    /**
     * O Gemini busca <issuer>/.well-known/oauth-authorization-server/<caminho do issuer>.
     * Como no financas (que conecta), essa variante responde 404 em JSON; a sem sufixo continua 200.
     */
    public function testMetadadosDoAsComSufixoRespondem404Json(): void
    {
        foreach (['oauth-authorization-server/biacardoso', 'openid-configuration/biacardoso', 'oauth-authorization-server/biacardoso/mcp'] as $caminho) {
            $res = $this->get('.well-known/' . $caminho);
            $res->assertStatus(404);
            $this->assertStringContainsString('application/json', $res->response()->getHeaderLine('Content-Type'));
            $this->assertSame([], json_decode((string) $res->response()->getBody(), true));
        }

        $this->get('.well-known/oauth-authorization-server')->assertStatus(200);
        $this->get('.well-known/openid-configuration')->assertStatus(200);
        $this->get('.well-known/oauth-protected-resource/biacardoso/mcp')->assertStatus(200);
    }

    public function testPreflightOptionsNoMcpLiberaHeadersDoProtocolo(): void
    {
        $res = $this->withHeaders([
            'Origin'                         => 'https://claude.ai',
            'Access-Control-Request-Method'  => 'POST',
            'Access-Control-Request-Headers' => 'authorization, content-type, mcp-protocol-version',
        ])->call('options', 'mcp');

        $res->assertStatus(204);
        $this->assertSame('*', $res->response()->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('Authorization', $res->response()->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertStringContainsString('MCP-Protocol-Version', $res->response()->getHeaderLine('Access-Control-Allow-Headers'));
    }

    public function testFluxoCompletoOAuth21EChamadaMcp(): void
    {
        $email = 'vet@clinica.test';
        $senha = 'SenhaForte!2026';
        $this->criarUsuario($email, $senha);

        // 1. Registro dinâmico (RFC 7591) — cliente confidencial
        $redirectUri = 'https://claude.ai/api/mcp/auth_callback';
        $regRes      = $this->withBodyFormat('json')->post('oauth/register', [
            'client_name'                => 'Claude',
            'redirect_uris'              => [$redirectUri],
            'token_endpoint_auth_method' => 'client_secret_post',
        ]);
        $regRes->assertStatus(201);
        $client = json_decode((string) $regRes->response()->getBody(), true);
        $this->assertNotEmpty($client['client_id']);
        $this->assertNotEmpty($client['client_secret']);
        $this->assertSame(0, $client['client_secret_expires_at']);
        $this->assertSame('Claude', $client['client_name']);

        // 2. Tela de autorização — action do form não pode ter index.php
        $verifier  = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        $challenge = OAuthSupport::pkceChallenge($verifier);
        $state     = 'estado-aleatorio-123';

        $authGet = $this->get('oauth/authorize?' . http_build_query([
            'client_id'             => $client['client_id'],
            'redirect_uri'          => $redirectUri,
            'response_type'         => 'code',
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
        ]));
        $authGet->assertStatus(200);
        $html = html_entity_decode((string) $authGet->response()->getBody(), ENT_QUOTES | ENT_HTML5);
        $this->assertStringNotContainsString('index.php', $html);
        $this->assertStringContainsString('action="http://example.com/oauth/authorize"', $html);

        // 3. Consentimento com credenciais válidas -> redirect com code + state
        $consentRes = $this->post('oauth/authorize', [
            'client_id'             => $client['client_id'],
            'redirect_uri'          => $redirectUri,
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'email'                 => $email,
            'password'              => $senha,
            'decisao'               => 'permitir',
        ]);
        $consentRes->assertStatus(302);
        $location = $consentRes->response()->getHeaderLine('Location');
        $this->assertStringStartsWith($redirectUri . '?', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state'] ?? null);
        $this->assertNotEmpty($query['code'] ?? '');

        // 4. Troca do código por access_token validando PKCE
        $tokenRes = $this->post('oauth/token', [
            'grant_type'    => 'authorization_code',
            'code'          => $query['code'],
            'redirect_uri'  => $redirectUri,
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'code_verifier' => $verifier,
        ]);
        $tokenRes->assertStatus(200);
        $tokenData = json_decode((string) $tokenRes->response()->getBody(), true);
        $this->assertSame('Bearer', $tokenData['token_type']);
        $this->assertSame('mcp', $tokenData['scope']);
        $this->assertGreaterThan(0, $tokenData['expires_in']);
        $this->assertNotEmpty($tokenData['access_token']);

        // Reuso do mesmo código deve falhar (uso único)
        $reusoRes = $this->post('oauth/token', [
            'grant_type'    => 'authorization_code',
            'code'          => $query['code'],
            'redirect_uri'  => $redirectUri,
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'code_verifier' => $verifier,
        ]);
        $reusoRes->assertStatus(400);
        $this->assertSame('invalid_grant', json_decode((string) $reusoRes->response()->getBody(), true)['error']);

        // 5. Chamadas MCP autenticadas com o token emitido
        $initRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $tokenData['access_token'],
        ])->withBodyFormat('json')->post('mcp', [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'initialize',
            'params'  => ['protocolVersion' => '2025-06-18'],
        ]);
        $initRes->assertStatus(200);
        $this->assertSame('*', $initRes->response()->getHeaderLine('Access-Control-Allow-Origin'));
        $initBody = json_decode((string) $initRes->response()->getBody(), true);
        $this->assertSame('2025-06-18', $initBody['result']['protocolVersion']);

        $toolsRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $tokenData['access_token'],
        ])->withBodyFormat('json')->post('mcp', [
            'jsonrpc' => '2.0',
            'id'      => 2,
            'method'  => 'tools/list',
        ]);
        $toolsRes->assertStatus(200);
        $toolsBody = json_decode((string) $toolsRes->response()->getBody(), true);
        $this->assertCount(6, $toolsBody['result']['tools']);

        // 5b. Refresh token: novo access token, mesmo refresh token (sem rotação), antigo deixa de valer
        $this->assertNotEmpty($tokenData['refresh_token']);
        $refreshRes = $this->post('oauth/token', [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $tokenData['refresh_token'],
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
        ]);
        $refreshRes->assertStatus(200);
        $novo = json_decode((string) $refreshRes->response()->getBody(), true);
        $this->assertNotSame($tokenData['access_token'], $novo['access_token']);
        $this->assertSame($tokenData['refresh_token'], $novo['refresh_token']);

        $comAntigo = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenData['access_token']])
            ->withBodyFormat('json')->post('mcp', ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'ping']);
        $comAntigo->assertStatus(401);

        $semSegredo = $this->post('oauth/token', [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $tokenData['refresh_token'],
            'client_id'     => $client['client_id'],
        ]);
        $semSegredo->assertStatus(401);

        $tokenData = $novo;

        // 6. DELETE /mcp autenticado retorna 405 (sem sessão stateful)
        $delRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $tokenData['access_token'],
        ])->delete('mcp');
        $delRes->assertStatus(405);

        // 7. Revogação RFC 7009 invalida o token para chamadas futuras
        $revokeRes = $this->post('oauth/revoke', ['token' => $tokenData['access_token']]);
        $revokeRes->assertStatus(200);

        $posRevogacao = $this->withHeaders([
            'Authorization' => 'Bearer ' . $tokenData['access_token'],
        ])->withBodyFormat('json')->post('mcp', [
            'jsonrpc' => '2.0',
            'id'      => 3,
            'method'  => 'ping',
        ]);
        $posRevogacao->assertStatus(401);
    }

    public function testRegistroClientePublicoOmiteClientSecretENomeVazio(): void
    {
        $res = $this->withBodyFormat('json')->post('oauth/register', [
            'redirect_uris'              => ['http://localhost:5555/callback'],
            'token_endpoint_auth_method' => 'none',
        ]);

        $res->assertStatus(201);
        $data = json_decode((string) $res->response()->getBody(), true);
        $this->assertArrayNotHasKey('client_secret', $data);
        $this->assertArrayNotHasKey('client_secret_expires_at', $data);
        $this->assertArrayNotHasKey('client_name', $data);
        $this->assertSame('none', $data['token_endpoint_auth_method']);
    }

    /** Registro como o Gemini faz: 6 redirect URIs, client_secret_post e refresh_token. */
    public function testRegistroNoFormatoDoGeminiDevolveRefreshToken(): void
    {
        $uris = [];
        foreach (['r', 'a'] as $p) {
            foreach (['oauth-redirect-sandbox', 'oauth-redirect-test', 'oauth-redirect'] as $h) {
                $uris[] = "https://{$h}.googleusercontent.com/{$p}/user_bound_custom-mcp-123";
            }
        }

        $res = $this->withBodyFormat('json')->post('oauth/register', [
            'client_name'                => 'Google',
            'redirect_uris'              => $uris,
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'client_secret_post',
        ]);

        $res->assertStatus(201);
        $data = json_decode((string) $res->response()->getBody(), true);
        $this->assertSame(['authorization_code', 'refresh_token'], $data['grant_types']);
        $this->assertCount(6, $data['redirect_uris']);
        $this->assertNotEmpty($data['client_secret']);

        $meta = json_decode((string) $this->get('.well-known/oauth-authorization-server')->response()->getBody(), true);
        $this->assertContains('refresh_token', $meta['grant_types_supported']);
    }
}
