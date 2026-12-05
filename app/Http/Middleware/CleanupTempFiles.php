<?php

namespace App\Http\Middleware;

use App\Services\UploadService;
use App\Services\UploadTallyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CleanupTempFiles
{
    public function __construct(
        protected UploadService $uploadService,
        protected UploadTallyService $uploadTally,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->continuesUpload($request)) {
            $this->uploadService->cleanOldTempFiles();
        }

        return $next($request);
    }

    // The staged duplicates of an upload sent as several requests must
    // outlive its later requests.
    private function continuesUpload(Request $request): bool
    {
        $uploadId = $request->input('uploadId');

        return is_string($uploadId) && $this->uploadTally->continues($uploadId);
    }
}
