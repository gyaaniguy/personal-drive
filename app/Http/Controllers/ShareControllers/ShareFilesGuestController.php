<?php

namespace App\Http\Controllers\ShareControllers;

use App\Exceptions\PersonalDriveExceptions\ShareFileException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\HandleGuestShareMiddleware;
use App\Http\Requests\DriveRequests\ShareFilesGuestPasswordRequest;
use App\Http\Requests\DriveRequests\ShareFilesGuestRequest;
use App\Models\LocalFile;
use App\Models\Share;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Inertia\Inertia;
use Inertia\Response;

class ShareFilesGuestController extends Controller
{
    public function index(ShareFilesGuestRequest $request): Response
    {
        $slug = $request->validated('slug');
        $path = $request->validated('path');
        $share = Share::whereBySlug($slug)->first();
        if (!$share) {
            throw ShareFileException::shareWrongPassword();
        }

        $folderExists = true;
        if ($path) {
            $folders = $share->sharedFoldersNamed(explode('/', $path)[0]);
            $files = $folders->flatMap(
                fn (LocalFile $folder) => LocalFile::modifyFileCollectionForGuest(
                    Share::getFilenamesByPath($share->id, $folder->getPublicPath() . $path),
                    $folder->public_path
                )
            );
            // The path starts with the shared folder's name, so it continues
            // below that folder's parent on disk.
            $folderExists = $folders->contains(
                fn (LocalFile $folder) => is_dir($folder->private_path . DIRECTORY_SEPARATOR . $path)
            );
        } else {
            $files = LocalFile::modifyFileCollectionForGuest(Share::getFilenamesBySlug($slug), null);
        }

        return Inertia::render(
            'Drive/ShareFilesGuestHome',
            [
            'files' => $files,
            'path' => '/shared/' . $slug . ($path ? '/' . $path : ''),
            'token' => csrf_token(),
            'guest' => 'on',
            'slug' => $slug,
            'folderExists' => $folderExists,
            ]
        );
    }

    public function passwordPage(ShareFilesGuestRequest $request): Response
    {
        $slug = $request->validated('slug');
        return Inertia('Drive/Shares/CheckSharePassword', ['slug' => $slug]);
    }

    public function checkPassword(ShareFilesGuestPasswordRequest $request): RedirectResponse
    {
        $slug = $request->validated('slug');
        $password = $request->validated('password');
        $share = Share::whereBySlug($slug)->first();

        if (!$share) {
            throw ShareFileException::shareWrongPassword();
            // Commented below. We do not want attacker to know share does not exist
            // throw ShareFileException::couldNotShare();
        }

        if (Hash::check($password, $share->password)) {
            Session::put("shared_{$slug}_authenticated", HandleGuestShareMiddleware::unlockToken($share));
            Session::put("share_id", $share->id);
            return redirect("/shared/$slug");
        }

        throw ShareFileException::shareWrongPassword();
    }
}
