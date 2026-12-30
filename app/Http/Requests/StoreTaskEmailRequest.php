<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreTaskEmailRequest extends FormRequest
{
    /**
     * Access depends on whether a task is being created or added to, so TaskEmailController
     * authorizes each action itself.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'extensions:eml,msg', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Choose an email to upload.',
            'file.uploaded' => 'This email is too large to upload.',
            'file.extensions' => 'Only .eml and .msg email files are supported.',
            'file.max' => 'This email is too large. The maximum size is 10MB.',
        ];
    }

    public function rawEmail(): string
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? (string) $file->get() : '';
    }
}
