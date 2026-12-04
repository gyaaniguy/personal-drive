<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class CommonRequest extends FormRequest
{
    // Block filesystem dangerous chars and control characters
    public const SAFE_CHARS_REGEX = '/^[^\x00-\x1f\x7f-\x9f<>\"|?*\x{200B}\x{200C}\x{200D}]+$/u';
    // A path names folders that already exist. Folder upload and ReSync bring in
    // names with < > " | ? *, which Linux and macOS allow, so a path must accept them.
    public const PATH_SAFE_CHARS_REGEX = '/^[^\x00-\x1f\x7f-\x9f\x{200B}\x{200C}\x{200D}]+$/u';
    // Prevent just . or space
    public const DOTS_OR_SPACES_REGEX = '/^[\/\. ]+$/u';
    // Prevent directory traversal (`..` as a segment or the whole name)
    public const TRAVERSAL_REGEX = '/(^|[\/\\\\])\.\.([\/\\\\]|$)/';

    public static function shareSlugRules(): array
    {
        return [
            'string', 'alpha_dash', 'max:20',
        ];
    }

    public static function baseNameRule(): array
    {
        return [
            'string',
            'regex:' . self::SAFE_CHARS_REGEX,
            'not_regex:' . self::TRAVERSAL_REGEX,
            'not_regex:' . self::DOTS_OR_SPACES_REGEX,
        ];
    }


    public static function passwordRules(): array
    {
        return ['required', 'string', Password::defaults()];
    }

    public static function fileListRules(): array
    {
        return [
            'fileList' => 'required|array',
            'fileList.*' => 'ulid',
        ];
    }

    public static function usernameRules(): array
    {
        return ['required', 'string', 'regex:/^[0-9A-Za-z\_]+$/'];
    }

    public static function itemNameRule(): array
    {
        return [
            'required',
            'max:255',
            ...self::baseNameRule(),
            // Block colon, slash, backslash
            'not_regex:/[:\/\\\\]/u',
        ];
    }

    public static function pathRules(bool $allowSlash = false): array
    {
        $rules = [
            'nullable',
            'string',
            'regex:' . self::PATH_SAFE_CHARS_REGEX,
            'not_regex:' . self::TRAVERSAL_REGEX,
        ];
        if (!$allowSlash) {
            $rules[] = 'not_regex:' . self::DOTS_OR_SPACES_REGEX;
        }
        $rules[] = 'max:512';

        return $rules;
    }


    public static function localFileIdRules(): array
    {
        return ['required', 'string', 'ulid'];
    }

    public static function perPageRules(): array
    {
        return ['nullable', 'integer', 'min:1', 'max:100'];
    }

    public static function sharePasswordRules(): array
    {
        return ['nullable', 'string', Password::min(6)];
    }
}
