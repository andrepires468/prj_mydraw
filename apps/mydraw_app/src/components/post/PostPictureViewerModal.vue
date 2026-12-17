<script setup lang="ts">
import {
  computed,
  onBeforeUnmount,
  onMounted,
  ref,
  watch,
} from 'vue'
import MaterialIcon from '@/components/common/MaterialIcon.vue'
import type { GalleryRow } from '@/api/posts'
import { registerBackHandler } from '@/utils/backHandlerStack'
import type { PostMediaImage } from './post-media'

const ORIGINAL_ZOOM_MIN_RATIO = 0.5
const ORIGINAL_ZOOM_MAX_RATIO = 1.75
const DEFAULT_FIT_SCALE = 1
const SCALE_EPSILON = 0.02
const SWIPE_THRESHOLD = 48
const CLICK_MAX_MOVE = 10
const CLICK_MAX_MS = 460
const WHEEL_ZOOM_INTENSITY = 0.002
const WHEEL_ZOOM_LERP = 0.22
const WHEEL_ZOOM_STOP_EPS = 0.0006

interface Props {
  images: PostMediaImage[]
  altText: string
  initialIndex?: number
  currentIndex?: number
  galleryRows?: (GalleryRow | null)[] | null
}

const props = withDefaults(defineProps<Props>(), {
  initialIndex: 0,
  currentIndex: undefined,
  galleryRows: undefined,
})

const emit = defineEmits<{
  close: []
  'update:currentIndex': [value: number]
}>()

const internalIndex = ref(props.initialIndex)
const scale = ref(1)
const panX = ref(0)
const panY = ref(0)
const dragX = ref(0)
const isAnimating = ref(false)
const failedIds = ref<Set<number | string>>(new Set())

const viewportRef = ref<HTMLElement | null>(null)
const imageRef = ref<HTMLImageElement | null>(null)

const current = computed<number>({
  get: () =>
    props.currentIndex !== undefined ? props.currentIndex : internalIndex.value,
  set: (value: number) => {
    internalIndex.value = value
    emit('update:currentIndex', value)
  },
})

const activeImage = computed(() => props.images[current.value] ?? null)
const hasMultiple = computed(() => props.images.length > 1)
const activeFailed = computed(
  () => !!activeImage.value && failedIds.value.has(activeImage.value.id),
)

const activeRating = computed<string | null>(() => {
  const rows = props.galleryRows
  if (!rows?.length) return null
  const row = rows[current.value]
  const r = row?.ai_rating
  return typeof r === 'string' && r.trim() !== '' ? r.trim() : null
})

const isZoomed = computed(
  () =>
    Math.abs(scale.value - DEFAULT_FIT_SCALE) >= SCALE_EPSILON
    || Math.abs(panX.value) >= 1
    || Math.abs(panY.value) >= 1,
)

const imageTransform = computed(() => {
  const parts = [
    `translate3d(${panX.value + dragX.value}px, ${panY.value}px, 0)`,
    `scale(${scale.value})`,
  ]
  return parts.join(' ')
})

const imageClass = computed(() => ({
  'post-picture-viewer__image--zoomable': !isZoomed.value,
  'post-picture-viewer__image--zoomed': isZoomed.value,
}))

let previousOverflow = ''
let unregisterBack: (() => void) | undefined

type PointerSnapshot = {
  id: number
  x: number
  y: number
}

const activePointers = new Map<number, PointerSnapshot>()
let gestureMode: 'none' | 'pan' | 'swipe' | 'pinch' = 'none'
let pointerStartX = 0
let pointerStartY = 0
let pointerStartTime = 0
let panStartX = 0
let panStartY = 0
let pinchStartDistance = 0
let pinchStartScale = 1
let wheelTargetScale = DEFAULT_FIT_SCALE
let wheelAnimFrame: number | null = null

function stopWheelZoomAnimation() {
  if (wheelAnimFrame !== null) {
    window.cancelAnimationFrame(wheelAnimFrame)
    wheelAnimFrame = null
  }
}

function syncWheelTargetToScale() {
  wheelTargetScale = scale.value
}

