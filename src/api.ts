import type {
  ScanResult,
  Progress,
  RunSummary,
  Selection,
  CloudStatus,
  ResizeOptions,
  OptimizeResult,
  IngestResult,
  SftpStatus,
  SftpTestResult,
  SftpSyncResult,
} from './types'

/** Minimal shape of the bits of the WordPress media modal we actually use. */
export interface WpMediaAttachment {
  id: number
  url: string
  filename?: string
  mime?: string
  width?: number
  height?: number
}

interface WpMediaFrame {
  on(event: 'select', cb: () => void): void
  open(): void
  state(): { get(key: 'selection'): { first(): { toJSON(): WpMediaAttachment } } }
}

declare global {
  interface Window {
    wpzPis?: { restUrl: string; nonce: string; cloud?: CloudStatus }
    // Provided by wp_enqueue_media(); absent if the media scripts didn't load.
    wp?: {
      media?: ((opts: Record<string, unknown>) => WpMediaFrame) & Record<string, unknown>
    }
  }
}

/**
 * Open the WordPress media modal and resolve with the chosen attachment.
 * Resolves null if the user cancels, or if the media scripts aren't present.
 */
export function pickMedia(title: string, buttonText: string): Promise<WpMediaAttachment | null> {
  return new Promise((resolve) => {
    const media = window.wp?.media
    if (typeof media !== 'function') {
      resolve(null)
      return
    }
    const frame = media({
      title,
      button: { text: buttonText },
      library: { type: 'image' },
      multiple: false,
    })
    frame.on('select', () => {
      resolve(frame.state().get('selection').first().toJSON())
    })
    frame.open()
  })
}

const cfg = () => {
  const c = window.wpzPis
  if (!c) throw new Error('Plugin config missing (window.wpzPis).')
  return c
}

export const cloud = (): CloudStatus =>
  window.wpzPis?.cloud ?? {
    enabled: false,
    connected: false,
    plan: 'free',
    features: [],
    can_resize: false,
    resize_remaining: null,
    has_subscription: false,
    subscription_status: 'active',
  }

export const hasFeature = (f: string): boolean => cloud().features.includes(f)

async function req<T>(path: string, init?: RequestInit): Promise<T> {
  const { restUrl, nonce } = cfg()
  const res = await fetch(restUrl + path, {
    ...init,
    headers: {
      'Content-Type': 'application/json',
      'X-WP-Nonce': nonce,
      ...(init?.headers ?? {}),
    },
  })
  if (!res.ok) {
    let message = res.statusText
    let code = ''
    let data: Record<string, unknown> = {}
    try {
      const body = await res.json()
      if (body?.message) message = body.message
      if (body?.code) code = body.code
      if (body?.data && typeof body.data === 'object') data = body.data
    } catch {
      /* non-JSON error */
    }
    throw new ApiError(message, code, res.status, data)
  }
  return res.json() as Promise<T>
}

/**
 * A failed REST call, keeping the WP_Error code and data.
 *
 * The SFTP flow needs more than a message: an unverified server comes back as
 * a specific code with the fingerprint in `data`, and the panel turns that into
 * a confirm prompt rather than an error. Existing callers that only read
 * `.message` are unaffected.
 */
export class ApiError extends Error {
  constructor(
    message: string,
    readonly code: string,
    readonly status: number,
    readonly data: Record<string, unknown> = {},
  ) {
    super(message)
    this.name = 'ApiError'
  }

  /** Fingerprint the server presented, when the error carries one. */
  get fingerprint(): string {
    return typeof this.data.fingerprint === 'string' ? this.data.fingerprint : ''
  }
}

export const api = {
  scan: () => req<ScanResult>('/scan', { method: 'POST', body: '{}' }),
  apply: (selections: Selection[]) =>
    req<{ run_id: string; progress: Progress }>('/apply', {
      method: 'POST',
      body: JSON.stringify({ selections }),
    }),
  status: (runId: string) =>
    req<{ run_id: string; progress: Progress }>(`/status/${encodeURIComponent(runId)}`),
  rollback: (runId: string) =>
    req<{ restored: number; missing: number }>('/rollback', {
      method: 'POST',
      body: JSON.stringify({ run_id: runId }),
    }),
  undoProduct: (product_id: number) =>
    req<{ restored: number; missing: number; remaining: number }>('/rollback/product', {
      method: 'POST',
      body: JSON.stringify({ product_id }),
    }),
  runs: () =>
    req<{ runs: RunSummary[]; limit: number; total: number; history_days: number }>('/runs'),
  // Both deletes leave every product as it is: they only drop the history, and
  // with it the ability to undo those runs.
  deleteRun: (runId: string) =>
    req<{ deleted: boolean }>(`/runs/${encodeURIComponent(runId)}`, { method: 'DELETE' }),
  deleteAllRuns: () => req<{ runs: number; skipped: number }>('/runs', { method: 'DELETE' }),
  setHistoryDays: (history_days: number) =>
    req<{ history_days: number }>('/history-days', {
      method: 'POST',
      body: JSON.stringify({ history_days }),
    }),
  optimize: (attachment_ids: number[], options: ResizeOptions) =>
    req<{ results: OptimizeResult[]; options: ResizeOptions }>('/optimize', {
      method: 'POST',
      body: JSON.stringify({ attachment_ids, options }),
    }),
  ingest: (urls: string[]) =>
    req<IngestResult>('/ingest', { method: 'POST', body: JSON.stringify({ urls }) }),
  sftpGet: () => req<SftpStatus>('/sftp'),
  // The credential is write-only: it goes up, and nothing ever sends it back.
  sftpSave: (body: Record<string, string | number>) =>
    req<SftpTestResult>('/sftp', { method: 'POST', body: JSON.stringify(body) }),
  sftpForget: () => req<{ ok: boolean }>('/sftp', { method: 'DELETE' }),
  sftpTest: () => req<SftpTestResult>('/sftp/test', { method: 'POST', body: '{}' }),
  sftpSync: (skip = 0) =>
    req<SftpSyncResult>('/sftp/sync', { method: 'POST', body: JSON.stringify({ skip }) }),
  checkout: (interval: 'monthly' | 'yearly') =>
    req<{ url: string }>('/billing/checkout', { method: 'POST', body: JSON.stringify({ interval }) }),
  portal: () => req<{ url: string }>('/billing/portal', { method: 'POST', body: '{}' }),
}
