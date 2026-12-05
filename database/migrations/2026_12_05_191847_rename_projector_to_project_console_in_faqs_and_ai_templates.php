<?php

use App\Models\AiTemplate;
use App\Models\Faq;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Renames the product in user-facing text that earlier migrations seeded into the database:
     * FAQ questions/answers and AI template descriptions. AI prompts are left untouched.
     */
    public function up(): void
    {
        foreach (['question', 'answer'] as $column) {
            Faq::query()
                ->where($column, 'like', '%Projector%')
                ->update([$column => DB::raw("REPLACE({$column}, 'Projector', 'Project Console')")]);
        }

        AiTemplate::query()
            ->where('description', 'like', '%Projector%')
            ->update(['description' => DB::raw("REPLACE(description, 'Projector', 'Project Console')")]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['question', 'answer'] as $column) {
            Faq::query()
                ->where($column, 'like', '%Project Console%')
                ->update([$column => DB::raw("REPLACE({$column}, 'Project Console', 'Projector')")]);
        }

        AiTemplate::query()
            ->where('description', 'like', '%Project Console%')
            ->update(['description' => DB::raw("REPLACE(description, 'Project Console', 'Projector')")]);
    }
};
