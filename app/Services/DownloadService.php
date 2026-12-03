<?php

namespace App\Services;

use App\Exceptions\PersonalDriveExceptions\FetchFileException;
use Illuminate\Database\Eloquent\Collection;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

class DownloadService
{
    /**
     * @throws FetchFileException
     */
    public function generateDownloadPath(Collection $localFiles, bool $hideParentFolders = false): string
    {
        if ($this->isSingleFile($localFiles)) {
            return $localFiles[0]->getPrivatePathNameForFile();
        }

        return $this->createZipFile($localFiles, $hideParentFolders);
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
     */
    public function createZipFile(Collection $localFiles, bool $hideParentFolders = false): string
    {
        $outputZipPath = '/tmp' . DS .
            'personal_drive_' . uniqid('', true) . '_' . now()->format('Y_m_d') . '.zip';

        $zip = new ZipArchive();

        if ($zip->open($outputZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw FetchFileException::couldNotZip();
        }

        $commonFolder = $hideParentFolders ? $this->commonParentFolder($localFiles) : '';

        foreach ($localFiles as $localFile) {
            $pathName = $localFile->getPrivatePathNameForFile();
            if (!is_readable($pathName)) {
                throw $this->missingFileException($zip, $outputZipPath);
            }

            if (is_dir($pathName)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($pathName),
                    RecursiveIteratorIterator::SELF_FIRST
                );

                foreach ($iterator as $file) {
                    if ($file->isDir()) {
                        continue;
                    }

                    $filePath = $file->getRealPath();
                    if ($filePath === false || !is_readable($filePath)) {
                        throw $this->missingFileException($zip, $outputZipPath);
                    }

                    $relativePath = $localFile->filename . '/' . $iterator->getSubPathname();

                    $zip->addFile($filePath, $relativePath);
                }
            } else {
                $archivePath = str_replace(DS, '/', $localFile->getPublicPathPlusName());
                if ($commonFolder !== '') {
                    $archivePath = substr($archivePath, strlen($commonFolder) + 1);
                }
                $zip->addFile($pathName, $archivePath);
            }
        }

        $zip->close();

        return $outputZipPath;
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

    private function missingFileException(ZipArchive $zip, string $outputZipPath): FetchFileException
    {
        $zip->close();
        @unlink($outputZipPath);

        return FetchFileException::notFoundDownload();
    }
}
