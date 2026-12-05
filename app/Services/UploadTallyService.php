<?php

namespace App\Services;

use Illuminate\Support\Facades\Session;

/**
 * The running result of one upload that the browser sends as several
 * requests, because PHP limits the files and the size of a single request.
 */
class UploadTallyService
{
    private const SESSION_KEY = 'upload_tally';

    private const COUNTS = ['expected', 'dropped', 'successful', 'duplicates'];

    private const NAME_LISTS = ['conflicts', 'unsupported'];

    /**
     * Whether a request with this id belongs to the upload in progress.
     */
    public function continues(?string $uploadId): bool
    {
        return $uploadId !== null
            && $uploadId !== ''
            && Session::get(self::SESSION_KEY . '.uploadId') === $uploadId;
    }

    /**
     * Adds one request's result and returns the result of the upload so far.
     * A request without an id, or with a new one, starts a new upload.
     *
     * @param array{expected: int, dropped: int, successful: int, duplicates: int, conflicts: array<string>, unsupported: array<string>, failed: array<string, string>} $batch
     * @return array{expected: int, dropped: int, successful: int, duplicates: int, conflicts: array<string>, unsupported: array<string>, failed: array<string, string>}
     */
    public function add(?string $uploadId, array $batch): array
    {
        $tally = $this->continues($uploadId) ? $this->merged(Session::get(self::SESSION_KEY), $batch) : $batch;
        Session::put(self::SESSION_KEY, ['uploadId' => $uploadId] + $tally);

        return $tally;
    }

    public function forget(): void
    {
        Session::forget(self::SESSION_KEY);
    }

    private function merged(array $tally, array $batch): array
    {
        foreach (self::COUNTS as $count) {
            $batch[$count] += $tally[$count];
        }
        foreach (self::NAME_LISTS as $names) {
            $batch[$names] = [...$tally[$names], ...$batch[$names]];
        }
        // Keyed by file name; the first failure stays first, it is the one the message explains.
        $batch['failed'] = $tally['failed'] + $batch['failed'];

        return $batch;
    }
}
