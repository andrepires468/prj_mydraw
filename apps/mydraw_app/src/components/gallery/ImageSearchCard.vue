<script setup lang="ts">
import { computed, ref } from 'vue'
import MaterialIcon from '@/components/common/MaterialIcon.vue'

interface Props {
  title: string
  imageUrl: string
  imageAlt: string
  authorAvatarUrl?: string | null
  authorName?: string | null
}

const props = withDefaults(defineProps<Props>(), {
  authorAvatarUrl: null,
  authorName: null,
})

const emit = defineEmits<{
  openViewer: []
  openPost: []
}>()

const imageFailed = ref(false)
const authorAvatarFailed = ref(false)

const showAuthorAvatar = computed(
  () => Boolean(props.authorAvatarUrl) && !authorAvatarFailed.value,
)

const categoryInitial = computed(() => {
  const name = props.authorName?.trim()
  if (!name) return '?'
  return name.charAt(0).toUpperCase()
})

function onImageError() {
  imageFailed.value = true
}

function onOpenViewerClick() {
  if (!imageFailed.value) {
    emit('openViewer')
  }
}

function onOpenPostClick() {
  emit('openPost')
}
</script>

<template>
  <article class="image-search-card">
    <div class="image-search-card__media">
      <button
        v-if="!imageFailed"
        type="button"
        class="image-search-card__image-btn"
        :aria-label="`Open image from ${title}`"
        @click="onOpenViewerClick"
      >
        <img
          :src="imageUrl"
          :alt="imageAlt"
          class="image-search-card__image"
          loading="lazy"
          decoding="async"
          @error="onImageError"
        />
      </button>
      <div v-else class="image-search-card__placeholder">
        <MaterialIcon name="broken_image" />
        <span>Image unavailable</span>
      </div>

      <button
        type="button"
        class="image-search-card__post-btn"
        aria-label="Open post"
        @click="onOpenPostClick"
      >
        <MaterialIcon name="collections" size="1.125rem" />
        <span>Open post</span>
      </button>
    </div>

    <footer class="image-search-card__footer">
      <span class="image-search-card__avatar" aria-hidden="true">
        <img
          v-if="showAuthorAvatar"
          :src="authorAvatarUrl!"
          alt=""
          class="image-search-card__avatar-img"
          @error="authorAvatarFailed = true"
        />
        <span v-else class="image-search-card__avatar-fallback">
          {{ categoryInitial }}
        </span>
      </span>
      <h2 class="image-search-card__title">{{ title }}</h2>
    </footer>
  </article>
</template>