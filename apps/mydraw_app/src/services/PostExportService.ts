import axios from 'axios'
import { http } from '@/api/http'
import { routes } from '@/services/routes'

export interface PostExportResult {
  blob: Blob
  filename: string
}

function parseFilenameFromDisposition(header: string | undefined): string | null {
  if (!header) return null
  const utf8 = /filename\*=UTF-8''([^;]+)/i.exec(header)
  if (utf8?.[1]) {
    try {
      return decodeURIComponent(utf8[1].trim())
    } catch {
      /* fall through */
    }
  }
  const plain = /filename="([^"]+)"/i.exec(header)
  if (plain?.[1]) return plain[1]
  const unquoted = /filename=([^;]+)/i.exec(header)
  return unquoted?.[1]?.trim() ?? null
}

async function parseExportErrorBlob(blob: Blob): Promise<Error> {
  try {
    const text = await blob.text()
    const json = JSON.parse(text) as {
      Message?: string
      message?: string
    }
    const msg =
      json.Message?.trim()
      || json.message?.trim()
      || 'Export failed.'
    return new Error(msg)
  } catch {
    return new Error('Export failed.')
  }
}

export interface PostExportOptions {
  stripMetadata?: boolean
  stripPrompts?: boolean
  stripPlatformBannedWords?: boolean
}

export async function exportPostImages(
  postId: number,
  galleryIds: number[],
  options: PostExportOptions = {},
): Promise<PostExportResult> {
  const stripMetadata = options.stripMetadata === true
  const stripPrompts =
    !stripMetadata && options.stripPrompts === true
  const stripPlatformBannedWords =
    !stripMetadata
    && !stripPrompts
    && (options.stripPlatformBannedWords ?? true)
  try {
    const response = await http.post<Blob>(
      routes.posts.export(postId),
      {
        gallery_ids: galleryIds,
        strip_metadata: stripMetadata,
        strip_prompts: stripPrompts,
        strip_platform_banned_words: stripPlatformBannedWords,
      },
      {
        responseType: 'blob',
        timeout: 600_000,
        headers: {
          Accept: 'application/zip, application/octet-stream, */*',
        },
      },
    )

    const contentType = response.headers['content-type'] ?? ''
    if (contentType.includes('application/json')) {
      throw await parseExportErrorBlob(response.data)
    }

    const filename =
      parseFilenameFromDisposition(
        response.headers['content-disposition'] as string | undefined,
      ) ?? `post-${postId}-export.zip`

    const blob = response.data
    if (!(blob instanceof Blob)) {
      throw new Error('Export failed: invalid file response.')
    }

    return { blob, filename }
  } catch (err: unknown) {
    if (axios.isAxiosError(err) && err.response?.data instanceof Blob) {
      throw await parseExportErrorBlob(err.response.data)
    }
    throw err
  }
}

export function triggerBrowserDownload(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = filename
  anchor.rel = 'noopener'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  window.setTimeout(() => URL.revokeObjectURL(url), 0)
}