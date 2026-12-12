<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indexes for columns that page loads filter or join on and that had none (Postgres does
     * not index foreign keys on its own): the project board and calendar (documents by project
     * and type, child documents, task chains, categories), the shared props every page sends
     * (organization members, client access, usage counts, pending imports) and status meetings.
     *
     * @var array<string, list<list<string>>>
     */
    private array $indexes = [
        'documents' => [['project_id', 'type'], ['parent_id'], ['predecessor_id'], ['assignee_id']],
        'category_document' => [['document_id']],
        'organization_user' => [['organization_id']],
        'client_user' => [['user_id'], ['client_id']],
        'ai_usage_logs' => [['organization_id', 'type', 'created_at']],
        'pending_imports' => [['project_id']],
        'org_documents' => [['organization_id']],
        'organization_invitations' => [['organization_id']],
        'projects' => [['parent_id']],
        'tasks' => [['project_id'], ['document_id']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $columns) {
                    $blueprint->index($columns);
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $columns) {
                    $blueprint->dropIndex($columns);
                }
            });
        }
    }
};
