<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { getPost, type GalleryRow, type PostRow } from '@/api/posts'
import MaterialIcon from '@/components/common/MaterialIcon.vue'
import PostExportImageCard from '@/components/post/PostExportImageCard.vue'
import PostPictureViewerModal from '@/components/post/PostPictureViewerModal.vue'
import type { PostMediaImage } from '@/components/post/post-media'
import LoadingIndicator from '@/components/gallery/LoadingIndicator.vue'
import {
  exportPostImages,
  triggerBrowserDownload,
} from '@/services/PostExportService'

interface Props {
  postId?: number | string
}

const props = defineProps<Props>()

const route = useRoute()
const router = useRouter()

const post = ref<PostRow | null>(null)
const loading = ref(false)
const loadError = ref<string | null>(null)
const exportError = ref<string | null>(null)
const exporting = ref(false)
const stripMetadata = ref(false)
const stripPrompts = ref(false)
const stripPlatformBannedWords = ref(true)

watch(stripMetadata, (enabled) => {
  if (enabled) {
    stripPrompts.value = false
  }
})

watch(stripPrompts, (enabled) => {
  if (enabled) {
    stripMetadata.value = false
  }
})
const selectedIds = ref<Set<number>>(new Set())
const pictureViewerOpen = ref(false)
const pictureViewerIndex = ref(0)

const resolvedPostId = computed(() => {
  if (props.postId !== undefined && props.postId !== null) {
    return Number(props.postId)
  }
  const raw = route.params.post_id
  const n = Number(raw)
  return Number.isFinite(n) ? n : null
})

const sortedImages = computed<GalleryRow[]>(() =>
  (post.value?.images ?? [])
    .slice()
    .sort(
      (a, b) =>
        (a.position ?? 0) - (b.position ?? 0) || a.id - b.id,
    )
    .filter((img) => Boolean(img.url)),
)

const selectedCount = computed(() => selectedIds.value.size)
const canExport = computed(
  () => selectedCount.value > 0 && !exporting.value && sortedImages.value.length > 0,
)

const pageTitle = computed(() => {
  const title = post.value?.title?.trim()
  return title ? `Export — ${title}` : 'Export post'
})

async function load(postId: number) {
  loading.value = true
  loadError.value = null
  post.value = null
  selectedIds.value = new Set()
  try {
    const row = await getPost(postId)
    post.value = row
    const visible = (row.images ?? [])
      .slice()
      .sort(
        (a, b) =>
          (a.position ?? 0) - (b.position ?? 0) || a.id - b.id,
      )
      .filter((img) => Boolean(img.url))
    selectedIds.value = new Set(visible.map((img) => img.id))
  } catch (err: unknown) {
    loadError.value =
      err instanceof Error ? err.message : 'Failed to load post.'
  } finally {
    loading.value = false
  }
}

watch(
  resolvedPostId,
  (id) => {
    if (id === null) {
      loadError.value = 'Invalid post.'
      return
    }
    void load(id)
  },
  { immediate: true },
)

function isSelected(id: number): boolean {
  return selectedIds.value.has(id)
}

function toggleSelection(id: number) {
  if (exporting.value) return
  const next = new Set(selectedIds.value)
  if (next.has(id)) {
    next.delete(id)
  } else {
    next.add(id)
  }
  selectedIds.value = next
}

function selectAll() {
  if (exporting.value) return
  selectedIds.value = new Set(sortedImages.value.map((img) => img.id))
}

function clearSelection() {
  if (exporting.value) return
  selectedIds.value = new Set()
}

function goBack() {
  const id = resolvedPostId.value
  if (id === null) {
    void router.push({ name: 'gallery-published' })
    return
  }
  void router.push({ name: 'post', params: { id: String(id) } })
}