function stepWheelZoom() {
  const diff = wheelTargetScale - scale.value
  if (Math.abs(diff) < WHEEL_ZOOM_STOP_EPS) {
    applyScale(wheelTargetScale)
    wheelAnimFrame = null
    return
  }

  applyScale(scale.value + diff * WHEEL_ZOOM_LERP)
  wheelAnimFrame = window.requestAnimationFrame(stepWheelZoom)
}

function scheduleWheelZoomAnimation() {
  if (wheelAnimFrame !== null) return
  wheelAnimFrame = window.requestAnimationFrame(stepWheelZoom)
}

function resetTransform(animate = false) {
  stopWheelZoomAnimation()
  isAnimating.value = animate
  scale.value = DEFAULT_FIT_SCALE
  panX.value = 0
  panY.value = 0
  dragX.value = 0
  syncWheelTargetToScale()
  if (animate) {
    window.setTimeout(() => {
      isAnimating.value = false
    }, 220)
  }
}

function clampPan() {
  const viewport = viewportRef.value
  if (!viewport || scale.value <= DEFAULT_FIT_SCALE + SCALE_EPSILON) {
    panX.value = 0
    panY.value = 0
    return
  }
  const maxX = ((scale.value - 1) * viewport.clientWidth) / 2
  const maxY = ((scale.value - 1) * viewport.clientHeight) / 2
  panX.value = Math.max(-maxX, Math.min(maxX, panX.value))
  panY.value = Math.max(-maxY, Math.min(maxY, panY.value))
}

function distance(a: PointerSnapshot, b: PointerSnapshot): number {
  const dx = a.x - b.x
  const dy = a.y - b.y
  return Math.hypot(dx, dy)
}

function goTo(index: number) {
  if (index < 0 || index >= props.images.length) return
  current.value = index
  resetTransform(true)
}

function prev() {
  if (!hasMultiple.value) return
  goTo((current.value - 1 + props.images.length) % props.images.length)
}

function next() {
  if (!hasMultiple.value) return
  goTo((current.value + 1) % props.images.length)
}

function isAtDefaultView(): boolean {
  return (
    Math.abs(scale.value - DEFAULT_FIT_SCALE) < SCALE_EPSILON
    && Math.abs(panX.value) < 1
    && Math.abs(panY.value) < 1
  )
}

/** Fator de escala do fit na tela (1) até 100% do tamanho natural da imagem. */
function readFitToNaturalScale(): number {
  const img = imageRef.value
  if (!img) return DEFAULT_FIT_SCALE

  const { naturalWidth, naturalHeight } = img
  if (naturalWidth <= 0 || naturalHeight <= 0) return DEFAULT_FIT_SCALE

  const rect = img.getBoundingClientRect()
  if (rect.width <= 0 || rect.height <= 0) return DEFAULT_FIT_SCALE

  const fitWidth = rect.width / scale.value
  const fitHeight = rect.height / scale.value
  const scaleX = naturalWidth / fitWidth
  const scaleY = naturalHeight / fitHeight
  return Math.max(scaleX, scaleY)
}

function getZoomLimits(): { min: number; max: number } {
  const naturalAtFit = readFitToNaturalScale()
  return {
    min: ORIGINAL_ZOOM_MIN_RATIO * naturalAtFit,
    max: ORIGINAL_ZOOM_MAX_RATIO * naturalAtFit,
  }
}

function clampScale(value: number): number {
  const { min, max } = getZoomLimits()
  return Math.max(min, Math.min(max, value))
}

function applyScale(nextScale: number) {
  scale.value = clampScale(nextScale)
  if (scale.value <= DEFAULT_FIT_SCALE + SCALE_EPSILON) {
    panX.value = 0
    panY.value = 0
  } else {
    clampPan()
  }
}

function zoomToNatural100(animate = false) {
  const targetScale = readFitToNaturalScale()
  if (Math.abs(targetScale - DEFAULT_FIT_SCALE) < SCALE_EPSILON) return

  stopWheelZoomAnimation()
  syncWheelTargetToScale()
  isAnimating.value = animate
  applyScale(targetScale)

  if (animate) {
    window.setTimeout(() => {
      isAnimating.value = false
    }, 220)
  }
}

