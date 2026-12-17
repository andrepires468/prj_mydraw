<script setup lang="ts">
import {
  computed,
  defineAsyncComponent,
  nextTick,
  onMounted,
  onUnmounted,
  ref,
  watch,
} from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import MaterialIcon from '@/components/common/MaterialIcon.vue'
import GalleryFilters from '@/components/gallery/GalleryFilters.vue'
import ImageSearchCard from '@/components/gallery/ImageSearchCard.vue'
import LoadingIndicator from '@/components/gallery/LoadingIndicator.vue'
import MasonryGrid from '@/components/gallery/MasonryGrid.vue'
import type { GallerySort } from '@/components/gallery/types'
import AppModal from '@/components/common/AppModal.vue'
import BackToTopButton from '@/components/layout/BackToTopButton.vue'
import PostPictureViewerModal from '@/components/post/PostPictureViewerModal.vue'
import type { PostMediaImage } from '@/components/post/post-media'
import {
  IMAGES_PAGE_INITIAL,
  IMAGES_PAGE_MORE,
} from '@/constants/imagesPagination'
import {
  searchGalleryImages,
  type ImageSearchPage,
  type ImageSearchRow,
} from '@/services/ImageSearchService'
import { useAuthStore } from '@/stores/auth'

const IMAGES_SORT_STORAGE_KEY = 'mydraw:images-sort:v1'
const SEARCH_MIN_LENGTH = 2
const SEARCH_DEBOUNCE_MS = 300

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const ImagesPostView = defineAsyncComponent(() => import('@/views/PostView.vue'))

function readStoredSort(): GallerySort {
  if (typeof window === 'undefined') return 'newest'
  try {
    const raw = window.localStorage.getItem(IMAGES_SORT_STORAGE_KEY)
    if (raw === 'newest' || raw === 'oldest') return raw
  } catch {
    /* storage unavailable */
  }
  return 'newest'
}

function writeStoredSort(value: GallerySort): void {
  if (typeof window === 'undefined') return
  try {
    window.localStorage.setItem(IMAGES_SORT_STORAGE_KEY, value)
  } catch {
    /* quota */
  }
}

const sort = ref<GallerySort>(readStoredSort())
const page = ref<ImageSearchPage | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const error = ref<string | null>(null)
const listHasMore = ref(false)
const nextOffset = ref(0)

const localSearch = ref('')
let searchDebounceTimer: ReturnType<typeof setTimeout> | null = null

const activeQuery = computed(() => {
  const raw = route.query.q
  return typeof raw === 'string' ? raw.trim() : ''
})

const searchReady = computed(() => activeQuery.value.length >= SEARCH_MIN_LENGTH)

const rows = computed(() => page.value?.data ?? [])

const isIdleState = computed(
  () => !searchReady.value && !loading.value && !error.value,
)

const isEmptyResults = computed(
  () =>
    searchReady.value
    && !loading.value
    && !error.value
    && rows.value.length === 0,
)

const activePostId = computed<number | null>(() => {
  if (route.name !== 'images-post') return null
  const rawId = route.params.id
  if (typeof rawId !== 'string') return null
  const parsed = Number(rawId)
  return Number.isFinite(parsed) ? parsed : null
})

const initialGalleryImageId = computed<number | null>(() => {
  const raw = route.query.image
  if (typeof raw !== 'string') return null
  const parsed = Number(raw)
  return Number.isFinite(parsed) ? parsed : null
})

const canOpenActivePostStandalone = computed(
  () => auth.isAdmin && activePostId.value !== null,
)

const pictureViewerOpen = ref(false)
const pictureViewerIndex = ref(0)
const pictureViewerRow = ref<ImageSearchRow | null>(null)

function resolveRowDisplayUrl(row: ImageSearchRow): string | null {
  return row.url ?? row.thumbs?.['320x320'] ?? row.thumbs?.['180x180'] ?? null
}

function cardImageUrl(row: ImageSearchRow): string | null {
  return row.thumbs?.['320x320'] ?? row.url ?? null
}

const pictureViewerImages = computed<PostMediaImage[]>(() => {
  const row = pictureViewerRow.value
  if (!row) return []
  const displayUrl = resolveRowDisplayUrl(row)
  if (!displayUrl) return []
  return [
    {
      id: row.id,
      url: displayUrl,
      thumbUrl: row.thumbs?.['180x180'] ?? displayUrl,
    },
  ]
})

