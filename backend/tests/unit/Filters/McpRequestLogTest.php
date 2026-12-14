<?php

declare(strict_types=1);

namespace Tests\Unit\Filters;

use App\Filters\McpAuth;
use App\Filters\McpRequestLog;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class McpRequestLogTest extends CIUnitTestCase
{
    public function testMascaraSegredosEmJsonFormEQuery(): void
    {
        $json = McpRequestLog::mascarar('{"client_id":"abc","client_secret":"s3gr3d0","refresh_token":"rt"}');
        $this->assertStringContainsString('"client_id":"abc"', $json);
        $this->assertStringNotContainsString('s3gr3d0', $json);
        $this->assertStringNotContainsString('"rt"', $json);

        $form = McpRequestLog::mascarar('grant_type=authorization_code&code=XYZ&code_verifier=VER&client_id=abc');
        $this->assertSame('grant_type=authorization_code&code=***&code_verifier=***&client_id=abc', $form);

        $loc = McpRequestLog::mascarar('https://x.test/cb?code=XYZ&state=ok');
        $this->assertSame('https://x.test/cb?code=***&state=ok', $loc);
    }

    public function testRespostas401DoMcpSaoRegistradas(): void
    {
        $arquivo = WRITEPATH . 'logs/mcp-requests-' . date('Y-m-d') . '.log';
        @unlink($arquivo);

        $request = service('incomingrequest', null, false);
        $request->setMethod('POST');
        $request->setHeader('User-Agent', 'Google-Test');
        (new McpAuth())->before($request);

        $this->assertFileExists($arquivo);
        $linha = json_decode((string) file_get_contents($arquivo), true);
        $this->assertSame(401, $linha['status']);
        $this->assertSame('Google-Test', $linha['ua']);
        @unlink($arquivo);
    }
}
