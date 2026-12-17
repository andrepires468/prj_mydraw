<?php

namespace App\Services;

use App\Models\Gallery;
use App\Models\Post;
use App\Support\PostListCache;
use App\Support\StorageObjectUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class GallerySearchService
{
    private const MIN_QUERY_LENGTH = 2;

    /**
     * Busca imagens publicadas pelo texto em `gallery.metadata_raw` apenas.
     *
     * @return array<string, mixed>
     */
    public function search(Request $request): array
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < self::MIN_QUERY_LENGTH) {
            return $this->emptyPayload($request);
        }

        $perPage = (int) $request->input('per_page', 20);
        $perPage = max(1, min($perPage, 50));
        $hasOffsetParam = $request->query('offset') !== null && $request->query('offset') !== '';
        $offset = $hasOffsetParam ? max(0, (int) $request->query('offset')) : 0;
        $sort = $this->resolveSort($request);
        $tokens = $this->tokenize($q);

        if ($tokens === []) {
            return $this->emptyPayload($request, $perPage, $offset);
        }

        $cacheTtl = max(0, (int) env('POSTS_LIST_CACHE_TTL_SECONDS', 15));
        $cacheKey = sprintf(
            'gallery:search:v1:q:%s:sort:%s:o%d:pp%d:gv%d',
            sha1(mb_strtolower($q)),
            $sort,
            $offset,
            $perPage,
            PostListCache::globalVersion(),
        );

        if ($cacheTtl > 0) {
            return Cache::remember(
                $cacheKey,
                Carbon::now()->addSeconds($cacheTtl),
                fn () => $this->queryPayload($tokens, $perPage, $offset, $sort),
            );
        }

        return $this->queryPayload($tokens, $perPage, $offset, $sort);
    }

    /**
     * @param  array<int, string>  $tokens
     * @return array<string, mixed>
     */
    private function queryPayload(array $tokens, int $perPage, int $offset, string $sort): array
    {
        $query = $this->buildSearchQuery($tokens, $sort);

        /** @var Collection<int, Gallery> $chunk */
        $chunk = $query->skip($offset)->take($perPage + 1)->get();
        $hasMore = $chunk->count() > $perPage;
        $items = $chunk->take($perPage);

        $data = $items->map(fn (Gallery $row) => $this->transformRow($row))->values()->all();

        return [
            'data'           => $data,
            'current_page'   => 1,
            'per_page'       => $perPage,
            'has_more'       => $hasMore,
            'first_page_url' => null,
            'next_page_url'  => null,
            'path'           => null,
            'prev_page_url'  => null,
        ];
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function buildSearchQuery(array $tokens, string $sort): Builder
    {
        $query = Gallery::query()
            ->from('gallery')
            ->join('posts', 'posts.id', '=', 'gallery.post_id')
            ->join('users', 'users.Id', '=', 'posts.user_id')
            ->where('posts.status', Post::STATUS_PUBLISHED)
            ->where('users.IsAdmin', true)
            ->whereNotNull('gallery.metadata_raw')
            ->select('gallery.*')
            ->selectRaw('posts.title as joined_post_title')
            ->selectRaw('posts.id as joined_post_id')
            ->selectRaw('users.Name as joined_author_name')
            ->selectRaw('users.AvatarKey as joined_author_avatar_key');

        foreach ($tokens as $token) {
            $like = '%'.$this->escapeLike($token).'%';
            $query->whereRaw(
                'LOWER(CAST(gallery.metadata_raw AS CHAR)) LIKE LOWER(?)',
                [$like],
            );
        }

        if ($sort === 'oldest') {
            $query
                ->orderByDesc('posts.sort_order')
                ->orderByDesc('posts.id')
                ->orderByDesc('gallery.position')
                ->orderByDesc('gallery.id');
        } else {
            $query
                ->orderBy('posts.sort_order')
                ->orderBy('posts.id')
                ->orderBy('gallery.position')
                ->orderBy('gallery.id');
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function transformRow(Gallery $row): array
    {
        $attrs = $row->getAttributes();
        $authorKey = $attrs['joined_author_avatar_key'] ?? null;
        $authorName = $attrs['joined_author_name'] ?? null;

        $postId = (int) ($attrs['joined_post_id'] ?? $row->post_id ?? 0);
        $postTitle = trim((string) ($attrs['joined_post_title'] ?? ''));

        unset(
            $attrs['joined_post_title'],
            $attrs['joined_post_id'],
            $attrs['joined_author_name'],
            $attrs['joined_author_avatar_key'],
        );

        $row->setRawAttributes($attrs, true);

        $serialized = $row->toArray();
        $serialized['post'] = [
            'id'                => $postId,
            'title'             => $postTitle !== '' ? $postTitle : 'Post',
            'author_name'       => is_string($authorName) ? $authorName : null,
            'author_avatar_url' => StorageObjectUrl::urlForKey(
                is_string($authorKey) && $authorKey !== '' ? $authorKey : null,
            ),
        ];

        return $serialized;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @return array<int, string>
     */
    private function tokenize(string $q): array
    {
        $parts = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return [];
        }

        $out = [];
        foreach ($parts as $part) {
            $t = trim($part);
            if ($t !== '') {
                $out[] = $t;
            }
        }

        return $out;
    }

    private function resolveSort(Request $request): string
    {
        $raw = strtolower((string) $request->query('sort', 'newest'));

        return in_array($raw, ['newest', 'oldest'], true) ? $raw : 'newest';
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPayload(Request $request, ?int $perPage = null, ?int $offset = null): array
    {
        $per = $perPage ?? max(1, min((int) $request->input('per_page', 20), 50));

        return [
            'data'           => [],
            'current_page'   => 1,
            'per_page'       => $per,
            'has_more'       => false,
            'first_page_url' => null,
            'next_page_url'  => null,
            'path'           => null,
            'prev_page_url'  => null,
        ];
    }
}