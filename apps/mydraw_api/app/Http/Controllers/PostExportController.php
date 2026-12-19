<?php

namespace App\Http\Controllers;

use App\Services\PostExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PostExportController extends Controller
{
    public function __construct(private readonly PostExportService $postExportService)
    {
    }

    public function exportImages(Request $request, int $id): BinaryFileResponse
    {
        $this->validate($request, [
            'gallery_ids'     => 'required|array|min:1',
            'gallery_ids.*'   => 'integer|distinct|min:1',
            'strip_metadata'  => 'sometimes|boolean',
            'strip_prompts'   => 'sometimes|boolean',
            'strip_platform_banned_words' => 'sometimes|boolean',
        ]);

        return $this->postExportService->exportImages($request, $id);
    }
}