<?php

namespace App\Http\Requests\Payment;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class UploadTransferProofRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'proof'       => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp,pdf',
                'max:'.(int) config('payments.manual_transfer.proof_max_kb', 5120),
            ],
            'sender_name' => ['nullable', 'string', 'max:100'],
            'sender_bank' => ['nullable', 'string', 'max:100'],
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(response()->json([
            'status'  => 'error',
            'message' => 'Validation failed.',
            'errors'  => $validator->errors(),
        ], 422));
    }
}
