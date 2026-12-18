<script setup lang="ts">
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
}>()
</script>

<template>
  <button
    type="button"
    class="post-export-card"
    :class="{ 'post-export-card--selected': selected }"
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
</template>