async function runExport() {
  const postId = resolvedPostId.value
  if (postId === null || !canExport.value) return
  exportError.value = null
  exporting.value = true
  try {
    const galleryIds = sortedImages.value
      .filter((img) => selectedIds.value.has(img.id))
      .map((img) => img.id)
    const { blob, filename } = await exportPostImages(postId, galleryIds, {
      stripMetadata: stripMetadata.value,
      stripPrompts: stripPrompts.value,
      stripPlatformBannedWords: stripPlatformBannedWords.value,
    })
    triggerBrowserDownload(blob, filename)
  } catch (err: unknown) {
    exportError.value =
      err instanceof Error ? err.message : 'Export failed.'
  } finally {
    exporting.value = false
  }
}

function thumbUrl(img: GalleryRow): string {
  return img.thumbs?.['180x180'] ?? img.url ?? ''
}

const pictureViewerImages = computed<PostMediaImage[]>(() =>
  sortedImages.value.map((img) => ({
    id: img.id,
    url: img.url ?? '',
    thumbUrl: thumbUrl(img),
  })),
)

const pictureViewerGalleryRows = computed<(GalleryRow | null)[]>(() =>
  sortedImages.value.map((row) => row),
)

const pictureViewerAltText = computed(
  () => post.value?.title?.trim() || 'Post image',
)

function openPictureViewer(index: number) {
  if (exporting.value) return
  if (index < 0 || index >= pictureViewerImages.value.length) return
  pictureViewerIndex.value = index
  pictureViewerOpen.value = true
}

function closePictureViewer() {
  pictureViewerOpen.value = false
}
</script>

