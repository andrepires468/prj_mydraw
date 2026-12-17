import { http } from '@/api/http'
import type { GalleryRow } from '@/services/PostService'
import type { GallerySort } from '@/components/gallery/types'
import type { ApiEnvelope } from '@/services/apiContract'
import { unwrapEnvelope } from '@/services/apiContract'
import { routes } from '@/services/routes'
import type { Paginated } from '@/services/PostService'

export interface ImageSearchPostSummary {
  id: number
  title: string
  author_name: string | null
  author_avatar_url: string | null
}

export interface ImageSearchRow extends GalleryRow {
  post: ImageSearchPostSummary
}

export interface ImageSearchPage extends Paginated<ImageSearchRow> {
  has_more?: boolean
}

export async function searchGalleryImages(
  q: string,
  perPage: number,
  sort: GallerySort,
  offset?: number | null,
): Promise<ImageSearchPage> {
  const params: Record<string, string | number> = {
    q: q.trim(),
    per_page: perPage,
    sort,
  }
  if (offset != null && offset >= 0) {
    params.offset = offset
  }
  const { data } = await http.get<ApiEnvelope<ImageSearchPage>>(
    routes.gallery.search,
    { params },
  )
  return unwrapEnvelope<ImageSearchPage>(data)
}