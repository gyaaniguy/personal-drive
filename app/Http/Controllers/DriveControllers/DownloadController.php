<?php

namespace App\Http\Controllers\DriveControllers;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\DriveRequests\DownloadRequest;
use App\Models\LocalFile;
use App\Services\DownloadService;
use App\Services\PathService;
use App\Services\ShareAuthorizationService;
use App\Traits\GuestResourceAuthorize;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadController extends Controller
{
    use GuestResourceAuthorize;

    protected PathService $pathService;

    protected DownloadService $downloadService;

    protected ShareAuthorizationService $shareAuthorizationService;

    public function __construct(
        PathService $pathService,
        DownloadService $downloadService,
        ShareAuthorizationService $shareAuthorizationService,
    ) {
        $this->pathService = $pathService;
        $this->downloadService = $downloadService;
        $this->shareAuthorizationService = $shareAuthorizationService;
    }

    public function index(DownloadRequest $request): BinaryFileResponse|StreamedResponse|JsonResponse
    {
        $fileKeyArray = $request->validated('fileList');
        $localFiles = LocalFile::getByIds($fileKeyArray)->get();
        if ($localFiles->isEmpty()) {
            return ResponseHelper::json('Could not find files to download', false);
        }
        $missingIds = array_values(
            array_diff(
                $fileKeyArray,
                $localFiles->filter(fn (LocalFile $file) => file_exists($file->getPrivatePathNameForFile()))->pluck('id')->all()
            )
        );
        if ($missingIds) {
            $message = 'Could not find: ' . implode(', ', array_slice($missingIds, 0, 3));
            $remaining = count($missingIds) - 3;
            if ($remaining > 0) {
                $message .= ' (+' . $remaining . ' more)';
            }
            return ResponseHelper::json($message, false, 404);
        }

        $isGuest = !Auth::check();
        if ($isGuest && !$this->guestVerified($fileKeyArray, $this->shareAuthorizationService)) {
            return ResponseHelper::json('Error: authorization issue', false);
        }

        return $this->downloadValidFiles($localFiles, $isGuest);
    }

    public function downloadValidFiles(Collection $localFiles, bool $hideParentFolders = false): BinaryFileResponse|StreamedResponse|JsonResponse
    {
        try {
            $downloadFilePath = $this->downloadService->generateDownloadPath($localFiles);
            if ($downloadFilePath === null) {
                return $this->zipDownload($localFiles, $hideParentFolders);
            }
            if (!file_exists($downloadFilePath)) {
                return ResponseHelper::json('Perhaps trying to download empty dir ? ', false);
            }

            return Response::download(
                $downloadFilePath,
                basename($downloadFilePath),
                ['Content-Disposition' => 'attachment; filename="' . basename($downloadFilePath) . '"']
            );
        } catch (Exception $e) {
            Log::error('Failed to prepare download', ['exception' => $e]);

            return ResponseHelper::json('Could not prepare download', false);
        }
    }

    private function zipDownload(Collection $localFiles, bool $hideParentFolders): StreamedResponse|JsonResponse
    {
        $writeZip = $this->downloadService->createZipFile($localFiles, $hideParentFolders);
        if ($writeZip === null) {
            return ResponseHelper::json('Perhaps trying to download empty dir ? ', false);
        }

        return Response::streamDownload(
            $writeZip,
            $this->downloadService->zipFileName(),
            ['Content-Type' => 'application/zip']
        );
    }
}
