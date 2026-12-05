<?php

namespace App\Services;

use App\Exceptions\PersonalDriveExceptions\PersonalDriveException;
use App\Exceptions\PersonalDriveExceptions\UploadFileException;
use App\Models\LocalFile;
use App\Models\Setting;
use Error;
use Exception;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\HttpFoundation\File\Exception\FileException;

class UploadService
{
    protected LocalFileStatsService $localFileStatsService;
    private PathService $pathService;
    private FileOperationsService $fileOperationsService;
    private Filesystem $filesystem;

    private string $tempUuid = 'temp_replace_dir_uuid';
    private string $tempUuidTime = 'temp_replace_dir_uuid_time';

    public function __construct(
        PathService $pathService,
        LocalFileStatsService $localFileStatsService,
        FileOperationsService $fileOperationsService,
        Filesystem $filesystem
    ) {
        $this->pathService = $pathService;
        $this->localFileStatsService = $localFileStatsService;
        $this->fileOperationsService = $fileOperationsService;
        $this->filesystem = $filesystem;
    }

    public function setTempStorageDirAbs(): string
    {
        $tempStorageUuid = Str::uuid()->toString();
        Session::put($this->tempUuid, $tempStorageUuid);
        Session::put($this->tempUuidTime, now());

        return $this->getTempStorageDirAbs();
    }

    public function getTempStorageDirAbs(): string
    {
        $storagePath = Setting::getStoragePath();

        $tempStorageDir = $this->getTempStorageDir();
        if (!$tempStorageDir) {
            return '';
        }
        return $storagePath . DS . $tempStorageDir;
    }

    public function getTempStorageDir(): string
    {
        $tempUuid = Session::get($this->tempUuid);
        if (!$tempUuid) {
            return '';
        }

        return TEMP_SUBDIR . DS . $tempUuid;
    }

