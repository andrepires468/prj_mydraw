<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import MaterialIcon from '@/components/common/MaterialIcon.vue'
import { useAuthStore } from '@/stores/auth'

interface Props {
  /** Scroll distance (px) before the control is shown. */
  revealAfterPx?: number
}

const props = withDefaults(defineProps<Props>(), {
  revealAfterPx: 400,
})

const auth = useAuthStore()
const visible = ref(false)
let rafId: number | null = null

const rootClass = computed(() => ({
  'back-to-top-button--above-fab': auth.isAdmin,
}))

function readScrollVisible(): boolean {
  if (typeof window === 'undefined') return false
  return window.scrollY > props.revealAfterPx
}

function onScroll() {
  if (rafId !== null) return
  rafId = window.requestAnimationFrame(() => {
    rafId = null
    visible.value = readScrollVisible()
  })
}

function scrollToTop() {
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

onMounted(() => {
  visible.value = readScrollVisible()
  window.addEventListener('scroll', onScroll, { passive: true })
})

onUnmounted(() => {
  window.removeEventListener('scroll', onScroll)
  if (rafId !== null) {
    window.cancelAnimationFrame(rafId)
  }
})
</script>

<template>
  <Transition name="back-to-top-button__reveal">
    <div
      v-if="visible"
      class="back-to-top-button"
      :class="rootClass"
    >
      <button
        type="button"
        class="back-to-top-button__btn"
        aria-label="Back to top"
        @click="scrollToTop"
      >
        <MaterialIcon name="arrow_upward" size="1.375rem" />
      </button>
    </div>
  </Transition>
</template>

<style src="@/assets/styles/components/back-to-top-button.css"></style>