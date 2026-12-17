<?php

namespace App\Http\Controllers;

use App\Services\GallerySearchService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GallerySearchController extends Controller
{
    public function __construct(
        private readonly GallerySearchService $gallerySearchService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->gallerySearchService->search($request));
    }
}