<?php

use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('applies org llm driver to config', function () {
    $org = Organization::factory()->create([
        'llm_driver' => 'openai',
        'llm_config' => ['key' => 'org-openai-key', 'model' => 'gpt-4o'],
    ]);

    $org->applyDriverConfig();

    expect(config('services.llm_driver'))->toBe('openai')
        ->and(config('services.openai.key'))->toBe('org-openai-key')
        ->and(config('services.openai.model'))->toBe('gpt-4o');
});

it('applies org vector driver to config', function () {
    $org = Organization::factory()->create([
        'vector_driver' => 'openai',
        'vector_config' => ['key' => 'org-vector-key', 'model' => 'text-embedding-3-large'],
    ]);

    $org->applyDriverConfig();

    expect(config('services.vector_driver'))->toBe('openai')
        ->and(config('services.openai.embed_key'))->toBe('org-vector-key')
        ->and(config('services.openai.embed_model'))->toBe('text-embedding-3-large');
});

it('keeps the chat model when embeddings use the same provider', function (string $driver, string $embedModelKey) {
    $org = Organization::factory()->create([
        'llm_driver' => $driver,
        'llm_config' => ['model' => 'chat-model'],
        'vector_driver' => $driver,
        'vector_config' => ['model' => 'embedding-model'],
    ]);

    $org->applyDriverConfig();

    expect(config("services.{$driver}.model"))->toBe('chat-model')
        ->and(config("services.{$driver}.{$embedModelKey}"))->toBe('embedding-model');
})->with([
    'openai' => ['openai', 'embed_model'],
    'gemini' => ['gemini', 'embed_model'],
    'ollama' => ['ollama', 'embedding_model'],
]);

it('keeps the chat key and host when embeddings use the same provider', function (string $driver) {
    $chatKey = Str::random(32);
    $embedKey = Str::random(32);

    Organization::factory()->create([
        'llm_driver' => $driver,
        'llm_config' => ['key' => $chatKey, 'host' => 'http://chat-host:11434'],
        'vector_driver' => $driver,
        'vector_config' => ['key' => $embedKey, 'host' => 'http://embed-host:11434'],
    ])->applyDriverConfig();

    expect(config("services.{$driver}.key"))->toBe($chatKey)
        ->and(config("services.{$driver}.host"))->toBe('http://chat-host:11434')
        ->and(config("services.{$driver}.embed_key"))->toBe($embedKey)
        ->and(config("services.{$driver}.embed_host"))->toBe('http://embed-host:11434');
})->with(['openai', 'gemini', 'ollama']);

it('does not carry one org\'s embedding key or host to the next org', function (string $driver) {
    Organization::factory()->create([
        'vector_driver' => $driver,
        'vector_config' => ['key' => Str::random(32), 'host' => 'http://embed-host:11434'],
    ])->applyDriverConfig();

    Organization::factory()->create()->applyDriverConfig();

    expect(config("services.{$driver}.embed_key"))->toBeNull()
        ->and(config("services.{$driver}.embed_host"))->toBeNull();
})->with(['openai', 'gemini', 'ollama']);

it('sets vector driver to same without overriding driver-specific config', function () {
    config(['services.gemini.key' => 'system-gemini-key']);

    $org = Organization::factory()->create([
        'llm_driver' => 'gemini',
        'llm_config' => ['key' => 'org-gemini-key'],
        'vector_driver' => 'same',
    ]);

    $org->applyDriverConfig();

    expect(config('services.llm_driver'))->toBe('gemini')
        ->and(config('services.vector_driver'))->toBe('same')
        ->and(config('services.gemini.key'))->toBe('org-gemini-key');
});

it('does not override config when org has no driver set', function () {
    config(['services.llm_driver' => 'gemini']);

    $org = Organization::factory()->create([
        'llm_driver' => null,
    ]);

    $org->applyDriverConfig();

    expect(config('services.llm_driver'))->toBe('gemini');
});

it('does not override config values when org config field is empty', function () {
    config(['services.openai.model' => 'gpt-4o-mini']);

    $org = Organization::factory()->create([
        'llm_driver' => 'openai',
        'llm_config' => ['model' => ''],
    ]);

    $org->applyDriverConfig();

    expect(config('services.llm_driver'))->toBe('openai')
        ->and(config('services.openai.model'))->toBe('gpt-4o-mini');
});

it('applies ollama host and model to config', function () {
    $org = Organization::factory()->create([
        'llm_driver' => 'ollama',
        'llm_config' => ['host' => 'http://my-ollama:11434', 'model' => 'llama3'],
    ]);

    $org->applyDriverConfig();

    expect(config('services.llm_driver'))->toBe('ollama')
        ->and(config('services.ollama.host'))->toBe('http://my-ollama:11434')
        ->and(config('services.ollama.model'))->toBe('llama3');
});

it('has no shared gemini key even when GEMINI_API_KEY is set in the environment', function () {
    expect(config('services.gemini.key'))->toBeNull();
});
