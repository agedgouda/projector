<?php

use App\Services\Vectors\OllamaDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('embeds with the configured model on the embedding host, or the chat host without one', function (?string $embedHost, string $expectedHost) {
    config([
        'services.ollama.host' => 'http://chat-host:11434',
        'services.ollama.embed_host' => $embedHost,
        'services.ollama.embedding_model' => 'some-embedding-model',
    ]);
    Http::fake(['*' => Http::response(['embedding' => [0.1, 0.2]])]);

    expect(app(OllamaDriver::class)->getEmbedding('Hello'))->toBe([0.1, 0.2]);

    Http::assertSent(fn (Request $request) => $request->url() === "{$expectedHost}/api/embeddings"
        && $request['model'] === 'some-embedding-model');
})->with([
    ['http://embed-host:11434', 'http://embed-host:11434'],
    [null, 'http://chat-host:11434'],
]);