<template>
  <main class="app-page-inner create-post-page post-export-page">
    <header class="create-post-page__header">
      <div class="create-post-page__header-row">
        <div class="create-post-page__header-copy">
          <button
            type="button"
            class="post-export-page__back"
            @click="goBack"
          >
            <MaterialIcon name="arrow_back" size="1.1rem" />
            <span>Back to post</span>
          </button>
          <h1 class="create-post-page__title">{{ pageTitle }}</h1>
          <p class="create-post-page__subtitle">
            Select images to download as a ZIP file (original resolution).
          </p>
        </div>
      </div>
    </header>

    <LoadingIndicator v-if="loading" label="Loading post..." />

    <p
      v-else-if="loadError"
      class="create-post-page__alert create-post-page__alert--error"
      role="alert"
    >
      <MaterialIcon name="error" filled />
      <span>{{ loadError }}</span>
    </p>

    <p
      v-else-if="sortedImages.length === 0"
      class="create-post-page__subtitle"
      role="status"
    >
      This post has no images to export.
    </p>

    <template v-else>
      <p
        v-if="exportError"
        class="create-post-page__alert create-post-page__alert--error"
        role="alert"
      >
        <MaterialIcon name="error" filled />
        <span>{{ exportError }}</span>
      </p>

      <div class="create-post-page__layout">
        <section class="create-post-page__editor">
          <div class="create-post-page__section-header">
            <h2 class="create-post-page__section-title">Images</h2>
            <p class="create-post-page__section-hint mt-2 max-w-xl">
              Tap a card to include or exclude it from the export file.
            </p>
          </div>

          <div class="post-export-page__toolbar">
            <p class="post-export-page__selection-hint">
              {{ selectedCount }} of {{ sortedImages.length }} selected
            </p>
            <div class="post-export-page__toolbar-actions">
              <button
                type="button"
                class="post-export-page__toolbar-btn"
                :disabled="exporting"
                @click="selectAll"
              >
                Select all
              </button>
              <button
                type="button"
                class="post-export-page__toolbar-btn"
                :disabled="exporting || selectedCount === 0"
                @click="clearSelection"
              >
                Clear selection
              </button>
            </div>
          </div>

          <div class="post-export-grid">
            <PostExportImageCard
              v-for="(img, index) in sortedImages"
              :key="img.id"
              :index="index"
              :thumb-url="thumbUrl(img)"
              :alt-text="post?.title ?? 'Post image'"
              :selected="isSelected(img.id)"
              :disabled="exporting"
              @toggle="toggleSelection(img.id)"
              @preview="openPictureViewer(index)"
            />
          </div>
        </section>

        <div class="create-post-page__aside">
          <aside class="post-export-aside">
            <p class="post-export-aside__title">Export</p>
            <p class="post-export-aside__summary">
              {{
                selectedCount === 0
                  ? 'Select at least one image to enable export.'
                  : `${selectedCount} image${selectedCount === 1 ? '' : 's'} will be packed into a ZIP at full resolution${
                      stripMetadata
                        ? ' without embedded creation metadata'
                        : stripPrompts
                          ? ' with prompts removed from embedded SD data'
                          : stripPlatformBannedWords
                            ? ' with platform-flagged words removed from the positive prompt'
                            : ''
                    }.`
              }}
            </p>
            <label class="post-export-aside__option">
              <input
                v-model="stripMetadata"
                type="checkbox"
                class="post-export-aside__checkbox"
                :disabled="exporting"
              />
              <span class="post-export-aside__option-copy">
                <span class="post-export-aside__option-title">
                  Remove embedded image metadata
                </span>
                <span class="post-export-aside__option-hint">
                  Strips prompts, model info, and similar data from the exported
                  files only. Original images and database records are not
                  changed.
                </span>
              </span>
            </label>
            <label class="post-export-aside__option">
              <input
                v-model="stripPrompts"
                type="checkbox"
                class="post-export-aside__checkbox"
                :disabled="exporting"
              />
              <span class="post-export-aside__option-copy">
                <span class="post-export-aside__option-title">
                  Remove positive and negative prompts only
                </span>
                <span class="post-export-aside__option-hint">
                  Clears prompt text from Stable Diffusion PNG embeddings while
                  keeping model, sampler, steps, seed, and similar fields.
                  Original files and database records are not changed.
                </span>
              </span>
            </label>
            <label class="post-export-aside__option">
              <input
                v-model="stripPlatformBannedWords"
                type="checkbox"
                class="post-export-aside__checkbox"
                :disabled="exporting || stripMetadata || stripPrompts"
              />
              <span class="post-export-aside__option-copy">
                <span class="post-export-aside__option-title">
                  Remove platform-flagged words from positive prompt
                </span>
                <span class="post-export-aside__option-hint">
                  Strips terms that often trigger moderation on sites like
                  Civitai (e.g. age-related wording) from the positive prompt
                  only. Negative prompt, model, seed, and other parameters stay
                  intact. List is configurable on the API via
                  POST_EXPORT_PLATFORM_BANNED_WORDS.
                </span>
              </span>
            </label>
            <button
              type="button"
              class="post-export-aside__export-btn"
              :disabled="!canExport"
              @click="runExport"
            >
              <span
                v-if="exporting"
                class="post-export-aside__spinner"
                aria-hidden="true"
              />
              <span>{{ exporting ? 'Exporting…' : 'Export ZIP' }}</span>
            </button>
          </aside>
        </div>
      </div>
    </template>

    <div
      v-if="exporting"
      class="post-export-page__overlay"
      role="status"
      aria-live="polite"
      aria-busy="true"
    >
      <div class="post-export-page__overlay-spinner" aria-hidden="true" />
      <p class="post-export-page__overlay-label">Preparing archive…</p>
    </div>

    <PostPictureViewerModal
      v-if="pictureViewerOpen && pictureViewerImages.length > 0"
      v-model:current-index="pictureViewerIndex"
      :images="pictureViewerImages"
      :gallery-rows="pictureViewerGalleryRows"
      :alt-text="pictureViewerAltText"
      :initial-index="pictureViewerIndex"
      @close="closePictureViewer"
    />
  </main>
</template>

<style src="@/assets/styles/route-post-export.css"></style>