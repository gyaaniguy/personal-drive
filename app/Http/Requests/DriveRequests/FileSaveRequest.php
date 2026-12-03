<?php

namespace App\Http\Requests\DriveRequests;

use App\Helpers\ResponseHelper;
use App\Http\Requests\CommonRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class FileSaveRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'id' => CommonRequest::localFileIdRules(),
            'content' => 'required|string|max:1000000',
        ];
    }

    /**
     * The editor calls this endpoint with axios and reads a JSON answer.
     * The default web handling of a validation error is a redirect, which
     * axios follows and then reports as a successful save.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new ValidationException(
            $validator,
            ResponseHelper::json($validator->errors()->first(), false, 422)
        );
    }
}
