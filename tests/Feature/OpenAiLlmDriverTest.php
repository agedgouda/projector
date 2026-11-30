<?php

use App\Services\Ai\Drivers\OpenAiLlmDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('requires priority in the auto-generated structured output schema, so the model is not blocked from returning it', function () {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'choices' => [
                ['message' => ['content' => json_encode(['items' => [
                    ['title' => 'Item', 'task' => 'Do it', 'criteria' => [], 'due_date' => null, 'priority' => 'high'],
                ]])]],
            ],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ], 200),
    ]);

    $result = (new OpenAiLlmDriver)->call('System prompt', 'Extract "title", "task", and "criteria" fields.');

    Http::assertSent(function (Request $request) {
        $itemSchema = $request->data()['response_format']['json_schema']['schema']['properties']['items']['items'];

        expect($itemSchema['properties'])->toHaveKey('priority');
        expect($itemSchema['properties']['priority']['enum'])->toBe(['low', 'medium', 'high']);
        expect($itemSchema['required'])->toContain('priority');

        return true;
    });

    expect($result['content'][0]['priority'])->toBe('high');
});

it('adds image_ids to the structured output schema when the prompt asks for it, so the model is not blocked from returning it', function () {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'choices' => [
                ['message' => ['content' => json_encode(['items' => [
                    ['title' => 'Item', 'task' => 'Do it', 'criteria' => [], 'due_date' => null, 'priority' => 'high', 'image_ids' => [1]],
                ]])]],
            ],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ], 200),
    ]);

    $result = (new OpenAiLlmDriver)->call('System prompt', 'Extract "title", "task", and "criteria" fields. Also include "image_ids": ...');

    Http::assertSent(function (Request $request) {
        $itemSchema = $request->data()['response_format']['json_schema']['schema']['properties']['items']['items'];

        expect($itemSchema['properties'])->toHaveKey('image_ids');
        expect($itemSchema['properties']['image_ids']['type'])->toBe('array');
        expect($itemSchema['properties']['image_ids']['items']['type'])->toBe('integer');
        expect($itemSchema['required'])->toContain('image_ids');

        return true;
    });

    expect($result['content'][0]['image_ids'])->toBe([1]);
});

it('does not add image_ids to the structured output schema when the prompt never mentions it', function () {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'choices' => [
                ['message' => ['content' => json_encode(['items' => [
                    ['title' => 'Item', 'task' => 'Do it', 'criteria' => [], 'due_date' => null, 'priority' => 'high'],
                ]])]],
            ],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ], 200),
    ]);

    (new OpenAiLlmDriver)->call('System prompt', 'Extract "title", "task", and "criteria" fields.');

    Http::assertSent(function (Request $request) {
        $itemSchema = $request->data()['response_format']['json_schema']['schema']['properties']['items']['items'];

        expect($itemSchema['properties'])->not->toHaveKey('image_ids');
        expect($itemSchema['required'])->not->toContain('image_ids');

        return true;
    });
});

it('sends a temperature only to models that accept one', function (string $model, ?float $temperature) {
    config(['services.openai.key' => Str::random(32), 'services.openai.model' => $model]);
    Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => '{"items":[]}']]]])]);

    (new OpenAiLlmDriver)->call('System prompt', 'User prompt');
    (new OpenAiLlmDriver)->completeFreeform('System prompt', 'User prompt');

    Http::assertSentCount(2);
    Http::recorded()->each(fn (array $pair) => expect($pair[0]['model'])->toBe($model)
        ->and($pair[0]->data()['temperature'] ?? null)->toBe($temperature));
})->with([
    ['gpt-6-luna', null],
    ['gpt-5.2', null],
    ['gpt-4o-mini', 0.7],
    ['gpt-3.5-turbo', 0.7],
]);

it('embeds with the configured model and key at the dimensions the database stores', function () {
    $embedKey = Str::random(32);
    config([
        'services.openai.key' => Str::random(32),
        'services.openai.embed_key' => $embedKey,
        'services.openai.embed_model' => 'text-embedding-3-large',
    ]);
    Http::fake(['api.openai.com/*' => Http::response(['data' => [['embedding' => [0.1, 0.2]]]])]);

    expect((new OpenAiLlmDriver)->getEmbedding('Hello'))->toBe([0.1, 0.2]);

    Http::assertSent(fn (Request $request) => $request['model'] === 'text-embedding-3-large'
        && $request['dimensions'] === 1536
        && $request->hasHeader('Authorization', "Bearer {$embedKey}"));
});

it('falls back to the chat key and sends no dimensions to models that do not take them', function () {
    $key = Str::random(32);
    config(['services.openai.key' => $key, 'services.openai.embed_model' => 'text-embedding-ada-002']);
    Http::fake(['api.openai.com/*' => Http::response(['data' => [['embedding' => [0.1]]]])]);

    (new OpenAiLlmDriver)->getEmbedding('Hello');

    Http::assertSent(fn (Request $request) => ! isset($request['dimensions'])
        && $request->hasHeader('Authorization', "Bearer {$key}"));
});
