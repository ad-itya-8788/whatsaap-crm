<?php

// Ye file contact form aur tags validate karna ke liye hai.

namespace App\Http\Requests;

use App\Support\AccountContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        try {
            return true;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function rules(): array
    {
        try {
            $required = $this->isMethod('post') ? 'required' : 'sometimes';

            return [
                'name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'phone' => [$required, 'string', 'max:50'],
                'wa_user_id' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255'],
                'company' => ['nullable', 'string', 'max:255'],
                'tags' => ['sometimes', 'array'],
                'tags.*' => ['integer', Rule::exists('tags', 'id')->where('owner_id', AccountContext::currentOwnerId())],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

}
