<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Refresh tokens do OAuth 2.1 do /mcp (só o hash é guardado). O Gemini pede
 * grant_type=refresh_token no registro dinâmico e renova o acesso por ele.
 */
class CreateMcpOAuthRefreshTokens extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'              => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'token_hash'      => ['type' => 'VARCHAR', 'constraint' => 64],
            'client_id'       => ['type' => 'VARCHAR', 'constraint' => 64],
            'usuario_id'      => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'scope'           => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => 'mcp'],
            'access_token_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'expires_at'      => ['type' => 'DATETIME'],
            'revoked_at'      => ['type' => 'DATETIME', 'null' => true],
            'created_at'      => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addKey(['client_id', 'usuario_id']);
        $this->forge->createTable('mcp_oauth_refresh_tokens', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcp_oauth_refresh_tokens', true);
    }
}
