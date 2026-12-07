<?php

namespace App\Http\Requests\SuperAdmin;

use App\Http\Requests\SaveWhatsappConfigRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class SaveOrganizationWhatsAppRequest extends SaveWhatsappConfigRequest
{
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Check the WhatsApp configuration fields.',
            'errors' => $validator->errors(),
        ], 422));
    }
}
