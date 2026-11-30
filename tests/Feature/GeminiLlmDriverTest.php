<?php

use App\Services\Ai\Drivers\GeminiLlmDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('counts thinking tokens as output', function (array $usage, int $expected) {
    config(['services.gemini.key' => Str::random(32)]);
    Http::fake(['*' => Http::response([
        'candidates' => [['content' => ['parts' => [['text' => '{"items":[]}']]]]],
        'usageMetadata' => ['promptTokenCount' => 10, ...$usage],
    ])]);

    $driver = new GeminiLlmDriver;

    expect($driver->call('System prompt', 'User prompt')['output_tokens'])->toBe($expected)
        ->and($driver->completeFreeform('System prompt', 'User prompt')['output_tokens'])->toBe($expected);
})->with([
    'with thinking' => [['candidatesTokenCount' => 5, 'thoughtsTokenCount' => 20], 25],
    'without thinking' => [['candidatesTokenCount' => 5], 5],
    'thinking only' => [['thoughtsTokenCount' => 20], 20],
]);
