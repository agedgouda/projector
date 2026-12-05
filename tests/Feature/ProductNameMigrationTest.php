<?php

use App\Models\AiTemplate;
use App\Models\Faq;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('leaves no seeded FAQ or AI template description mentioning the old product name', function () {
    expect(Faq::query()->where('question', 'like', '%Projector%')->exists())->toBeFalse()
        ->and(Faq::query()->where('answer', 'like', '%Projector%')->exists())->toBeFalse()
        ->and(AiTemplate::query()->where('description', 'like', '%Projector%')->exists())->toBeFalse()
        ->and(Faq::query()->where('answer', 'like', '%Project Console%')->exists())->toBeTrue()
        ->and(AiTemplate::query()->where('description', 'like', '%Project Console%')->exists())->toBeTrue();
});

it('renames the product in FAQ questions and answers without touching other text', function () {
    $faq = Faq::query()->create([
        'category' => 'Test',
        'question' => 'Does Projector do X?',
        'answer' => "Yes, Projector does X. It's Projector's best feature.",
        'keywords' => 'projector, x',
        'order' => 0,
    ]);

    $migration = require database_path('migrations/2026_12_05_191847_rename_projector_to_project_console_in_faqs_and_ai_templates.php');
    $migration->up();

    $faq->refresh();

    expect($faq->question)->toBe('Does Project Console do X?')
        ->and($faq->answer)->toBe("Yes, Project Console does X. It's Project Console's best feature.")
        ->and($faq->keywords)->toBe('projector, x');
});

it('restores the old name on rollback', function () {
    $faq = Faq::query()->create([
        'category' => 'Test',
        'question' => 'What is Project Console?',
        'answer' => 'Project Console is an app.',
        'order' => 0,
    ]);

    $migration = require database_path('migrations/2026_12_05_191847_rename_projector_to_project_console_in_faqs_and_ai_templates.php');
    $migration->down();

    $faq->refresh();

    expect($faq->question)->toBe('What is Projector?')
        ->and($faq->answer)->toBe('Projector is an app.');
});

it('leaves AI template prompts unchanged', function () {
    $template = AiTemplate::query()->where('description', 'like', '%Project Console%')->firstOrFail();
    $template->update(['user_prompt' => 'Mentions Projector in a prompt.']);

    $migration = require database_path('migrations/2026_12_05_191847_rename_projector_to_project_console_in_faqs_and_ai_templates.php');
    $migration->down();
    $migration->up();

    expect($template->refresh()->user_prompt)->toBe('Mentions Projector in a prompt.');
});
