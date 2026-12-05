<?php

namespace App\Http\Requests\DriveRequests;

use App\Http\Requests\CommonRequest;
use Illuminate\Foundation\Http\FormRequest;

class UploadRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'files' => 'required|array',
            'files.*' => 'required|file',
            'path' => CommonRequest::pathRules(),
            'overwrite' => 'nullable|boolean',
            'fileCount' => 'nullable|integer|min:0',
            'uploadId' => 'nullable|string|max:64|alpha_dash',
        ];
    }

    public function messages(): array
    {
        return [
            'files.*.uploaded' => 'The :attribute failed to upload. Check settings. Configure upload limits.',
        ];
    }
}