const pictureViewerGalleryRows = computed(() =>
  pictureViewerRow.value ? [pictureViewerRow.value] : [],
)

const pictureViewerAlt = computed(
  () => pictureViewerRow.value?.post?.title ?? 'Image',
)

function listPayloadHasMore(payload: ImageSearchPage, perPageForChunk: number): boolean {
  if (payload.has_more === true) return true
  if (payload.has_more === false) return false
  return payload.data.length >= perPageForChunk
}

function resetListState(): void {
  page.value = null
  listHasMore.value = false
  nextOffset.value = 0
}

function syncLocalSearchFromRoute(): void {
  localSearch.value = activeQuery.value
}

function pushSearchQuery(term: string): void {
  const trimmed = term.trim()
  const query: Record<string, string> = {}
  if (trimmed.length >= SEARCH_MIN_LENGTH) {
    query.q = trimmed
  }
  void router.push({ name: 'images', query })
}

function scheduleSearchPush(term: string): void {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
  }
  searchDebounceTimer = setTimeout(() => {
    searchDebounceTimer = null
    pushSearchQuery(term)
  }, SEARCH_DEBOUNCE_MS)
}

function onLocalSearchInput(): void {
  scheduleSearchPush(localSearch.value)
}

const loadSentinelRef = ref<HTMLElement | null>(null)
let loadMoreObserver: IntersectionObserver | null = null

function detachLoadMoreObserver(): void {
  loadMoreObserver?.disconnect()
  loadMoreObserver = null
}

function attachLoadMoreObserver(): void {
  detachLoadMoreObserver()
  const el = loadSentinelRef.value
  if (!el) return
  loadMoreObserver = new IntersectionObserver(
    (entries) => {
      if (!entries.some((e) => e.isIntersecting)) return
      void loadMore()
    },
    { root: null, rootMargin: '280px 0px', threshold: 0 },
  )
  loadMoreObserver.observe(el)
}

async function loadInitial() {
  if (!searchReady.value) {
    resetListState()
    loading.value = false
    error.value = null
    return
  }

  const snapshot =
    page.value !== null
      ? {
          page: page.value,
          hasMore: listHasMore.value,
          offset: nextOffset.value,
        }
      : null

  loading.value = page.value === null
  loadingMore.value = false
  error.value = null
  if (page.value === null) {
    listHasMore.value = false
    nextOffset.value = 0
  }

  try {
    const nextPage = await searchGalleryImages(
      activeQuery.value,
      IMAGES_PAGE_INITIAL,
      sort.value,
      null,
    )
    page.value = nextPage
    nextOffset.value = nextPage.data.length
    listHasMore.value = listPayloadHasMore(nextPage, IMAGES_PAGE_INITIAL)
  } catch (err: unknown) {
    error.value = err instanceof Error ? err.message : 'Unknown error'
    if (snapshot) {
      page.value = snapshot.page
      listHasMore.value = snapshot.hasMore
      nextOffset.value = snapshot.offset
    }
  } finally {
    loading.value = false
    await nextTick()
    attachLoadMoreObserver()
  }
}

async function loadMore() {
  if (
    !searchReady.value
    || !listHasMore.value
    || loading.value
    || loadingMore.value
    || !page.value
  ) {
    return
  }

  loadingMore.value = true
  error.value = null
  try {
    const chunk = await searchGalleryImages(
      activeQuery.value,
      IMAGES_PAGE_MORE,
      sort.value,
      nextOffset.value,
    )
    const merged: ImageSearchPage = {
      ...chunk,
      data: [...page.value.data, ...chunk.data],
    }
    page.value = merged
    nextOffset.value = merged.data.length
    listHasMore.value = listPayloadHasMore(chunk, IMAGES_PAGE_MORE)
  } catch (err: unknown) {
    error.value = err instanceof Error ? err.message : 'Unknown error'
  } finally {
    loadingMore.value = false
  }
}

function openPictureViewer(row: ImageSearchRow) {
  const displayUrl = resolveRowDisplayUrl(row)
  if (!displayUrl) return
  pictureViewerRow.value = row
  pictureViewerIndex.value = 0
  pictureViewerOpen.value = true
}

function closePictureViewer() {
  pictureViewerOpen.value = false
  pictureViewerRow.value = null
}

