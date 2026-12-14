<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/** Refresh tokens OAuth do /mcp (guarda só o hash). */
class McpOAuthRefreshTokenModel extends Model
{
    protected $table         = 'mcp_oauth_refresh_tokens';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['token_hash', 'client_id', 'usuario_id', 'scope', 'access_token_id', 'expires_at', 'revoked_at', 'created_at'];
    protected $useTimestamps = false;

    public function buscarPorToken(string $raw): ?array
    {
        return $raw === '' ? null : ($this->where('token_hash', hash('sha256', $raw))->first() ?: null);
    }
}
