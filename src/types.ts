export interface Match {
  attachment_id: number
  source: string
  thumb: string
  position?: number
  is_current?: boolean
}

export interface ProductPlan {
  product_id: number
  sku: string
  name: string
  edit_link: string | null
  is_variation: boolean
  parent_name: string
  variation_label: string
  /** A snapshot exists, so this product's last apply can be rolled back. */
  can_undo?: boolean
  current_image: number
  main_changed: boolean
  gallery_changed: boolean
  changed: boolean
  main: Match | null
  gallery: Match[]
}

export interface Unmatched {
  attachment_id: number
  source: string
  sku: string
  thumb: string
}

export interface ScanResult {
  products: ProductPlan[]
  unmatched: Unmatched[]
  conflicts: string[]
  totals: {
    scanned: number
    products: number
    changes: number
    up_to_date: number

    unmatched: number
    /** True conflict count; `conflicts` carries at most conflicts_shown of them. */
    conflicts?: number
    conflicts_shown?: number
  }
  truncated: boolean
}

export interface Progress {
  status: 'running' | 'done'
  total: number
  done: number
  errors: { product_id: number; error: string }[]
}

export interface RunSummary {
  run_id: string
  products: number
  created_at: string
}

export interface Selection {
  product_id: number
  main_id: number
  gallery_ids: number[]
}

export interface CloudStatus {
  enabled: boolean
  connected: boolean
  plan: string
  features: string[]
  can_resize: boolean
  resize_remaining: number | null
  /**
   * Whether the store has a Stripe subscription at all, which is NOT the same
   * as being on Pro: a card that failed leaves a live subscription on a store
   * that cannot use Pro features. Anything offering an upgrade must read this,
   * or it sends such a store to a second checkout.
   */
  has_subscription: boolean
  /** Stripe's subscription status: active, trialing, past_due, canceled, ... */
  subscription_status: string
}

export type WatermarkPosition =
  | 'north_west' | 'north' | 'north_east'
  | 'west' | 'center' | 'east'
  | 'south_west' | 'south' | 'south_east'

export interface Watermark {
  type: 'text' | 'image'
  text?: string
  /** Publicly reachable logo URL — the cloud fetches it, nothing is uploaded. */
  url?: string
  opacity?: number
  position?: WatermarkPosition
  /** Overlay width as a percentage of the image. */
  scale?: number
  color?: string
  fontSize?: number
}

export interface ResizeOptions {
  /** Change the image's dimensions. Off = leave geometry alone. */
  resize: boolean
  /** Re-encode for delivery. Off = keep the original format at high quality. */
  optimize: boolean
  max_dim: number
  quality: number | 'auto'
  format: 'auto' | 'webp' | 'keep'
  /** Target aspect ratio, e.g. '1:1'. Empty = leave as-is. */
  aspect?: string
  /** 'pad' never crops; 'crop' is a content-aware crop. */
  fit?: 'pad' | 'crop'
  pad_color?: string
  watermark?: Watermark | null
}

export interface IngestRow {
  url: string
  ok: boolean
  id?: number
  filename?: string
  skipped?: boolean
  error?: string
}

export interface IngestResult {
  imported: number
  failed: number
  remaining: number
  results: IngestRow[]
}

export interface OptimizeResult {
  id: number
  ok: boolean
  bytes?: number
  remaining?: number | null
  error?: string
}

export interface AutoConfig {
  enabled: boolean
  last: { at?: string; products?: number }
}

/**
 * SFTP source.
 *
 * The cloud holds the credentials and opens the connection; this app only ever
 * sees enough to recognise the configured server. There is deliberately no
 * credential field coming back — a password is write-only from here.
 */
export interface SftpStatus {
  configured: boolean
  host?: string
  port?: number
  username?: string
  path?: string
  fingerprint?: string
  auth?: "password" | "key"
}

export interface SftpFile {
  name: string
  size: number
  modified: number
}

export interface SftpTestResult {
  ok: boolean
  fingerprint?: string
  files?: SftpFile[]
  error?: string
}

/** A pulled batch, plus how much of the folder is left to walk. */
export interface SftpSyncResult extends IngestResult {
  total: number
  remaining: number
}
