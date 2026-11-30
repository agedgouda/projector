<?php

use App\Services\Vectors\GeminiDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
| No database: the driver only talks to Gemini. The key is generated per test.
*/

beforeEach(function () {
    Http::preventStrayRequests();

    config(['services.gemini.key' => Str::random(32)]);
});

it('embeds with the configured model at the dimensions the database stores', function () {
    config(['services.gemini.embed_model' => 'some-embedding-model']);
    Http::fake(['*' => Http::response(['embedding' => ['values' => [0.1, 0.2]]])]);

    expect(app(GeminiDriver::class)->getEmbedding('Hello'))->toBe([0.1, 0.2]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/models/some-embedding-model:embedContent')
        && $request['outputDimensionality'] === 1536
        && $request['content']['parts'][0]['text'] === 'Hello');
});

it('throws when gemini rejects the request', function () {
    Http::fake(['*' => Http::response(['error' => ['message' => 'model not found']], 404)]);

    expect(fn () => app(GeminiDriver::class)->getEmbedding('Hello'))->toThrow(Exception::class, 'Gemini API Error');
});

it('throws when gemini returns no values', function () {
    Http::fake(['*' => Http::response(['embedding' => ['values' => []]])]);

    expect(fn () => app(GeminiDriver::class)->getEmbedding('Hello'))->toThrow(Exception::class, 'empty embedding');
});

it('prefers the embedding key over the chat key', function () {
    $embedKey = Str::random(32);
    config(['services.gemini.embed_key' => $embedKey]);
    Http::fake(['*' => Http::response(['embedding' => ['values' => [0.1]]])]);

    app(GeminiDriver::class)->getEmbedding('Hello');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), "key={$embedKey}"));
});
