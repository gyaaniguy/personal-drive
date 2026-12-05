<?php

namespace App\Http\Controllers\DriveControllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\DriveRequests\SearchRequest;
use App\Models\LocalFile;
use App\Services\FavoriteService;
use Inertia\Inertia;
use Illuminate\Http\JsonResponse;
use Inertia\Response;

class SearchFilesController extends Controller
{
    // Every result is loaded and sent in one page: without a cap, a common
    // term on a large drive exhausts the memory limit.
    private const MAX_RESULTS = 10000;

    public function index(SearchRequest $request, FavoriteService $favoriteService): Response
    {
        $searchQuery = $request->validated('query') ?? '/';

        // One row over the cap tells whether matches were left out.
        $matches = LocalFile::searchFiles($searchQuery)->limit(self::MAX_RESULTS + 1)->get();
        $props = [
            'files' => LocalFile::modifyFileCollectionForDrive($matches->take(self::MAX_RESULTS)),
            'favorites' => $favoriteService->list(),
            'searchResults' => true,
            'folderExists' => true,
        ];
        if ($matches->count() > self::MAX_RESULTS) {
            $props['flash'] = [
                'message' => 'Showing the first ' . self::MAX_RESULTS
                    . ' results. Refine your search to see the rest.',
                'status' => 'warning',
            ];
        }

        return Inertia::render('Drive/DriveHome', $props);
    }

    public function folders(SearchRequest $request): JsonResponse
    {
        $folders = LocalFile::searchFolders($request->validated('query'));

        return response()->json($folders);
    }
}
