<?php

namespace App\Services;

use App\Models\LocalFile;
use Exception;
use Illuminate\Support\Facades\Log;
use SplFileInfo;

class FileSaveService
{
    private const UTF8_BOM = "\xEF\xBB\xBF";

    private const READ_CHUNK_BYTES = 1048576;

    public function __construct(
        private LocalFileStatsService $localFileStatsService,
        private PathService $pathService,
        private FileOperationsService $fileOperationsService,
    ) {
    }

    /**
     * @return array{success: bool, message: string, code: int, file?: LocalFile}
     */
    public function save(string $id, string $content): array
    {
        $localFile = LocalFile::getById($id);
        if (!$localFile) {
            return ['success' => false, 'message' => 'Could not find file', 'code' => 404];
        }

        if ($localFile->file_type !== 'text' && $localFile->file_type !== 'empty') {
            return ['success' => false, 'message' => 'File is not a text file', 'code' => 422];
        }

        $privatePathFile = $localFile->getPrivatePathNameForFile();
        if (!$privatePathFile) {
            return ['success' => false, 'message' => 'Could not find file', 'code' => 404];
        }

        if (!is_file($privatePathFile) || !is_writable($privatePathFile)) {
            return ['success' => false, 'message' => 'Could not save file', 'code' => 422];
        }

        try {
            // The editor gets the file decoded as UTF-8: any other encoding
            // reaches it as U+FFFD, and saving that would destroy the file.
            if (!$this->isValidUtf8File($privatePathFile)) {
                return [
                    'success' => false,
                    'message' => 'File is not UTF-8 encoded and cannot be edited here',
                    'code' => 422,
                ];
            }

            // Browsers drop a leading BOM while decoding, so put it back.
            if (
                file_get_contents($privatePathFile, false, null, 0, 3) === self::UTF8_BOM
                && !str_starts_with($content, self::UTF8_BOM)
            ) {
                $content = self::UTF8_BOM . $content;
            }

            if (file_put_contents($privatePathFile, $content, LOCK_EX) === false) {
                return ['success' => false, 'message' => 'Could not save file', 'code' => 422];
            }

            $this->localFileStatsService->updateFileStats($localFile, new SplFileInfo($privatePathFile));

            return ['success' => true, 'message' => 'File saved successfully', 'code' => 200, 'file' => $localFile];
        } catch (Exception $e) {
            Log::error('Failed to save file', ['exception' => $e, 'file_id' => $id]);

            return ['success' => false, 'message' => 'Could not save file', 'code' => 422];
        }
    }

    private function isValidUtf8File(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $pending = '';
            while (!feof($handle)) {
                $chunk = fread($handle, self::READ_CHUNK_BYTES);
                if ($chunk === false) {
                    return false;
                }
                $pending = $this->invalidUtf8Tail($pending . $chunk);
                if ($pending === null) {
                    return false;
                }
            }

            return $pending === '';
        } finally {
            fclose($handle);
        }
    }

    /**
     * Returns the bytes of a character cut off at the end of the buffer
     * ('' when it ends on a character boundary), or null when the buffer is
     * not valid UTF-8.
     */
    private function invalidUtf8Tail(string $buffer): ?string
    {
        for ($tail = 0; $tail <= min(3, strlen($buffer)); $tail++) {
            if (mb_check_encoding(substr($buffer, 0, strlen($buffer) - $tail), 'UTF-8')) {
                return substr($buffer, strlen($buffer) - $tail);
            }
        }

        return null;
    }

    public function createItem(string $itemName, string $publicPath, bool $isFile): array
    {
        $privatePath = $this->pathService->genPrivatePathFromPublic($publicPath);

        $pathPlusRoot = $this->pathService->getPlusContentRoot($publicPath, $itemName);
        $created = $isFile
            ? $this->fileOperationsService->makeFile($pathPlusRoot)
            : $this->fileOperationsService->makeFolder($pathPlusRoot);

        if (!$created) {
            return ['success' => false, 'message' => 'Create ' . ($isFile ? 'file' : 'folder') . ' failed'];
        }

        $this->localFileStatsService->addItemPathStat($itemName, $privatePath, $publicPath, !$isFile);

        return ['success' => true, 'message' => 'Created ' . ($isFile ? 'file' : 'folder') . ' successfully'];
    }
}
