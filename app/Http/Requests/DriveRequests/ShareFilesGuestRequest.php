<?php

namespace App\Http\Requests\DriveRequests;

use App\Http\Requests\CommonRequest;
use Illuminate\Foundation\Http\FormRequest;

class ShareFilesGuestRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'slug' => ['required', ...CommonRequest::shareSlugRules()],
            'path' => CommonRequest::pathRules()
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(
            [
            // The route slug is the one HandleGuestShareMiddleware authorized, so it
            // must win. A request field named "slug" may only fill in a missing one.
            'slug' => $this->route('slug') ?: $this->input('slug', ''),
            'path' => $this->input('path', '') ?: $this->route('path', ''),
            ]
        );
    }
}
