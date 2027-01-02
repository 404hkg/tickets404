<?php

namespace HiEvents\Http\Request\Order;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitPaymentProofRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'proof_token' => ['required', 'string', 'size:64'],
            'method' => ['required', Rule::in(['FPS', 'PayMe', 'Other'])],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,heic,heif,pdf', 'max:10240'],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
