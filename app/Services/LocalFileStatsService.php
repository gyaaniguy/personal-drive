<?php

namespace App\Services;

use App\Exceptions\PersonalDriveExceptions\UploadFileException;
use App\Models\LocalFile;
use ErrorException;
use Exception;
use FilesystemIterator;
use Illuminate\Support\LazyCollection;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

class LocalFileStatsService
{
    private ?int $userId = null;

    public function __construct(private PathService $pathService)
    {
    }

    public function addItemPathStat(string $itemName, string $privatePath, string $publicPath, bool $isDir): void
    {
        $file = new SplFileInfo($privatePath . $itemName);

        try {
            LocalFile::create($this->getSplFileStats($itemName, $isDir, $publicPath, $privatePath, $file));
        } catch (Exception) {
            throw UploadFileException::noNewDir($isDir ? 'folder' : 'file');
        }
    }

    public function getSplFileStats(
        string $itemName,
        bool $isDir,
        string $publicPath,
        string $privatePath,
        SplFileInfo $file
    ): array {
        return [
            'filename' => $itemName,
            'is_dir' => $isDir ? 1 : 0,
            'public_path' => $publicPath,
            'private_path' => $privatePath,
            'size' => $isDir ? '' : $file->getSize(),
            'user_id' => $this->userId ??= auth()->user()->id,
            'file_type' => $this->getFileType($file, $isDir)
        ];
    }

    private function getFileType(SplFileInfo $item, bool $isDir): string
    {
        if ($isDir) {
            return 'folder';
        }
        $mimeType = mime_content_type($item->getPathname()) ?: '';

        if (str_starts_with($mimeType, 'image/')) {
            $fileType = 'image';
        } elseif (str_starts_with($mimeType, 'video/')) {
            $fileType = 'video';
        } elseif ($mimeType === 'application/pdf') {
            $fileType = 'pdf';
        } elseif ($mimeType === 'text/html') {
            $fileType = 'html';
        } elseif (str_starts_with($mimeType, 'text/')) {
            $fileType = 'text';
        } elseif (str_starts_with($mimeType, 'audio/')) {
            $fileType = 'audio';
        } elseif (str_contains($mimeType, 'x-empty')) {
            $fileType = 'empty';
        } else {
            $extension = strtolower($item->getExtension());
            $fileType = $this->isTextFile($extension) ? 'text' : $extension;
        }

        return $fileType;
    }

    public function generateStats(string $path = '', array $files = []): int
    {
        $privatePath = $this->pathService->genPrivatePathFromPublic($path);
        if (!$privatePath) {
            return 0;
        }

        return $this->populateLocalFileWithStats($privatePath, $files);
    }

    private function populateLocalFileWithStats(string $privatePath, array $files = []): int
    {
        $destinationFullPaths = [];
        $batchSize = 100;
        foreach ($files as $file) {
            $fileNameWithUploadedPath = $this->pathService->sanitizeUploadPath($file->getClientOriginalPath());
            $parts = explode('/', $fileNameWithUploadedPath);
            $folderPath = '';
            // Build these paths the same way the iterator below builds its own
            // (from $privatePath, no realpath()), so both sides always compare
            // equal, even when the storage path contains a symlink.
            for ($i = 0; $i < count($parts) - 1; $i++) {
                $folderPath .= $parts[$i] . '/';
                $destinationFullPaths[] = $privatePath . rtrim($folderPath, '/');
            }
            $destinationFullPaths[] = $privatePath . $fileNameWithUploadedPath;
        }

        // Streamed, not collected: holding every entry costs ~8 KB each and
        // exhausts the memory limit on large drives.
        $items = LazyCollection::make(function () use ($privatePath) {
            yield from $this->createFileIterator($privatePath);
        });
        if ($destinationFullPaths) {
            $wantedPaths = array_flip($destinationFullPaths);
            $items = $items->filter(
                fn (SplFileInfo $item) => isset($wantedPaths[$item->getPathname()])
            );
        }
        $rootPathLen = $this->pathService->getRootPathLen();
        return $items
            ->map(function (SplFileInfo $item) use ($rootPathLen): ?array {
                // One entry that cannot be stat'ed or read (dangling symlink,
                // no read permission) is skipped so the rest still gets indexed.
                try {
                    return $this->getFileItemDetails($item, $rootPathLen);
                } catch (RuntimeException | ErrorException) {
                    return null;
                }
            })
            ->filter()
            ->chunk($batchSize)
            ->sum(fn($chunk) => LocalFile::insertRows($chunk->all()));
    }

    private function createFileIterator(string $path): RecursiveIteratorIterator
    {
        $directoryIterator = new RecursiveDirectoryIterator(
            $path,
            FilesystemIterator::SKIP_DOTS
        );

        return new RecursiveIteratorIterator(
            $directoryIterator,
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
    }

    public function getFileItemDetails(SplFileInfo $item, int $rootPathLen): array
    {
        $privatePath = $item->getPath();
        $publicPath = substr($privatePath, $rootPathLen);
        return $this->getSplFileStats($item->getFilename(), $item->isDir(), $publicPath, $privatePath, $item);
    }

    public function updateFileStats(LocalFile $localFile, SplFileInfo $file): void
    {
        $localFile->update(
            [
                'size' => $file->getSize(),
                'is_dir' => $file->isDir(),
                'file_type' => $this->getFileType($file, $file->isDir()),
            ]
        );
    }

    public function isTextFile(string $extension): bool
    {
        return in_array($extension, ['txt', 'csv', 'ini', 'log', 'md'], true);
    }
}