function toggleClickZoom() {
  if (!isAtDefaultView()) {
    resetTransform(true)
    return
  }
  zoomToNatural100(true)
}

function tryToggleZoomFromPointerUp(
  moved: number,
  elapsed: number,
  gesture: typeof gestureMode,
) {
  if (gesture === 'pinch') return
  if (moved > CLICK_MAX_MOVE || elapsed > CLICK_MAX_MS) return
  toggleClickZoom()
}

function normalizeWheelDelta(event: WheelEvent): number {
  let { deltaY } = event
  if (event.deltaMode === WheelEvent.DOM_DELTA_LINE) {
    deltaY *= 16
  } else if (event.deltaMode === WheelEvent.DOM_DELTA_PAGE) {
    const viewport = viewportRef.value
    deltaY *= viewport?.clientHeight ?? 480
  }
  return deltaY
}

function onWheel(event: WheelEvent) {
  if (activeFailed.value || !imageRef.value) return
  event.preventDefault()
  isAnimating.value = false

  if (wheelAnimFrame === null) {
    syncWheelTargetToScale()
  }

  const deltaY = normalizeWheelDelta(event)
  const factor = Math.exp(-deltaY * WHEEL_ZOOM_INTENSITY)
  wheelTargetScale = clampScale(wheelTargetScale * factor)
  scheduleWheelZoomAnimation()
}

function finishSwipe() {
  const offset = dragX.value
  dragX.value = 0
  isAnimating.value = true

  if (Math.abs(offset) >= SWIPE_THRESHOLD) {
    if (offset < 0) next()
    else prev()
  }

  window.setTimeout(() => {
    isAnimating.value = false
  }, 220)
}

function onPointerDown(event: PointerEvent) {
  if (event.pointerType === 'mouse' && event.button !== 0) return

  stopWheelZoomAnimation()
  syncWheelTargetToScale()

  viewportRef.value?.setPointerCapture(event.pointerId)
  activePointers.set(event.pointerId, {
    id: event.pointerId,
    x: event.clientX,
    y: event.clientY,
  })

  if (activePointers.size === 1) {
    pointerStartX = event.clientX
    pointerStartY = event.clientY
    pointerStartTime = Date.now()
    panStartX = panX.value
    panStartY = panY.value
    gestureMode = isZoomed.value ? 'pan' : 'swipe'
    isAnimating.value = false
    return
  }

  if (activePointers.size === 2) {
    const pts = [...activePointers.values()]
    pinchStartDistance = distance(pts[0], pts[1])
    pinchStartScale = scale.value
    gestureMode = 'pinch'
    dragX.value = 0
  }
}

function onPointerMove(event: PointerEvent) {
  const existing = activePointers.get(event.pointerId)
  if (!existing) return

  activePointers.set(event.pointerId, {
    ...existing,
    x: event.clientX,
    y: event.clientY,
  })

  if (gestureMode === 'pinch' && activePointers.size >= 2) {
    const pts = [...activePointers.values()].slice(0, 2)
    const dist = distance(pts[0], pts[1])
    if (pinchStartDistance <= 0) return
    const ratio = dist / pinchStartDistance
    applyScale(pinchStartScale * ratio)
    return
  }

  if (activePointers.size !== 1) return

  const dx = event.clientX - pointerStartX
  const dy = event.clientY - pointerStartY

  if (gestureMode === 'pan' || isZoomed.value) {
    panX.value = panStartX + dx
    panY.value = panStartY + dy
    clampPan()
    return
  }

  if (gestureMode === 'swipe') {
    let nextDrag = dx
    if (!hasMultiple.value) {
      nextDrag = dx * 0.25
    } else if (current.value === 0 && dx > 0) {
      nextDrag = dx * 0.35
    } else if (current.value === props.images.length - 1 && dx < 0) {
      nextDrag = dx * 0.35
    }
    dragX.value = nextDrag
  }
}

