<script setup lang="ts">
import MaterialIcon from '@/components/common/MaterialIcon.vue'

interface Props {
  index: number
  thumbUrl: string
  altText: string
  selected: boolean
  disabled?: boolean
}

withDefaults(defineProps<Props>(), {
  disabled: false,
})

defineEmits<{
  toggle: []
  preview: []
}>()
</script>

<template>
  <div
    class="post-export-card"
    :class="{
      'post-export-card--selected': selected,
      'post-export-card--disabled': disabled,
    }"
  >
    <button
      type="button"
      class="post-export-card__select"
      :disabled="disabled"
      :aria-pressed="selected"
      :aria-label="`Image ${index + 1}, ${selected ? 'selected' : 'not selected'}`"
      @click="$emit('toggle')"
    >
      <img
        class="post-export-card__image"
        :src="thumbUrl"
        :alt="altText"
        loading="lazy"
        draggable="false"
      />
      <span
        class="post-export-card__check"
        :class="{ 'post-export-card__check--on': selected }"
        aria-hidden="true"
      >
        <span class="material-symbols-outlined">
          {{ selected ? 'check_box' : 'check_box_outline_blank' }}
        </span>
      </span>
      <span class="post-export-card__badge">{{ index + 1 }}</span>
    </button>
    <button
      type="button"
      class="post-export-card__view"
      :disabled="disabled"
      aria-label="View fullscreen"
      @click="$emit('preview')"
    >
      <MaterialIcon name="open_in_full" size="1.125rem" />
    </button>
  </div>
</template>