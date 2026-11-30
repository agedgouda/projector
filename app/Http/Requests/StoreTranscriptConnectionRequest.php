<?php

namespace App\Http\Requests;

use App\Enums\TranscriptContentPreference;
use App\Enums\TranscriptSource;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreTranscriptConnectionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $organization = $this->route('organization');

        return $organization !== null && Gate::check('update', $organization);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'source' => ['required', Rule::enum(TranscriptSource::class)],
            'project_id' => ['required', 'uuid'],
            'api_key' => ['required', 'string', 'max:500'],
            'content_preference' => ['required', Rule::enum(TranscriptContentPreference::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'source.required' => 'Choose which notetaker to connect.',
            'project_id.required' => 'Choose the project its meetings should go into.',
            'api_key.required' => 'Paste the API key from your notetaker account.',
        ];
    }
}