function openPostModal(row: ImageSearchRow) {
  closePictureViewer()
  const postId = row.post?.id ?? row.post_id
  if (postId == null) return
  const query: Record<string, string> = {}
  if (activeQuery.value) {
    query.q = activeQuery.value
  }
  query.image = String(row.id)
  void router.push({
    name: 'images-post',
    params: { id: String(postId) },
    query,
  })
}

function closePostModal() {
  const query: Record<string, string> = {}
  if (activeQuery.value) {
    query.q = activeQuery.value
  }
  void router.push({ name: 'images', query })
}

watch(sort, () => {
  writeStoredSort(sort.value)
  resetListState()
  void loadInitial()
})

watch(activeQuery, () => {
  syncLocalSearchFromRoute()
  resetListState()
  void loadInitial()
})

watch(
  () => route.name,
  (name) => {
    if (name === 'images' || name === 'images-post') {
      syncLocalSearchFromRoute()
    }
  },
)

onMounted(() => {
  syncLocalSearchFromRoute()
  void loadInitial()
})

onUnmounted(() => {
  detachLoadMoreObserver()
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
  }
})
</script>

<template>
  <main class="app-page-inner app-page-inner--mobile-nav pt-12 w-full images-page">
    <header class="images-page__toolbar">
      <label class="images-page__search-wrap">
        <MaterialIcon name="search" size="1.125rem" aria-hidden="true" />
        <input
          v-model="localSearch"
          type="search"
          class="images-page__search-input"
          placeholder="Search image metadata..."
          autocomplete="off"
          @input="onLocalSearchInput"
        />
      </label>
      <GalleryFilters :sort="sort" @update:sort="sort = $event" />
    </header>

    <p v-if="isIdleState" class="images-page__hint">
      Enter at least {{ SEARCH_MIN_LENGTH }} characters to search prompts and
      generation metadata.
    </p>

    <p
      v-if="error"
      class="mb-6 text-sm text-on-error bg-error/10 border border-error/30 rounded-lg px-4 py-3"
    >
      Failed to load images: {{ error }}.
    </p>

    <p v-else-if="isEmptyResults" class="images-page__empty">
      No images match your search.
    </p>

    <MasonryGrid v-if="rows.length > 0" class="mb-8">
      <ImageSearchCard
        v-for="row in rows.filter((r) => cardImageUrl(r))"
        :key="row.id"
        :title="row.post?.title ?? 'Post'"
        :image-url="cardImageUrl(row)!"
        :image-alt="row.post?.title ?? 'Gallery image'"
        :author-name="row.post?.author_name"
        :author-avatar-url="row.post?.author_avatar_url"
        @open-viewer="openPictureViewer(row)"
        @open-post="openPostModal(row)"
      />
    </MasonryGrid>

    <div
      v-if="searchReady"
      ref="loadSentinelRef"
      class="gallery-load-sentinel h-px w-full shrink-0"
      aria-hidden="true"
    />

    <AppModal
      v-if="activePostId !== null"
      title="Post preview"
      @close="closePostModal"
    >
      <template #actions>
        <RouterLink
          v-if="canOpenActivePostStandalone"
          :to="{ name: 'post', params: { id: activePostId! } }"
          class="app-modal__open-window"
        >
          Open in full page
        </RouterLink>
      </template>

      <Suspense>
        <ImagesPostView
          :key="`${activePostId}-${initialGalleryImageId ?? ''}`"
          :post-id="activePostId"
          :initial-gallery-image-id="initialGalleryImageId ?? undefined"
          embedded
          @close="closePostModal"
        />
        <template #fallback>
          <LoadingIndicator label="Loading post..." />
        </template>
      </Suspense>
    </AppModal>

    <PostPictureViewerModal
      v-if="pictureViewerOpen && pictureViewerImages.length > 0"
      v-model:current-index="pictureViewerIndex"
      :images="pictureViewerImages"
      :gallery-rows="pictureViewerGalleryRows"
      :alt-text="pictureViewerAlt"
      :initial-index="pictureViewerIndex"
      @close="closePictureViewer"
    />

    <LoadingIndicator v-if="loading" label="Searching images..." />
    <LoadingIndicator
      v-else-if="loadingMore"
      label="Loading more images..."
    />

    <RouterView class="hidden" aria-hidden="true" />

    <BackToTopButton />
  </main>
</template>

<style src="@/assets/styles/route-images.css"></style>