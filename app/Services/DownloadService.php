<?php

namespace App\Services;

use App\Exceptions\PersonalDriveExceptions\FetchFileException;
use Illuminate\Database\Eloquent\Collection;
use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipStream\ZipStream;

class DownloadService
{
    /**
     * Path of the file to send as is, or null when the selection is sent as a zip.
     */
    public function generateDownloadPath(Collection $localFiles): ?string
    {
        if (!$this->isSingleFile($localFiles)) {
            return null;
        }

        return $localFiles[0]->getPrivatePathNameForFile();
    }

    public function isSingleFile(Collection $localFiles): bool
    {
        return count($localFiles) === 1 && ! $localFiles[0]->is_dir;
    }

    /**
     * @param bool $hideParentFolders When true (guest downloads), file entries are
     *                                stored relative to the folder that contains all
     *                                selected files, so the zip does not reveal the
     *                                names of the folders above it.
     * @return (Closure(): void)|null Writes the zip to the output while the client reads it,
     *                                so no archive is kept on disk and a client that leaves
     *                                stops the work. Null when there is nothing to zip.
     * @throws FetchFileException
     */
    public function createZipFile(Collection $localFiles, bool $hideParentFolders = false): ?Closure
    {
        $entries = $this->zipEntries($localFiles, $hideParentFolders);
        if ($entries === []) {
            return null;
        }

        return fn () => $this->writeZip($entries);
    }

    public function zipFileName(): string
    {
        return 'personal_drive_' . uniqid('', true) . '_' . now()->format('Y_m_d') . '.zip';
    }

    /**
     * Listed before anything is sent, so a missing selected file still gets an error response.
     * A repeated entry name keeps the last file, as ZipArchive did.
     *
     * @return array<array-key, string> entry name => file path
     * @throws FetchFileException
     */
    private function zipEntries(Collection $localFiles, bool $hideParentFolders): array
    {
        $entries = [];
        $commonFolder = $hideParentFolders ? $this->commonParentFolder($localFiles) : '';

        foreach ($localFiles as $localFile) {
            $pathName = $localFile->getPrivatePathNameForFile();
            if (!is_readable($pathName)) {
                throw FetchFileException::notFoundDownload();
            }

            if (is_dir($pathName)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($pathName),
                    RecursiveIteratorIterator::SELF_FIRST,
                    RecursiveIteratorIterator::CATCH_GET_CHILD
                );

                foreach ($iterator as $file) {
                    if ($file->isDir()) {
                        continue;
                    }

                    // One entry that cannot be read (dangling symlink, no read
                    // permission) is left out so the rest of the folder still downloads.
                    $filePath = $file->getRealPath();
                    if ($filePath === false || !is_readable($filePath)) {
                        continue;
                    }

                    $relativePath = $localFile->filename . '/' . $iterator->getSubPathname();

                    $entries[$relativePath] = $filePath;
                }
            } else {
                $archivePath = str_replace(DS, '/', $localFile->getPublicPathPlusName());
                if ($commonFolder !== '') {
                    $archivePath = substr($archivePath, strlen($commonFolder) + 1);
                }
                $entries[$archivePath] = $pathName;
            }
        }

        return $entries;
    }

    /**
     * @param array<array-key, string> $entries entry name => file path
     */
    private function writeZip(array $entries): void
    {
        // Compressing a large selection takes longer than max_execution_time;
        // a timeout here would cut the zip off after "200 OK" was already sent.
        set_time_limit(0);

        $zip = new ZipStream(sendHttpHeaders: false);
        foreach ($entries as $entryName => $filePath) {
            $zip->addFileFromPath((string) $entryName, $filePath);
        }
        $zip->finish();
    }

    /**
     * Deepest folder that contains every selected file,
     * e.g. "a/b" for the files "a/b/x.txt" and "a/b/c/y.txt".
     * Selected directories are skipped: their entries are already stored
     * relative to their own parent folder.
     */
    private function commonParentFolder(Collection $localFiles): string
    {
        $common = null;

        foreach ($localFiles as $localFile) {
            if ($localFile->is_dir) {
                continue;
            }

            $publicPath = str_replace(DS, '/', (string) $localFile->public_path);
            $segments = $publicPath === '' ? [] : explode('/', $publicPath);

            if ($common === null) {
                $common = $segments;
                continue;
            }

            $length = 0;
            while (
                $length < count($common)
                && $length < count($segments)
                && $common[$length] === $segments[$length]
            ) {
                $length++;
            }
            $common = array_slice($common, 0, $length);
        }

        return implode('/', $common ?? []);
    }
}
