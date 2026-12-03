<?php

namespace App\Services;

use App\Exceptions\PersonalDriveExceptions\FileRenameException;
use App\Models\LocalFile;
use Illuminate\Support\Facades\DB;

class FileRenameService
{
    public function __construct(
        protected PathService $pathService,
        protected FileOperationsService $fileOperationsService,
    ) {
    }

    public function renameFile(LocalFile $file, string $newFilename): void
    {
        $itemPathName = $file->getFullPathFromContentRoot();
        $itemPublicDestPathName = $file->getFullPathFromContentRoot($newFilename);

        if ($this->fileOperationsService->fileExists($itemPublicDestPathName)) {
            throw FileRenameException::couldNotRename();
        }

        $this->fileOperationsService->move($itemPathName, $itemPublicDestPathName);
        if ($file->is_dir) {
            $this->updateDirChildrenRecursively($file, $newFilename);
        }

        $updated = $file->update(['filename' => $newFilename]);
        if (!$updated) {
            throw FileRenameException::couldNotUpdateIndex();
        }
    }

    public function updateDirChildrenRecursively(LocalFile $file, string $newFilename): void
    {
        $dirPublicPathname = $file->getPublicPathPlusName();
        $newFolderPublicPath = $file->getPublicPathPlusName($newFilename);
        // Keyset paging: each chunk rewrites public_path, the column the query filters on,
        // so offset paging would skip rows that slid back into already-read pages.
        LocalFile::getByPublicPathLikeSearch($dirPublicPathname)
            ->chunkById(
                100,
                function ($childFiles) use ($dirPublicPathname, $newFolderPublicPath) {
                    $updates = [];
                    foreach ($childFiles as $childFile) {
                        $newPublicPath = $newFolderPublicPath . substr(
                            $childFile->public_path,
                            strlen($dirPublicPathname)
                        );
                        $newPrivatePath = $this->pathService->genPrivatePathFromPublic($newPublicPath);
                        $updates [] = [
                            'id' => $childFile->id,
                            'public_path' => $newPublicPath,
                            'private_path' => $newPrivatePath
                        ];
                    }

                    foreach ($updates as $update) {
                        DB::table('local_files')
                            ->where('id', $update['id'])
                            ->update(
                                [
                                'public_path' => $update['public_path'], 'private_path' => $update['private_path']
                                ]
                            );
                    }
                }
            );
    }
}