    public function syncTempToStorage(): bool
    {
        $tempDir = $this->getTempStorageDirAbs();
        $storageDir = $this->pathService->getStorageFolderPath();

        if (!$this->isValidDirectory($storageDir) || !$this->isValidDirectory($tempDir)) {
            return false;
        }
        $rootPathLen = $this->pathService->getRootPathLen();
        foreach ($this->stagedFiles($tempDir) as $file) {
            if (!$this->syncFileToStorage($file, $tempDir, $storageDir, $rootPathLen)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<SplFileInfo>
     */
    private function stagedFiles(string $tempDir): array
    {
        // Every staged file is a user upload, so dotfiles and VCS folders (.git, CVS) are replaced too.
        return iterator_to_array(
            Finder::create()->files()->ignoreDotFiles(false)->ignoreVCS(false)->in($tempDir)->sortByName(),
            false
        );
    }

    private function isValidDirectory(string $path = ''): bool
    {
        return $path &&
            $this->filesystem->exists($path) &&
            $this->filesystem->isDirectory($path);
    }

    public function syncFileToStorage(SplFileInfo $tempFileSplInfo, string $sourceRoot, string $targetRoot, int $rootPathLen): bool
    {
        $targetPath = Str::replaceFirst($sourceRoot, $targetRoot, $tempFileSplInfo->getPathname());

        if (!$this->pathService->isWithinStorageRoot($targetPath)) {
            return false;
        }

        if (
            $this->filesystem->exists($targetPath)
            && $this->isFileFolderMisMatch($tempFileSplInfo->getPathname(), $targetPath)
        ) {
            return true;
        }

        $this->filesystem->ensureDirectoryExists(dirname($targetPath));
        $existingFile = LocalFile::getForFileObj($tempFileSplInfo);

        $this->filesystem->move($tempFileSplInfo->getPathname(), $targetPath);
        $newFile = new SplFileInfo($targetPath, dirname($targetPath), basename($targetPath));

        if (!$existingFile) {
            $itemDetails = $this->localFileStatsService->getFileItemDetails($newFile, $rootPathLen);
            $existingFile = LocalFile::updateOrCreate($itemDetails);
        } else {
            $this->localFileStatsService->updateFileStats($existingFile, $newFile);
            // Building thumbnails here would run a large replace past PHP's time
            // limit; clear the flag so the client regenerates them in batches.
            if ($existingFile->has_thumbnail) {
                $existingFile->has_thumbnail = false;
                $existingFile->save();
            }
        }

        return true;
    }

    public function isFileFolderMisMatch(string $file, string $directory): bool
    {
        return (
            ($this->filesystem->isFile($file) && $this->filesystem->isDirectory($directory)) ||
            ($this->filesystem->isDirectory($file) && $this->filesystem->isFile($directory))
        );
    }


    public function uploadToDir(string $destinationDir, mixed $file, string $publicPath): void
    {
        if (! $this->pathService->isWithinStorageRoot($destinationDir)) {
            throw UploadFileException::pathOutsideStorageRoot();
        }
        if (! $this->fileOperationsService->directoryExists($publicPath)) {
            $this->fileOperationsService->makeFolder($publicPath);
        }
        $name = $this->pathService->sanitizeFileName($file->getClientOriginalName());
        try {
            if ($file->move($destinationDir, $name)) {
                chmod($destinationDir . DS . $name, 0640);
                return;
            }
        } catch (FileException) {
            throw UploadFileException::pathTooLong();
        } catch (Error) {
            throw UploadFileException::outOfMemory();
        }
    }

    /**
     * Shared web/API entry: resolves paths, uploads, refreshes the index.
     *
     * @return array{successful: int, duplicates: int, conflicts: array<string>, unsupported: array<string>, failed: array<string, string>, publicPath: string}
     */
    public function upload(
        array $files,
        string $publicPath,
        bool $useTempForConflicts,
        bool $overwrite,
        bool $keepStagedFiles = false
    ): array {
        $publicPath = $this->pathService->cleanDrivePublicPath($publicPath);
        $privatePath = $this->pathService->genPrivatePathFromPublic($publicPath);
        if (!$privatePath) {
            throw UploadFileException::noStoragePath();
        }

        $result = $this->processFileUpload(
            $files,
            $privatePath,
            $publicPath,
            useTempForConflicts: $useTempForConflicts,
            overwrite: $overwrite,
            keepStagedFiles: $keepStagedFiles,
        );
        $this->localFileStatsService->generateStats($publicPath, $files);
        $this->indexMissingFolders($publicPath);

        return $result + ['publicPath' => $publicPath];
    }

    private function indexMissingFolders(string $publicPath): void
    {
        if ($publicPath === '') {
            return;
        }
        $parentPublic = '';
        foreach (explode('/', $publicPath) as $name) {
            $exists = LocalFile::where('user_id', auth()->user()->id)
                ->where('filename', $name)
                ->where('public_path', $parentPublic)
                ->where('is_dir', 1)
                ->exists();
            $parentPrivate = $this->pathService->genPrivatePathFromPublic($parentPublic);
            if (!is_dir($parentPrivate . $name)) {
                return;
            }
            if (!$exists) {
                $this->localFileStatsService->addItemPathStat(
                    $name,
                    $parentPrivate,
                    $parentPublic,
                    true
                );
            }
            $parentPublic = ltrim($parentPublic . '/' . $name, '/');
        }
    }

    public function conflictsMessage(array $conflicts): string
    {
        if (!$conflicts) {
            return '';
        }

        return ' (Conflicts: ' . $this->summarizeConflicts($conflicts)
            . ' cannot overwrite folders' . $this->conflictRemainder($conflicts) . ')';
    }

    /**
     * Names the files that were skipped because the drive does not accept their names.
     *
     * @param array<string> $unsupported
     */
    public function unsupportedNamesMessage(array $unsupported): string
    {
        if (!$unsupported) {
            return '';
        }

        return ' (Skipped unsupported names: ' . $this->summarizeConflicts($unsupported)
            . $this->conflictRemainder($unsupported) . ')';
    }

    /**
     * Names the files that could not be saved, with the reason the first one failed.
     *
     * @param array<string, string> $failed file name => reason
     */
    public function failedFilesMessage(array $failed): string
    {
        if (!$failed) {
            return '';
        }
        $names = array_map('strval', array_keys($failed));

        return ' (Not uploaded: ' . $this->summarizeConflicts($names)
            . $this->conflictRemainder($names) . '. ' . reset($failed) . ')';
    }

    /**
     * One file that cannot be saved does not stop the others; it is reported in 'failed'.
     *
     * @return array{successful: int, duplicates: int, conflicts: array<string>, unsupported: array<string>, failed: array<string, string>}
     */
    public function processFileUpload(
        array $files,
        string $privatePath,
        string $publicPath,
        bool $useTempForConflicts = false,
        bool $overwrite = true,
        bool $keepStagedFiles = false
    ): array {
        $conflicts = $unsupported = $failed = [];
        $successful = $duplicates = 0;
        $tempReady = $useTempForConflicts ? $this->stagingDir($keepStagedFiles) : '';

        foreach ($files as $file) {
            try {
                $result = $this->processSingleFile($file, $privatePath, $publicPath, $tempReady, $overwrite);
            } catch (Exception $e) {
                $failed[$file->getClientOriginalName()] = $e instanceof PersonalDriveException
                    ? $e->getMessage()
                    : 'The file could not be saved.';
                continue;
            }

            if ($result === 'unsupported') {
                $unsupported[] = $file->getClientOriginalName();
                continue;
            }
            if ($result === 'conflict') {
                $conflicts[] = $this->pathService->sanitizeUploadPath($file->getClientOriginalPath());
                continue;
            }
            if ($result === 'duplicate') {
                $duplicates++;
                continue;
            }
            $successful++;
        }

        return [
            'successful' => $successful,
            'duplicates' => $duplicates,
            'conflicts' => $conflicts,
            'unsupported' => $unsupported,
            'failed' => $failed,
        ];
    }

    // A later request of the same upload adds to the files already staged.
    private function stagingDir(bool $keepStagedFiles): string
    {
        return $keepStagedFiles && $this->getTempStorageDir()
            ? $this->getTempStorageDirAbs()
            : $this->setTempStorageDirAbs();
    }

    /**
     * @return string 'ok'|'unsupported'|'conflict'|'duplicate'
     */
    private function processSingleFile(mixed $file, string $privatePath, string $publicPath, string $tempReady, bool $overwrite = true): string
    {
        $sanitizedPath = $this->pathService->sanitizeUploadPath($file->getClientOriginalPath());
        $sanitizedName = $this->pathService->sanitizeFileName($file->getClientOriginalName());

        if ($sanitizedPath === '' || $sanitizedName === '') {
            return 'unsupported';
        }

        $relativeBasePath = $this->pathService->getPlusContentRoot($publicPath);
        $relativeDestinationPath = $relativeBasePath . $sanitizedPath;

        if ($this->isPathConflict($relativeDestinationPath, $relativeBasePath, $sanitizedPath)) {
            if ($tempReady) {
                $this->uploadToTemp($sanitizedPath, $file, $publicPath);
            }
            return 'conflict';
        }

        // Existing same-name file: stage to temp for the web confirm-flow, or
        // skip it when the caller opted out of overwriting (stateless API default).
        $destinationFullPath = $privatePath . $sanitizedPath;
        $replacingExisting = file_exists($destinationFullPath);
        if ($replacingExisting && ($tempReady || !$overwrite)) {
            if ($tempReady) {
                $this->uploadToTemp($sanitizedPath, $file, $publicPath);
            }
            return 'duplicate';
        }

        $this->uploadToDir(dirname($destinationFullPath), $file, dirname($relativeDestinationPath));

        // Replacing the file in place leaves a thumbnail keyed to the same id but
        // showing the old content; clear the flag so the client regenerates it.
        if ($replacingExisting) {
            $this->invalidateReplacedThumbnail($destinationFullPath, $sanitizedName);
        }
        return 'ok';
    }

    private function invalidateReplacedThumbnail(string $destinationFullPath, string $filename): void
    {
        $publicPath = substr(dirname($destinationFullPath), $this->pathService->getRootPathLen());
        $existing = LocalFile::getByPathAndName($publicPath, $filename);
        if ($existing && $existing->has_thumbnail) {
            $existing->has_thumbnail = false;
            $existing->save();
        }
    }

    private function isPathConflict(string $relativeDestinationPath, string $relativeBasePath, string $sanitizedPath): bool
    {
        return $this->fileOperationsService->directoryExists($relativeDestinationPath)
            || $this->fileOperationsService->pathExistsAsFile($relativeBasePath, dirname($sanitizedPath));
    }

    private function uploadToTemp(string $sanitizedPath, mixed $file, string $publicPath): void
    {
        $tempDir = dirname(
            $this->getTempStorageDirAbs() . DS . ($publicPath ? $publicPath . DS : '') . $sanitizedPath
        );
        $tempRelativePath = $this->getTempStorageDir() . DS . $publicPath;
        try {
            $this->uploadToDir($tempDir, $file, $tempRelativePath);
        } catch (Exception) {
            // skip failed temp uploads
        }
    }

    /**
     * @param array<string> $conflicts
     */
    public function summarizeConflicts(array $conflicts): string
    {
        return implode(', ', array_slice($conflicts, 0, 3));
    }

    /**
     * @param array<string> $conflicts
     */
    public function conflictRemainder(array $conflicts): string
    {
        $remaining = count($conflicts) - 3;

        return $remaining > 0 ? ' (+' . $remaining . ' more)' : '';
    }

    public function cleanOldTempFiles(): bool
    {
        $tempDirFullPath = $this->getTempStorageDirAbs();
        if (!$tempDirFullPath) {
            return true;
        }
        if (
            $this->filesystem->exists($tempDirFullPath)
            && $this->filesystem->isDirectory($tempDirFullPath)
        ) {
            Session::forget($this->tempUuid);
            Session::forget($this->tempUuidTime);
            return $this->filesystem->deleteDirectory($tempDirFullPath);
        }
        return false;
    }
}