function onPointerUp(event: PointerEvent) {
  activePointers.delete(event.pointerId)
  viewportRef.value?.releasePointerCapture(event.pointerId)

  if (activePointers.size === 1 && gestureMode === 'pinch') {
    const remaining = [...activePointers.values()][0]
    pointerStartX = remaining.x
    pointerStartY = remaining.y
    panStartX = panX.value
    panStartY = panY.value
    gestureMode = isZoomed.value ? 'pan' : 'swipe'
    return
  }

  if (activePointers.size > 0) return

  const elapsed = Date.now() - pointerStartTime
  const dx = event.clientX - pointerStartX
  const dy = event.clientY - pointerStartY
  const moved = Math.hypot(dx, dy)

  if (gestureMode === 'swipe' && !isZoomed.value) {
    if (Math.abs(dx) >= SWIPE_THRESHOLD) {
      finishSwipe()
    } else {
      dragX.value = 0
      tryToggleZoomFromPointerUp(moved, elapsed, gestureMode)
    }
  } else {
    tryToggleZoomFromPointerUp(moved, elapsed, gestureMode)
  }

  gestureMode = 'none'
}

function onPointerCancel(event: PointerEvent) {
  activePointers.delete(event.pointerId)
  if (activePointers.size === 0) {
    gestureMode = 'none'
    if (!isZoomed.value) dragX.value = 0
  }
}

function onError(id: number | string) {
  failedIds.value = new Set(failedIds.value).add(id)
}

function close() {
  emit('close')
}

function handleKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    event.stopImmediatePropagation()
    close()
    return
  }
  if (event.key === 'ArrowRight') {
    event.preventDefault()
    event.stopPropagation()
    event.stopImmediatePropagation()
    next()
    return
  }
  if (event.key === 'ArrowLeft') {
    event.preventDefault()
    event.stopPropagation()
    event.stopImmediatePropagation()
    prev()
  }
}

watch(
  () => props.images,
  () => {
    failedIds.value = new Set()
    resetTransform()
  },
)

watch(current, () => {
  resetTransform()
})

onMounted(() => {
  previousOverflow = document.body.style.overflow
  document.body.style.overflow = 'hidden'
  document.addEventListener('keydown', handleKeydown, true)
  unregisterBack = registerBackHandler(() => close())
  internalIndex.value = props.initialIndex
})

onBeforeUnmount(() => {
  stopWheelZoomAnimation()
  unregisterBack?.()
  document.body.style.overflow = previousOverflow
  document.removeEventListener('keydown', handleKeydown, true)
})
</script>

<template>
  <Teleport to="body">
    <Transition name="post-picture-viewer__fade" appear>
      <div
        class="post-picture-viewer"
        role="dialog"
        aria-modal="true"
        aria-label="Image viewer"
      >
        <button
          type="button"
          class="post-picture-viewer__close"
          aria-label="Close image viewer"
          @click="close"
        >
          <MaterialIcon name="close" size="1.25rem" />
        </button>

        <div class="post-picture-viewer__stage">
          <div
            ref="viewportRef"
            class="post-picture-viewer__viewport"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointercancel="onPointerCancel"
            @wheel.prevent="onWheel"
          >
            <img
              v-if="activeImage && !activeFailed"
              ref="imageRef"
              :key="activeImage.id"
              class="post-picture-viewer__image"
              :class="imageClass"
              :src="activeImage.url"
              :alt="`${altText} (${current + 1} of ${images.length})`"
              :style="{
                transform: imageTransform,
                transition: isAnimating
                  ? 'transform 220ms ease'
                  : undefined,
              }"
              draggable="false"
              @error="onError(activeImage.id)"
            />
            <div v-else class="post-picture-viewer__placeholder">
              <MaterialIcon name="broken_image" />
              <span>Image unavailable</span>
            </div>

            <div
              v-if="activeRating || hasMultiple"
              class="post-picture-viewer__overlay-tr"
            >
              <span
                v-if="activeRating"
                class="post-view__image-rating"
                :aria-label="`Content rating ${activeRating}`"
              >
                {{ activeRating }}
              </span>
              <span
                v-if="hasMultiple"
                class="post-view__counter"
                aria-live="polite"
              >
                {{ current + 1 }} / {{ images.length }}
              </span>
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
