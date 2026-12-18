import { useCallback, useEffect, useMemo, useState } from 'react'
import { api, cloud, hasFeature, pickMedia } from './api'
import type {
  CloudStatus,
  Match,
  ProductPlan,
  RunSummary,
  ScanResult,
  Selection,
  ResizeOptions,
  OptimizeResult,
  Watermark,
  IngestResult,
  SftpStatus,
  SftpSyncResult,
} from './types'

type Phase = 'idle' | 'scanning' | 'preview' | 'applying' | 'done'

/**
 * Stripe sends the customer straight back here after checkout, but the webhook
 * that flips the plan to Pro is asynchronous — it can land a moment after the
 * redirect. PHP already drops the entitlement cache when it sees ?upgraded=1;
 * this covers the remaining race by reloading once if the plan still reads
 * free. Guarded by sessionStorage so it can never loop, and it gives up
 * silently rather than leaving the customer staring at a spinner.
 */
function useUpgradeConfirmation(): 'none' | 'confirmed' | 'pending' {
  const upgraded = new URLSearchParams(window.location.search).has('upgraded')
  const isPro = cloud().plan === 'pro'

  useEffect(() => {
    if (!upgraded || isPro) return
    const KEY = 'wpzPisUpgradeRetry'
    if (sessionStorage.getItem(KEY)) return // already retried once
    sessionStorage.setItem(KEY, '1')
    const t = setTimeout(() => window.location.reload(), 3500)
    return () => clearTimeout(t)
  }, [upgraded, isPro])

  useEffect(() => {
    if (upgraded && isPro) sessionStorage.removeItem('wpzPisUpgradeRetry')
  }, [upgraded, isPro])

  if (!upgraded) return 'none'
  return isPro ? 'confirmed' : 'pending'
}

export function App() {
  const [phase, setPhase] = useState<Phase>('idle')
  const [scan, setScan] = useState<ScanResult | null>(null)
  const [selected, setSelected] = useState<Set<number>>(new Set())
  const [runId, setRunId] = useState<string | null>(null)
  const [done, setDone] = useState(0)
  const [total, setTotal] = useState(0)
  const [runs, setRuns] = useState<RunSummary[]>([])
  // Server-side cap on the runs list, echoed back by /runs.
  const [runsLimit, setRunsLimit] = useState(0)
  // Every run held, not just the ones listed, so "Delete all" names the truth.
  const [runsTotal, setRunsTotal] = useState(0)
  // "Keep run history for", in days; 0 = forever.
  const [historyDays, setHistoryDays] = useState(0)
  const [error, setError] = useState<string | null>(null)
  const upgrade = useUpgradeConfirmation()

  const loadRuns = useCallback(() => {
    api
      .runs()
      .then((r) => {
        setRuns(r.runs)
        setRunsLimit(r.limit)
        setRunsTotal(r.total ?? r.runs.length)
        setHistoryDays(r.history_days ?? 0)
      })
      .catch(() => {})
  }, [])

  useEffect(() => {
    loadRuns()
  }, [loadRuns])

  const doScan = useCallback(async () => {
    setError(null)
    setPhase('scanning')
    try {
      const result = await api.scan()
      setScan(result)
      // Only products that would actually change are selected by default.
      setSelected(new Set(result.products.filter((p) => p.changed).map((p) => p.product_id)))
      setPhase('preview')
    } catch (e) {
      setError((e as Error).message)
      setPhase('idle')
    }
  }, [])

  const toggle = (id: number) =>
    setSelected((prev) => {
      const next = new Set(prev)
      next.has(id) ? next.delete(id) : next.add(id)
      return next
    })

  /**
   * Bulk select/deselect a specific set of products. Takes the ids rather than
   * assuming "everything changed", so each tab can select its own rows without
   * clobbering what the other tab has ticked.
   */
  const setAll = (ids: number[], on: boolean) =>
    setSelected((prev) => {
      const next = new Set(prev)
      for (const id of ids) {
        if (on) next.add(id)
        else next.delete(id)
      }
      return next
    })

  const selections = useMemo<Selection[]>(() => {
    if (!scan) return []
    return (
      scan.products
        // Selection now serves two jobs: what to apply, and which images to feed
        // the optimizer. Only products that would actually change are applied, so
        // ticking an already-applied product to watermark it is not also queued
        // as a pointless write.
        .filter((p) => selected.has(p.product_id) && p.changed)
        .map((p) => ({
          product_id: p.product_id,
          main_id: p.main?.attachment_id ?? 0,
          gallery_ids: p.gallery.map((g) => g.attachment_id),
        }))
    )
  }, [scan, selected])

  const doApply = useCallback(async () => {
    if (!selections.length) return
    setError(null)
    setPhase('applying')
    setTotal(selections.length)
    setDone(0)
    try {
      const { run_id, progress } = await api.apply(selections)
      setRunId(run_id)
      setDone(progress.done)
      setTotal(progress.total)
      if (progress.status === 'done') {
        setPhase('done')
        loadRuns()
      }
    } catch (e) {
      setError((e as Error).message)
      setPhase('preview')
    }
  }, [selections, loadRuns])

  // Poll apply progress while a run is in flight.
  useEffect(() => {
    if (phase !== 'applying' || !runId) return
    const t = setInterval(async () => {
      try {
        const { progress } = await api.status(runId)
        setDone(progress.done)
        setTotal(progress.total)
        if (progress.status === 'done') {
          clearInterval(t)
          setPhase('done')
          loadRuns()
        }
      } catch {
        /* keep polling */
      }
    }, 1200)
    return () => clearInterval(t)
  }, [phase, runId, loadRuns])

  const doRollback = useCallback(
    async (id: string) => {
      if (!window.confirm('Revert this run? Products will return to their previous images.')) return
      setError(null)
      try {
        await api.rollback(id)
        loadRuns()
        if (id === runId) {
          setPhase('idle')
          setScan(null)
        }
      } catch (e) {
        setError((e as Error).message)
      }
    },
    [runId, loadRuns],
  )

  const doDeleteRun = useCallback(
    async (id: string) => {
      if (
        !window.confirm(
          'Delete this run from the list? Your products keep their current images, but you will no longer be able to undo this run.',
        )
      )
        return
      setError(null)
      try {
        await api.deleteRun(id)
        // The "Undo this run" button on the Done screen would now undo nothing.
        if (id === runId) setRunId(null)
      } catch (e) {
        setError((e as Error).message)
      }
      loadRuns()
    },
    [runId, loadRuns],
  )

  const doDeleteAll = useCallback(async () => {
    const n = runsTotal
    if (
      !window.confirm(
        n === 1
          ? 'Delete the only run in the history? Your products keep their current images, but it can no longer be undone.'
          : `Delete all ${n} runs? Your products keep their current images, but none of these runs can be undone afterwards.`,
      )
    )
      return
    setError(null)
    try {
      const r = await api.deleteAllRuns()
      setRunId(null)
      if (r.skipped > 0) {
        setError(
          `${r.skipped} run${r.skipped === 1 ? ' is' : 's are'} still applying and ${r.skipped === 1 ? 'was' : 'were'} kept. Delete ${r.skipped === 1 ? 'it' : 'them'} when finished.`,
        )
      }
    } catch (e) {
      setError((e as Error).message)
    }
    loadRuns()
  }, [runsTotal, loadRuns])

  const doSetHistoryDays = useCallback(async (days: number) => {
    setError(null)
    try {
      const r = await api.setHistoryDays(days)
      setHistoryDays(r.history_days)
    } catch (e) {
      setError((e as Error).message)
    }
  }, [])

  const history: RunHistory = {
    runs,
    limit: runsLimit,
    total: runsTotal,
    historyDays,
    onRollback: doRollback,
    onDelete: doDeleteRun,
    onDeleteAll: doDeleteAll,
    onHistoryDays: doSetHistoryDays,
  }

  return (
    <div className="wpz-pis">
      {error && (
        <div className="wpz-pis-error notice notice-error">
          <p>{error}</p>
        </div>
      )}

      {upgrade === 'confirmed' && (
        <div className="notice notice-success">
          <p>🎉 Welcome to Pro! Cloud transforms, URL import and SFTP import are unlocked.</p>
        </div>
      )}
      {upgrade === 'pending' && (
        <div className="notice notice-info">
          <p>Payment received. Confirming your upgrade…</p>
        </div>
      )}

      {phase === 'idle' && (
        <section className="wpz-pis-card">
          {cloud().enabled && <PlanBar />}
          <NamingGuide />
          <button className="button button-primary button-hero" onClick={doScan}>
            Scan media library
          </button>
          <RunsPanel {...history} />
        </section>
      )}

      {phase === 'scanning' && <p className="wpz-pis-muted">Scanning media library…</p>}

      {phase === 'preview' && scan && (
        <Preview
          scan={scan}
          selected={selected}
          onToggle={toggle}
          onSetAll={setAll}
          onApply={doApply}
          onRescan={doScan}
          count={selections.length}
        />
      )}

      {phase === 'applying' && (
        <section className="wpz-pis-card">
          <h2>Applying…</h2>
          <ProgressBar done={done} total={total} />
          <p className="wpz-pis-muted">
            Large runs continue in the background, so you can safely leave this page.
          </p>
        </section>
      )}

      {phase === 'done' && (
        <section className="wpz-pis-card">
          <h2>✓ Done</h2>
          <p>
            Applied images to {total} product{total === 1 ? '' : 's'}.
          </p>
          <p>
            {runId && (
              <button className="button" onClick={() => doRollback(runId)}>
                Undo this run
              </button>
            )}{' '}
            {/* "Go back" rather than "Scan again", because going back is what
                the reader wants; the rescan is an implementation detail. It has
                to rescan: the products just applied are now "already applied",
                so returning to the cached preview would show them as still
                pending and invite a second, pointless apply. */}
            <button className="button button-primary" onClick={doScan}>
              Go back
            </button>
          </p>
          <RunsPanel {...history} />
        </section>
      )}
    </div>
  )
}

const PAGE_SIZE = 50

/**
 * Client-side paging and search for a product list.
 *
 * A matched catalogue can run to thousands of rows, and each row renders a
 * thumbnail per image, so rendering them all is what actually makes the page
 * crawl. Paging keeps the DOM small; searching keeps it navigable. Bulk
 * selection deliberately acts on the whole FILTERED set, not just the visible
 * page, so "select all" still means what the user expects.
 */
function useTableView(products: ProductPlan[]) {
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(0)

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase()
    if (!q) return products
    return products.filter(
      (p) => p.sku.toLowerCase().includes(q) || (p.name ?? '').toLowerCase().includes(q),
    )
  }, [products, query])

  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE))
  const current = Math.min(page, pages - 1)
  const visible = useMemo(
    () => filtered.slice(current * PAGE_SIZE, current * PAGE_SIZE + PAGE_SIZE),
    [filtered, current],
  )

  return {
    query,
    setQuery: (v: string) => {
      setQuery(v)
      setPage(0)
    },
    filtered,
    visible,
    page: current,
    pages,
    setPage,
  }
}

/** Search box + pager shown above a product table. */
function TableControls({ view, label }: { view: ReturnType<typeof useTableView>; label: string }) {
  return (
    <div className="wpz-pis-tablebar">
      <input
        type="search"
        className="wpz-pis-search"
        placeholder="Search SKU or product name"
        value={view.query}
        onChange={(e) => view.setQuery(e.target.value)}
      />
      <span className="wpz-pis-muted">
        {view.filtered.length} {label}
        {view.pages > 1 && ` (page ${view.page + 1} of ${view.pages})`}
      </span>
      {view.pages > 1 && (
        <span className="wpz-pis-pager">
          <button
            className="button"
            disabled={view.page === 0}
            onClick={() => view.setPage(view.page - 1)}
          >
            Previous
          </button>
          <button
            className="button"
            disabled={view.page >= view.pages - 1}
            onClick={() => view.setPage(view.page + 1)}
          >
            Next
          </button>
        </span>
      )}
    </div>
  )
}

type View = 'changes' | 'applied' | 'unmatched'

function Preview(props: {
  scan: ScanResult
  selected: Set<number>
  onToggle: (id: number) => void
  onSetAll: (ids: number[], on: boolean) => void
  onApply: () => void
  onRescan: () => void
  count: number
}) {
  const { scan, selected, onToggle, onSetAll, onApply, onRescan, count } = props
  const changed = scan.products.filter((p) => p.changed)
  const applied = scan.products.filter((p) => !p.changed)
  const [view, setView] = useState<View>('changes')
  const changedView = useTableView(changed)
  const appliedView = useTableView(applied)

  // Per-product undo, offered from "Already applied" where a row is often the
  // only thing someone wants to reverse. Same snapshots as the run-level undo
  // in Recent runs; this just walks back one row.
  const [undoing, setUndoing] = useState<number | null>(null)

  const undoProduct = async (id: number) => {
    if (!window.confirm('Restore this product to the images it had before?')) return
    setUndoing(id)
    try {
      await api.undoProduct(id)
      // The product is no longer "already applied", so re-scan rather than
      // patching the row: the match moves to Ready to apply and the counts,
      // conflicts and totals all have to follow it.
      onRescan()
    } catch (e) {
      window.alert(e instanceof Error ? e.message : String(e))
    } finally {
      setUndoing(null)
    }
  }

  // The unmatched list is a capped diagnostic sample, so its badge has to say
  // "100 of 2,875" rather than "100" — otherwise a merchant with thousands of
  // misnamed files reads it as a short tidy-up. The other tabs are true counts,
  // which is exactly why this one has to declare itself.
  const unmatchedTotal = scan.totals.unmatched
  const unmatchedBadge =
    unmatchedTotal > scan.unmatched.length
      ? `${scan.unmatched.length} of ${unmatchedTotal.toLocaleString()}`
      : scan.unmatched.length

  const tabs: { key: View; label: string; n: number | string }[] = [
    { key: 'changes', label: 'Ready to apply', n: changed.length },
    { key: 'applied', label: 'Already applied', n: applied.length },
    { key: 'unmatched', label: 'Unmatched images', n: unmatchedBadge },
  ]

  return (
    <section className="wpz-pis-card">
      <div className="wpz-pis-summary">
        Scanned <strong>{scan.totals.scanned}</strong> images ·{' '}
        <strong>{scan.totals.products}</strong> product{scan.totals.products === 1 ? '' : 's'}{' '}
        matched
      </div>

      {scan.truncated && (
        <div className="notice notice-warning">
          <p>Scan was capped; not all images were read.</p>
        </div>
      )}

      <ConflictNotice scan={scan} />

      <nav className="wpz-pis-tabs">
        {tabs.map((t) => (
          <button
            key={t.key}
            className={`wpz-pis-tab${view === t.key ? ' is-active' : ''}`}
            onClick={() => setView(t.key)}
          >
            {t.label} <span className="wpz-pis-count">{t.n}</span>
          </button>
        ))}
      </nav>

      {view === 'changes' && (
        <>
          <div className="wpz-pis-toolbar">
            <button
              className="button"
              onClick={() =>
                onSetAll(
                  changedView.filtered.map((p) => p.product_id),
                  true,
                )
              }
            >
              Select all
            </button>
            <button
              className="button"
              onClick={() =>
                onSetAll(
                  changedView.filtered.map((p) => p.product_id),
                  false,
                )
              }
            >
              Select none
            </button>
            <button className="button" onClick={onRescan}>
              Re-scan
            </button>
            <button className="button button-primary" disabled={count === 0} onClick={onApply}>
              Apply to {count} product{count === 1 ? '' : 's'}
            </button>
          </div>
          {changed.length === 0 ? (
            <p className="wpz-pis-muted">
              Nothing to change. Every matched product already has its images.
            </p>
          ) : (
            <>
              <TableControls view={changedView} label="products" />
              <ProductTable
                products={changedView.visible}
                selectable
                selected={selected}
                onToggle={onToggle}
                onSetAll={onSetAll}
              />
            </>
          )}
        </>
      )}

      {view === 'applied' && (
        <>
          <p className="wpz-pis-muted">
            These products already have their matched images. Nothing needs applying, but you can
            still tick them to resize or watermark those images below.
          </p>
          <div className="wpz-pis-toolbar">
            <button
              className="button"
              onClick={() =>
                onSetAll(
                  appliedView.filtered.map((p) => p.product_id),
                  true,
                )
              }
            >
              Select all
            </button>
            <button
              className="button"
              onClick={() =>
                onSetAll(
                  appliedView.filtered.map((p) => p.product_id),
                  false,
                )
              }
            >
              Select none
            </button>
          </div>
          <TableControls view={appliedView} label="products" />
          <ProductTable
            products={appliedView.visible}
            selectable
            selected={selected}
            onToggle={onToggle}
            onSetAll={onSetAll}
            onUndo={undoProduct}
            undoing={undoing}
          />
        </>
      )}

      {view === 'unmatched' && (
        <>
          <p className="wpz-pis-muted">
            {unmatchedTotal > scan.unmatched.length ? (
              <>
                Showing <strong>{scan.unmatched.length}</strong> of{' '}
                <strong>{unmatchedTotal.toLocaleString()}</strong> images whose filename didn’t
                resolve to a product SKU. This is a sample for spotting the pattern, not the whole
                list. Rename them <code>&lt;sku&gt;_main.jpg</code>, <code>&lt;sku&gt;_1.jpg</code>,
                etc., then re-scan.
              </>
            ) : (
              <>
                Images whose filename didn’t resolve to a product SKU. Rename them{' '}
                <code>&lt;sku&gt;_main.jpg</code>, <code>&lt;sku&gt;_1.jpg</code>, etc.
              </>
            )}
          </p>
          {scan.unmatched.length === 0 ? (
            <p className="wpz-pis-muted">No unmatched images.</p>
          ) : (
            <ul className="wpz-pis-thumbs">
              {scan.unmatched.map((u) => (
                <li key={u.attachment_id} title={u.source}>
                  <Thumb m={{ attachment_id: u.attachment_id, source: u.source, thumb: u.thumb }} />
                  <code>{u.source}</code>
                </li>
              ))}
            </ul>
          )}
        </>
      )}

      {cloud().enabled && <OptimizePanel scan={scan} selected={selected} />}
      {cloud().enabled && <IngestPanel onImported={onRescan} />}
      {cloud().enabled && <SftpPanel onImported={onRescan} />}
    </section>
  )
}

const RESIZE_DEFAULTS: ResizeOptions = {
  resize: true,
  optimize: true,
  max_dim: 2048,
  quality: 'auto',
  format: 'auto',
}

/**
 * How to name files. This is the single thing a user has to get right, and
 * getting it wrong looks like "the plugin does not work", so it is shown up
 * front on the landing screen rather than buried in docs.
 */
function NamingGuide() {
  return (
    <div className="wpz-pis-naming">
      <h2 className="wpz-pis-naming-title">Name your images after the product SKU</h2>
      <p className="wpz-pis-naming-lead">
        The filename is what links an image to a product, and it has to spell the SKU exactly,
        letter case included. For a product with SKU <code>ABC123</code>:
      </p>
      <table className="wpz-pis-naming-table">
        <tbody>
          <tr>
            <td>
              <code>ABC123.jpg</code>
            </td>
            <td>
              <strong>Simplest option.</strong> Sets the product&rsquo;s main image. Just the SKU,
              nothing else.
            </td>
          </tr>
          <tr>
            <td>
              <code>ABC123_main.jpg</code>
            </td>
            <td>Also sets the main image. Use this when you also have gallery images.</td>
          </tr>
          <tr>
            <td>
              <code>ABC123_1.jpg</code>
              <br />
              <code>ABC123_2.jpg</code>
            </td>
            <td>Gallery images, shown in number order after the main image.</td>
          </tr>
          <tr>
            <td>
              <code>ABC123-RED.jpg</code>
              <br />
              <span className="wpz-pis-muted">(a variation&rsquo;s own SKU)</span>
            </td>
            <td>
              <strong>Variations.</strong> Name the file after the <em>variation&rsquo;s</em> SKU,
              not the parent&rsquo;s, and it sets that variation&rsquo;s image. A variation shows{' '}
              <strong>one image</strong>, so there is no gallery for it: if you name several (
              <code>ABC123-RED_1.jpg</code>, <code>_2</code>, <code>_3</code>) the lowest number is
              used and the others are listed as conflicts. Put extra shots on the parent instead.
            </td>
          </tr>
        </tbody>
      </table>
      <p className="wpz-pis-naming-foot">
        <strong>Matching is case-sensitive.</strong> <code>abc123_main.jpg</code> will not match a
        product whose SKU is <code>ABC123</code>. Copy the SKU exactly as it appears on the product.
        Files that miss for this reason are listed under <em>Unmatched images</em> after a scan, so
        nothing is applied by mistake.
      </p>
      <p className="wpz-pis-naming-foot">
        Supported types: JPG, PNG, GIF, WebP, AVIF. Upload them to the media library as usual, then
        scan. Renaming by WordPress or an image optimizer will not break the match.
      </p>
    </div>
  )
}

/**
 * Plan status + billing for subscribers, at the top of the landing screen.
 *
 * Deliberately renders nothing on the free plan: the landing page shouldn"t
 * carry an upsell. The Pro prompts live next to the features they unlock, where
 * they"re useful rather than nagging. Subscribers previously had to start a
 * scan before "Manage billing" appeared, which is unrelated to scanning.
 */
function PlanBar() {
  const c = cloud()
  if (!c.connected || c.plan !== 'pro') return null

  return (
    <div className="wpz-pis-planbar">
      <span className="wpz-pis-planbar-state">
        <span className="wpz-pis-dot is-pro" aria-hidden="true" />
        <strong>Pro</strong>
        {typeof c.resize_remaining === 'number' && (
          <span className="wpz-pis-muted">
            {' '}
            · {c.resize_remaining.toLocaleString()} image credits left
          </span>
        )}
      </span>
      <span className="wpz-pis-planbar-actions">
        <ManageBillingButton />
      </span>
    </div>
  )
}

/**
 * Choose a logo from the media library (or upload one there and then).
 *
 * We store the resulting URL rather than the attachment id: the cloud fetches
 * the logo over HTTP when it composites, so a public URL is the thing that
 * actually has to work. A URL field is kept as a fallback for logos hosted
 * elsewhere — and for the rare case where the media scripts aren"t available.
 */
function LogoPicker({ url, onPick }: { url: string; onPick: (url: string) => void }) {
  const [manual, setManual] = useState(false)

  const choose = async () => {
    const picked = await pickMedia('Choose a watermark logo', 'Use this logo')
    if (picked?.url) {
      onPick(picked.url)
      return
    }
    // Media modal unavailable (scripts blocked / older WP): fall back to typing.
    if (!window.wp?.media) setManual(true)
  }

  return (
    <div className="wpz-pis-logo-picker">
      <span className="wpz-pis-logo-label">Logo</span>

      {url ? (
        <div className="wpz-pis-logo-chosen">
          <img src={url} alt="" className="wpz-pis-logo-thumb" />
          <button type="button" className="button button-small" onClick={choose}>
            Change
          </button>
          <button type="button" className="button-link-delete" onClick={() => onPick('')}>
            Remove
          </button>
        </div>
      ) : (
        <div className="wpz-pis-logo-chosen">
          <button type="button" className="button" onClick={choose}>
            Choose image…
          </button>
          {!manual && (
            <button type="button" className="button-link" onClick={() => setManual(true)}>
              or use a URL
            </button>
          )}
        </div>
      )}

      {(manual || (!!url && !url.startsWith(window.location.origin))) && (
        <input
          type="url"
          className="wpz-pis-logo-url"
          value={url}
          placeholder="https://yourshop.com/logo.png"
          onChange={(e) => onPick(e.target.value)}
        />
      )}

      <p className="description">
        PNG with transparency works best. The image must be reachable over the internet so it can be
        composited.
      </p>
    </div>
  )
}

/**
 * Watermark controls. Off by default — turning it on picks text mode, since
 * that needs nothing but a string. An image watermark is fetched by the cloud
 * from the logo"s URL, so nothing is ever uploaded to a third party.
 */
function WatermarkFields({
  value,
  onChange,
}: {
  value: Watermark | null
  onChange: (w: Watermark | null) => void
}) {
  const on = !!value
  const w = value ?? { type: 'text' as const }
  const set = (patch: Partial<Watermark>) => onChange({ ...w, ...patch })

  return (
    <div className="wpz-pis-watermark">
      <label>
        <input
          type="checkbox"
          checked={on}
          onChange={(e) =>
            onChange(
              e.target.checked ? { type: 'text', opacity: 60, position: 'south_east' } : null,
            )
          }
        />{' '}
        Add a watermark
      </label>

      {on && (
        <div className="wpz-pis-optimize-opts" style={{ marginTop: '.5em' }}>
          <label>
            Type
            <select
              value={w.type}
              onChange={(e) => set({ type: e.target.value as Watermark['type'] })}
            >
              <option value="text">Text</option>
              <option value="image">Logo image</option>
            </select>
          </label>

          {w.type === 'text' ? (
            <>
              <label>
                Text
                <input
                  type="text"
                  value={w.text ?? ''}
                  placeholder="Your shop name"
                  onChange={(e) => set({ text: e.target.value })}
                />
              </label>
              <label>
                Colour
                <input
                  type="color"
                  value={/^#[0-9a-f]{6}$/i.test(w.color ?? '') ? (w.color as string) : '#ffffff'}
                  onChange={(e) => set({ color: e.target.value })}
                />
              </label>
              <label>
                Size (px)
                <input
                  type="number"
                  min={8}
                  max={400}
                  step={4}
                  value={w.fontSize ?? 48}
                  onChange={(e) => set({ fontSize: Number(e.target.value) })}
                />
              </label>
            </>
          ) : (
            <>
              <LogoPicker url={w.url ?? ''} onPick={(url) => set({ url })} />
              <label>
                Width (% of image)
                <input
                  type="number"
                  min={1}
                  max={100}
                  value={w.scale ?? 20}
                  onChange={(e) => set({ scale: Number(e.target.value) })}
                />
              </label>
            </>
          )}

          <label>
            Position
            <select
              value={w.position ?? 'south_east'}
              onChange={(e) => set({ position: e.target.value as Watermark['position'] })}
            >
              <option value="north_west">Top left</option>
              <option value="north">Top</option>
              <option value="north_east">Top right</option>
              <option value="west">Left</option>
              <option value="center">Centre</option>
              <option value="east">Right</option>
              <option value="south_west">Bottom left</option>
              <option value="south">Bottom</option>
              <option value="south_east">Bottom right</option>
            </select>
          </label>
          <label>
            Opacity
            <input
              type="number"
              min={1}
              max={100}
              value={w.opacity ?? 60}
              onChange={(e) => set({ opacity: Number(e.target.value) })}
            />
          </label>
        </div>
      )}
    </div>
  )
}

/**
 * Pro: pull images straight from a supplier feed or shared folder. The cloud
 * fetches each URL and the plugin sideloads it into the media library keeping
 * the original filename — so the normal scan → preview → apply flow matches
 * them by SKU exactly as it would a manual upload.
 */
function IngestPanel({ onImported }: { onImported: () => void }) {
  const c = cloud()
  const [text, setText] = useState('')
  const [running, setRunning] = useState(false)
  const [result, setResult] = useState<IngestResult | null>(null)
  const [error, setError] = useState<string | null>(null)

  const urls = text
    .split(/[\r\n,]+/)
    .map((u) => u.trim())
    .filter(Boolean)

  const run = async () => {
    setRunning(true)
    setError(null)
    setResult(null)
    try {
      const res = await api.ingest(urls)
      setResult(res)
      if (res.imported > 0) onImported()
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e))
    } finally {
      setRunning(false)
    }
  }

  const allowed = hasFeature('ingest')

  return (
    <div className="wpz-pis-optimize">
      <h3>
        Import images from URLs <span className="wpz-pis-badge">Pro</span>
      </h3>
      <p className="wpz-pis-muted">
        Paste image links, one per line. They are added to your media library with their original
        filenames, so SKU matching works exactly as it does for uploads.
      </p>

      <textarea
        rows={5}
        style={{ width: '100%', fontFamily: 'monospace' }}
        placeholder={
          'https://supplier.example/images/ABC123_main.jpg\nhttps://supplier.example/images/ABC123_1.jpg'
        }
        value={text}
        onChange={(e) => setText(e.target.value)}
        disabled={!allowed}
      />

      {allowed ? (
        <p>
          <button
            className="button button-primary"
            disabled={running || urls.length === 0}
            onClick={run}
          >
            {running ? 'Importing…' : `Import ${urls.length} image${urls.length === 1 ? '' : 's'}`}
          </button>
          {urls.length > 20 && (
            <span className="description" style={{ marginLeft: '.6em' }}>
              20 at a time. Run again for the rest.
            </span>
          )}
        </p>
      ) : (
        <p>
          <span className="wpz-pis-muted" style={{ marginRight: '.6em' }}>
            {c.connected
              ? 'Importing from a URL is a Pro feature.'
              : 'Connect to the WPZealot cloud (below), then upgrade to import from URLs.'}
          </span>
          {c.connected && <UpgradeButton />}
        </p>
      )}

      {error && (
        <div className="notice notice-error inline">
          <p>{error}</p>
        </div>
      )}

      {result && (
        <div className="notice notice-info inline">
          <p>
            Imported {result.imported}
            {result.failed > 0 && `, ${result.failed} failed`}
            {result.remaining > 0 && `, ${result.remaining} still queued`}.
          </p>
          {result.results.some((r) => !r.ok) && (
            <ul className="ul-disc">
              {result.results
                .filter((r) => !r.ok)
                .slice(0, 10)
                .map((r) => (
                  <li key={r.url}>
                    <code>{r.url}</code>: {r.error}
                  </li>
                ))}
            </ul>
          )}
        </div>
      )}
    </div>
  )
}

/** Conflicts shown inline before the rest is collapsed behind a toggle. */
const CONFLICT_PREVIEW = 5

/**
 * Conflicts, summarised.
 *
 * A conflict is a note, not a task: the scan already resolved every one of them
 * by keeping the first match, so nothing here blocks applying. It earns a line
 * of explanation and no more. A catalogue with a systematic naming problem
 * generates one per product, and the previous version rendered all of them,
 * pushing the actual preview off the screen behind a wall of near-identical
 * sentences. So: lead with the count, show a handful, keep the rest one click
 * away.
 */
function ConflictNotice({ scan }: { scan: ScanResult }) {
  const [expanded, setExpanded] = useState(false)

  const shown = scan.conflicts
  if (shown.length === 0) return null

  // The server caps what it sends; totals carries the real number.
  const total = scan.totals.conflicts ?? shown.length
  const withheld = total - shown.length
  const visible = expanded ? shown : shown.slice(0, CONFLICT_PREVIEW)

  return (
    <div className="notice notice-warning">
      <p>
        <strong>
          {total} conflict{total === 1 ? '' : 's'}
        </strong>{' '}
        resolved automatically by keeping the first match. Nothing is blocked, but the results may
        not be what you intended.
      </p>
      <ul className="ul-disc">
        {visible.map((c, i) => (
          <li key={i}>{c}</li>
        ))}
      </ul>
      {shown.length > CONFLICT_PREVIEW && (
        <p>
          <button className="button-link" onClick={() => setExpanded(!expanded)}>
            {expanded ? 'Show fewer' : `Show all ${shown.length}`}
          </button>
        </p>
      )}
      {withheld > 0 && (
        <p className="description">
          {withheld} more {withheld === 1 ? 'conflict is' : 'conflicts are'} not listed. They follow
          the same patterns as the ones above; fixing those filenames usually clears the rest.
        </p>
      )}
    </div>
  )
}

/**
 * Pro: import from a supplier"s SFTP folder.
 *
 * Suppliers hand over photography on SFTP far more often than on a public URL,
 * so this covers the case the URL importer above cannot. The connection is made
 * by this site, not by the WPZealot cloud: the credential stays on the server
 * that already holds it.
 *
 * The flow is deliberately two-step for a new server. Test connects far enough
 * to read the host key and stops, the operator confirms the fingerprint against
 * what their supplier reports, and only then is a password ever sent. That is
 * the same trust-on-first-use prompt ssh itself shows, and skipping it would
 * mean handing credentials to whatever answers on port 22.
 */
/**
 * SFTP source.
 *
 * A thin front end over the cloud. This plugin opens no connections and stores
 * no credentials: the service holds them, connects, and hands back image bytes
 * that we sideload through the same path remote URLs already use. That is why
 * there is nothing here to unlock — the plan gate lives on the service, which
 * is doing the actual work.
 */
function SftpPanel({ onImported }: { onImported: () => void }) {
  const allowed = hasFeature('ingest')

  const [status, setStatus] = useState<SftpStatus | null>(null)
  const [form, setForm] = useState({
    host: '',
    port: 22,
    username: '',
    path: '/',
    auth: 'password' as 'password' | 'key',
    secret: '',
  })
  const [busy, setBusy] = useState<'' | 'saving' | 'testing' | 'syncing'>('')
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [sync, setSync] = useState<SftpSyncResult | null>(null)

  const reset = () => {
    setError(null)
    setNotice(null)
  }
  const handle = (e: unknown) => setError(e instanceof Error ? e.message : String(e))

  const load = useCallback(async () => {
    if (!allowed) return
    try {
      const s = await api.sftpGet()
      setStatus(s)
      if (s.configured) {
        setForm((f) => ({
          ...f,
          host: s.host ?? '',
          port: s.port || 22,
          username: s.username ?? '',
          path: s.path ?? '/',
          auth: s.auth ?? 'password',
        }))
      }
    } catch (e) {
      handle(e)
    }
  }, [allowed])

  useEffect(() => {
    void load()
  }, [load])

  const save = async () => {
    reset()
    setBusy('saving')
    try {
      // The service refuses to store a source it cannot reach, so a successful
      // save already means a working connection.
      const res = await api.sftpSave({
        host: form.host,
        port: form.port,
        username: form.username,
        path: form.path,
        ...(form.auth === 'key' ? { privateKey: form.secret } : { password: form.secret }),
      })
      setNotice(
        res.fingerprint ? `Connected. Host key pinned: ${res.fingerprint}` : 'Connected and saved.',
      )
      setForm((f) => ({ ...f, secret: '' })) // never keep it in the browser
      await load()
    } catch (e) {
      handle(e)
    } finally {
      setBusy('')
    }
  }

  const test = async () => {
    reset()
    setBusy('testing')
    try {
      const res = await api.sftpTest()
      setNotice(
        res.files && res.files.length > 0
          ? `Connected. ${res.files.length} image${res.files.length === 1 ? '' : 's'} visible, e.g. ${res.files[0].name}`
          : 'Connected, but no images were found in that folder.',
      )
    } catch (e) {
      handle(e)
    } finally {
      setBusy('')
    }
  }

  const forget = async () => {
    if (!window.confirm('Remove this server? The stored credential is deleted from the service.'))
      return
    reset()
    try {
      await api.sftpForget()
      setStatus({ configured: false })
      setSync(null)
      setForm({ host: '', port: 22, username: '', path: '/', auth: 'password', secret: '' })
      setNotice('Server removed.')
    } catch (e) {
      handle(e)
    }
  }

  /**
   * Import one batch, continuing from where the last one stopped.
   *
   * Deliberately one batch per click rather than a loop: this site decodes
   * every image and renders each registered thumbnail size from it, so a run
   * that walked the whole folder unattended is exactly how a modest memory
   * limit gets exhausted.
   */
  const runSync = async (skip = 0) => {
    reset()
    setBusy('syncing')
    try {
      const res = await api.sftpSync(skip)
      setSync(res)
      setNotice(
        res.imported > 0
          ? `Imported ${res.imported} image${res.imported === 1 ? '' : 's'}.${res.remaining > 0 ? ` ${res.remaining} left.` : ''}`
          : 'Nothing new to import.',
      )
      if (res.imported > 0) onImported()
    } catch (e) {
      handle(e)
    } finally {
      setBusy('')
    }
  }

  if (!allowed) {
    return (
      <div className="wpz-pis-card">
        <h2>Import from SFTP</h2>
        <p className="wpz-pis-muted">
          Point the WPZealot service at your supplier"s SFTP folder and it fetches new images for
          you. <UpgradeButton label="⬆ Upgrade to enable" small />
        </p>
      </div>
    )
  }

  const imported = sync ? sync.imported : 0
  const remaining = sync ? sync.remaining : 0

  return (
    <div className="wpz-pis-card">
      <h2>Import from SFTP</h2>
      <p className="wpz-pis-muted">
        The WPZealot service connects to your supplier and fetches new images. Your store never
        opens the connection, and the credential is stored by the service, not on this site.
      </p>

      {error && (
        <div className="notice notice-error inline">
          <p>{error}</p>
        </div>
      )}
      {notice && (
        <div className="notice notice-success inline">
          <p>{notice}</p>
        </div>
      )}

      <table className="form-table" role="presentation">
        <tbody>
          <tr>
            <th scope="row">
              <label htmlFor="wpz-sftp-host">Server</label>
            </th>
            <td>
              <input
                id="wpz-sftp-host"
                type="text"
                className="regular-text"
                placeholder="sftp.supplier.com"
                value={form.host}
                onChange={(e) => setForm({ ...form, host: e.target.value })}
              />{' '}
              <label htmlFor="wpz-sftp-port" className="screen-reader-text">
                Port
              </label>
              <input
                id="wpz-sftp-port"
                type="number"
                className="small-text"
                value={form.port}
                onChange={(e) => setForm({ ...form, port: Number(e.target.value) || 22 })}
              />
            </td>
          </tr>
          <tr>
            <th scope="row">
              <label htmlFor="wpz-sftp-user">Username</label>
            </th>
            <td>
              <input
                id="wpz-sftp-user"
                type="text"
                className="regular-text"
                value={form.username}
                onChange={(e) => setForm({ ...form, username: e.target.value })}
              />
            </td>
          </tr>
          <tr>
            <th scope="row">
              <label htmlFor="wpz-sftp-secret">
                {form.auth === 'key' ? 'Private key' : 'Password'}
              </label>
            </th>
            <td>
              <select
                value={form.auth}
                onChange={(e) =>
                  setForm({ ...form, auth: e.target.value as 'password' | 'key', secret: '' })
                }
              >
                <option value="password">Password</option>
                <option value="key">Private key</option>
              </select>{' '}
              {form.auth === 'key' ? (
                <textarea
                  id="wpz-sftp-secret"
                  className="large-text code"
                  rows={4}
                  placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"
                  value={form.secret}
                  onChange={(e) => setForm({ ...form, secret: e.target.value })}
                />
              ) : (
                <input
                  id="wpz-sftp-secret"
                  type="password"
                  className="regular-text"
                  autoComplete="new-password"
                  placeholder={status?.configured ? 'Stored. Leave blank to keep it.' : ''}
                  value={form.secret}
                  onChange={(e) => setForm({ ...form, secret: e.target.value })}
                />
              )}
            </td>
          </tr>
          <tr>
            <th scope="row">
              <label htmlFor="wpz-sftp-path">Folder</label>
            </th>
            <td>
              <input
                id="wpz-sftp-path"
                type="text"
                className="regular-text"
                value={form.path}
                onChange={(e) => setForm({ ...form, path: e.target.value })}
              />
              <p className="description">
                Files are matched by name exactly as they are on the server, so{' '}
                <code>SW4101X_main.jpg</code> still means what it means here.
              </p>
            </td>
          </tr>
        </tbody>
      </table>

      <p>
        <button
          className="button button-primary"
          disabled={busy !== ''}
          onClick={() => void save()}
        >
          {busy === 'saving' ? 'Connecting…' : status?.configured ? 'Save changes' : 'Connect'}
        </button>{' '}
        {status?.configured && (
          <>
            <button className="button" disabled={busy !== ''} onClick={() => void test()}>
              {busy === 'testing' ? 'Testing…' : 'Test connection'}
            </button>{' '}
            <button
              className="button button-primary"
              disabled={busy !== ''}
              onClick={() => void runSync(0)}
            >
              {busy === 'syncing' ? 'Importing…' : 'Import new images'}
            </button>{' '}
            {remaining > 0 && (
              <button
                className="button"
                disabled={busy !== ''}
                onClick={() => void runSync(imported)}
              >
                Import next {remaining > 5 ? 5 : remaining}
              </button>
            )}{' '}
            <button
              className="button-link-delete"
              disabled={busy !== ''}
              onClick={() => void forget()}
            >
              Remove server
            </button>
          </>
        )}
      </p>

      {status?.configured && status.fingerprint && (
        <p className="description">
          Host key pinned: <code>{status.fingerprint}</code>. If the server ever presents a
          different key, the import stops rather than trusting it.
        </p>
      )}

      {sync && sync.results.length > 0 && (
        <ul className="wpz-pis-results">
          {sync.results.map((r, i) => (
            <li key={i} className={r.ok ? '' : 'wpz-pis-muted'}>
              {r.ok ? '✓' : '✕'} {r.filename || r.url} {r.error ? `- ${r.error}` : ''}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
/** Pro: set resize dimensions and optimize the matched images via the cloud. */
function OptimizePanel({ scan, selected }: { scan: ScanResult; selected: Set<number> }) {
  const c = cloud()
  const [opts, setOpts] = useState<ResizeOptions>(() => {
    try {
      const saved = localStorage.getItem('wpzPisResizeOpts')
      return saved ? { ...RESIZE_DEFAULTS, ...JSON.parse(saved) } : RESIZE_DEFAULTS
    } catch {
      return RESIZE_DEFAULTS
    }
  })
  const [running, setRunning] = useState(false)
  const [summary, setSummary] = useState<string[] | null>(null)

  /**
   * Every matched image across all products, de-duplicated, tagged with the
   * product it belongs to and whether that product is still pending.
   *
   * Optimizing is independent of applying: an image that is already live on a
   * product is just as valid a target as one queued to be applied, so both
   * groups are offered and the merchant chooses.
   */
  /**
   * Images belonging to the products ticked in the tabs above, whichever tab
   * they came from. Starts empty on purpose: the panel should reflect what the
   * user actually chose, not silently queue every image on the site.
   */
  const images = useMemo(() => {
    const seen = new Map<number, { id: number; sku: string; pending: boolean; thumb: string }>()
    for (const p of scan.products) {
      if (!selected.has(p.product_id)) continue
      const entries = [...(p.main ? [p.main] : []), ...p.gallery]
      for (const m of entries) {
        if (!seen.has(m.attachment_id)) {
          seen.set(m.attachment_id, {
            id: m.attachment_id,
            sku: p.sku,
            pending: p.changed,
            thumb: m.thumb,
          })
        }
      }
    }
    return [...seen.values()]
  }, [scan, selected])

  // Images can additionally be deselected here without changing what gets
  // applied, so the two decisions stay independent.
  const [excluded, setExcluded] = useState<Set<number>>(() => new Set())
  const ids = useMemo(
    () => images.filter((i) => !excluded.has(i.id)).map((i) => i.id),
    [images, excluded],
  )
  const toggleImage = (id: number) =>
    setExcluded((prev) => {
      const next = new Set(prev)
      next.has(id) ? next.delete(id) : next.add(id)
      return next
    })

  // With all three switched off there is no transform to perform, and sending
  // the images anyway would spend a resize credit to rewrite them unchanged.
  const hasWatermark = Boolean(opts.watermark && opts.watermark.type)
  const nothingToDo = !opts.resize && !opts.optimize && !hasWatermark
  const actionVerb = !opts.resize && !opts.optimize && hasWatermark ? 'Watermark' : 'Optimize'

  const update = (patch: Partial<ResizeOptions>) => {
    const next = { ...opts, ...patch }
    setOpts(next)
    try {
      localStorage.setItem('wpzPisResizeOpts', JSON.stringify(next))
    } catch {
      /* ignore */
    }
  }

  const run = async () => {
    setRunning(true)
    setSummary(null)
    // Snapshot what was asked for. The panel stays editable while the request
    // is in flight, and the report has to describe the job that actually ran,
    // not whatever the checkboxes say by the time it comes back.
    const asked = { resize: opts.resize, optimize: opts.optimize, watermark: hasWatermark }
    try {
      const { results } = await api.optimize(ids, opts)
      const ok = results.filter((r: OptimizeResult) => r.ok).length
      const failed = results.length - ok
      const remaining = results.find((r) => r.remaining != null)?.remaining
      const images = (n: number) => `${n} image${n === 1 ? '' : 's'}`

      // One line per step the user asked for, so the report answers the
      // question they actually have: did the thing I asked for happen?
      const lines: string[] = []
      if (ok > 0) {
        if (asked.resize) lines.push(`✓ Resized ${images(ok)}`)
        if (asked.optimize) lines.push(`✓ Optimized ${images(ok)}`)
        if (asked.watermark) lines.push(`✓ Watermark added to ${images(ok)}`)
      }
      if (failed) lines.push(`${images(failed)} failed`)
      if (remaining != null) lines.push(`${remaining} resize credits left`)
      setSummary(lines)
    } catch (e) {
      setSummary([(e as Error).message])
    } finally {
      setRunning(false)
    }
  }

  return (
    <div className="wpz-pis-optimize">
      <h3>
        Resize &amp; optimize <span className="wpz-pis-badge">Pro</span>
      </h3>
      <p className="wpz-pis-muted">
        Downscale, compress and watermark the matched product images in the cloud. Each step is
        optional, so you can watermark photography you have already sized without re-encoding it.
      </p>

      {/* Resize, optimize and watermark are three independent jobs. Someone
          adding a watermark to photography they have already sized and
          compressed should not have to accept a downscale and a re-encode to
          get it. */}
      <p className="wpz-pis-optimize-toggles">
        <label>
          <input
            type="checkbox"
            checked={opts.resize}
            onChange={(e) => update({ resize: e.target.checked })}
          />{' '}
          Resize
        </label>{' '}
        <label>
          <input
            type="checkbox"
            checked={opts.optimize}
            onChange={(e) => update({ optimize: e.target.checked })}
          />{' '}
          Optimize
        </label>
      </p>

      <div className="wpz-pis-optimize-opts">
        <label style={{ opacity: opts.resize ? 1 : 0.5 }}>
          Max dimension (px)
          <input
            type="number"
            min={256}
            max={8000}
            step={64}
            disabled={!opts.resize}
            value={opts.max_dim}
            onChange={(e) => update({ max_dim: Number(e.target.value) })}
          />
        </label>
        <label style={{ opacity: opts.optimize ? 1 : 0.5 }}>
          Quality
          <select
            value={String(opts.quality)}
            disabled={!opts.optimize}
            onChange={(e) =>
              update({ quality: e.target.value === 'auto' ? 'auto' : Number(e.target.value) })
            }
          >
            <option value="auto">Auto</option>
            <option value="90">90 (high)</option>
            <option value="82">82 (balanced)</option>
            <option value="70">70 (small)</option>
          </select>
        </label>
        <label style={{ opacity: opts.optimize ? 1 : 0.5 }}>
          Format
          <select
            value={opts.format}
            disabled={!opts.optimize}
            onChange={(e) => update({ format: e.target.value as ResizeOptions['format'] })}
          >
            <option value="auto">Auto (best)</option>
            <option value="webp">WebP</option>
            <option value="keep">Keep original</option>
          </select>
        </label>
        <label style={{ opacity: opts.resize ? 1 : 0.5 }}>
          Shape
          <select
            value={opts.aspect ?? ''}
            disabled={!opts.resize}
            onChange={(e) => update({ aspect: e.target.value })}
          >
            <option value="">Leave as-is</option>
            <option value="1:1">Square (1:1)</option>
            <option value="4:5">Portrait (4:5)</option>
            <option value="3:4">Portrait (3:4)</option>
            <option value="4:3">Landscape (4:3)</option>
            <option value="16:9">Wide (16:9)</option>
          </select>
        </label>
        {opts.resize && opts.aspect ? (
          <>
            <label>
              How
              <select
                value={opts.fit ?? 'pad'}
                onChange={(e) => update({ fit: e.target.value as 'pad' | 'crop' })}
              >
                <option value="pad">Pad (never crops)</option>
                <option value="crop">Crop to fill</option>
              </select>
            </label>
            {opts.fit !== 'crop' && (
              <label>
                Padding colour
                <input
                  type="color"
                  value={
                    /^#[0-9a-f]{6}$/i.test(opts.pad_color ?? '')
                      ? (opts.pad_color as string)
                      : '#ffffff'
                  }
                  onChange={(e) => update({ pad_color: e.target.value })}
                />
              </label>
            )}
          </>
        ) : null}
      </div>

      <WatermarkFields
        value={opts.watermark ?? null}
        onChange={(watermark) => update({ watermark })}
      />

      <div className="wpz-pis-imgpick">
        <div className="wpz-pis-imgpick-head">
          <strong>
            Images to process ({ids.length}
            {images.length !== ids.length ? ` of ${images.length}` : ''})
          </strong>
          {images.length > 0 && (
            <span>
              <button type="button" className="button-link" onClick={() => setExcluded(new Set())}>
                Select all
              </button>{' '}
              ·{' '}
              <button
                type="button"
                className="button-link"
                onClick={() => setExcluded(new Set(images.map((i) => i.id)))}
              >
                None
              </button>
            </span>
          )}
        </div>
        {images.length === 0 ? (
          <p className="wpz-pis-imgpick-empty">
            Tick products in the tabs above (either &ldquo;Ready to apply&rdquo; or &ldquo;Already
            applied&rdquo;) and their images will appear here.
          </p>
        ) : (
          <div className="wpz-pis-imgpick-grid">
            {images.map((img) => {
              const on = !excluded.has(img.id)
              return (
                <label
                  key={img.id}
                  className={`wpz-pis-imgpick-item${on ? ' is-on' : ''}`}
                  title={img.sku}
                >
                  <input type="checkbox" checked={on} onChange={() => toggleImage(img.id)} />
                  {img.thumb ? (
                    <img src={img.thumb} alt="" loading="lazy" />
                  ) : (
                    <span className="wpz-pis-imgpick-noimg" />
                  )}
                  <span className="wpz-pis-imgpick-sku">{img.sku}</span>
                  {!img.pending && <span className="wpz-pis-imgpick-tag">applied</span>}
                </label>
              )
            })}
          </div>
        )}
      </div>

      {c.can_resize ? (
        <p>
          <button
            className="button button-primary"
            disabled={running || ids.length === 0 || nothingToDo}
            onClick={run}
          >
            {running ? 'Processing…' : `${actionVerb} ${ids.length} image${ids.length === 1 ? '' : 's'}`}
          </button>
          {nothingToDo && (
            <span className="description" style={{ marginLeft: '.6em' }}>
              Pick at least one of resize, optimize or a watermark.
            </span>
          )}
          {summary && summary.length > 0 && (
            <span className="wpz-pis-run-report description">
              {summary.map((line, i) => (
                <span key={i}>{line}</span>
              ))}
            </span>
          )}
          {c.has_subscription && (
            <span style={{ marginLeft: '.6em' }}>
              <ManageBillingButton />
            </span>
          )}
        </p>
      ) : (
        <p>
          <span className="wpz-pis-muted" style={{ marginRight: '.6em' }}>
            {cloudBlockedReason(c)}
          </span>
          {c.connected && <UpgradeButton />}
        </p>
      )}
    </div>
  )
}

function ProductTable(props: {
  products: ProductPlan[]
  selectable: boolean
  selected?: Set<number>
  onToggle?: (id: number) => void
  onSetAll?: (ids: number[], on: boolean) => void
  /** Supplied only by the "Already applied" tab; its absence hides the column. */
  onUndo?: (id: number) => void
  undoing?: number | null
}) {
  const { products, selectable, selected, onToggle, onSetAll, onUndo, undoing } = props
  const ids = products.map((p) => p.product_id)
  const allOn = selectable && ids.length > 0 && ids.every((id) => selected?.has(id))
  return (
    <table className="wp-list-table widefat fixed striped">
      <thead>
        <tr>
          <th className="check-column">
            {selectable && onSetAll && ids.length > 0 && (
              <input
                type="checkbox"
                checked={allOn}
                aria-label="Select all rows"
                onChange={() => onSetAll(ids, !allOn)}
              />
            )}
          </th>
          <th>SKU</th>
          <th>Product</th>
          <th>Main</th>
          <th>Gallery</th>
          {onUndo && <th />}
        </tr>
      </thead>
      <tbody>
        {products.map((p) => (
          <ProductRow
            key={p.product_id}
            p={p}
            selectable={selectable}
            checked={!!selected?.has(p.product_id)}
            onToggle={() => onToggle?.(p.product_id)}
            onUndo={onUndo}
            undoing={undoing === p.product_id}
          />
        ))}
      </tbody>
    </table>
  )
}

function ProductRow({
  p,
  selectable,
  checked,
  onToggle,
  onUndo,
  undoing,
}: {
  p: ProductPlan
  selectable: boolean
  checked: boolean
  onToggle: () => void
  onUndo?: (id: number) => void
  undoing?: boolean
}) {
  return (
    <tr>
      <td className="check-column">
        {selectable ? (
          <input type="checkbox" checked={checked} onChange={onToggle} />
        ) : (
          <span className="wpz-pis-ok" title="Already applied">
            ✓
          </span>
        )}
      </td>
      <td>
        <code>{p.sku}</code>
      </td>
      <td>
        {p.edit_link ? (
          <a href={p.edit_link} target="_blank" rel="noreferrer">
            {p.name || `#${p.product_id}`}
          </a>
        ) : (
          p.name || `#${p.product_id}`
        )}
        {p.is_variation && (
          <div className="wpz-pis-muted" style={{ fontSize: 11 }}>
            Variation{p.variation_label ? ` · ${p.variation_label}` : ''}
          </div>
        )}
      </td>
      <td>{p.main ? <Thumb m={p.main} /> : <span className="wpz-pis-muted">None</span>}</td>
      <td>
        {p.is_variation ? (
          <span className="wpz-pis-muted" title="Variations use a single image">
            n/a
          </span>
        ) : (
          <div className="wpz-pis-thumbs-row">
            {p.gallery.length === 0 && <span className="wpz-pis-muted">None</span>}
            {p.gallery.map((g) => (
              <Thumb key={g.attachment_id} m={g} />
            ))}
          </div>
        )}
      </td>
      {onUndo && (
        <td className="wpz-pis-rowaction">
          {/* Only products this plugin actually applied to have a snapshot.
              The rest reached "Already applied" by having the right image all
              along, and there is nothing to revert them to. */}
          {p.can_undo ? (
            <button
              className="button button-small"
              disabled={undoing}
              onClick={() => onUndo(p.product_id)}
              title="Restore this product's previous featured image and gallery"
            >
              {undoing ? 'Undoing…' : 'Undo'}
            </button>
          ) : (
            <span
              className="wpz-pis-muted"
              title="This plugin did not set these images, so there is nothing to restore"
            >
              -
            </span>
          )}
        </td>
      )}
    </tr>
  )
}

function Thumb({ m }: { m: Match }) {
  const cls =
    'wpz-pis-thumb' + (m.is_current ? ' is-current' : m.is_current === false ? ' is-new' : '')
  return (
    <span
      className={cls}
      title={m.is_current ? `${m.source} (already assigned)` : `${m.source} (new)`}
    >
      {m.thumb ? (
        <img src={m.thumb} alt={m.source} loading="lazy" />
      ) : (
        <span className="wpz-pis-thumb-ph" />
      )}
    </span>
  )
}

function ProgressBar({ done, total }: { done: number; total: number }) {
  const pct = total > 0 ? Math.round((done / total) * 100) : 0
  return (
    <div className="wpz-pis-progress">
      <div className="wpz-pis-progress-bar" style={{ width: `${pct}%` }} />
      <span className="wpz-pis-progress-label">
        {done} / {total}
      </span>
    </div>
  )
}

interface RunHistory {
  runs: RunSummary[]
  limit: number
  total: number
  historyDays: number
  onRollback: (id: string) => void
  onDelete: (id: string) => void
  onDeleteAll: () => void
  onHistoryDays: (days: number) => void
}

/** Choices for "Keep run history for", in days. Must match the PHP list. */
const HISTORY_DAY_CHOICES: { days: number; label: string }[] = [
  { days: 0, label: 'Forever' },
  { days: 30, label: '30 days' },
  { days: 90, label: '90 days' },
  { days: 180, label: '180 days' },
]

/**
 * The run history, which is also the undo store.
 *
 * Undo and Delete both take a run off this list, and they do opposite things to
 * the catalogue: Undo puts the previous images back, Delete keeps the current
 * ones and gives up the chance to undo. Every label and confirm here has to
 * keep that difference plain.
 */
function RunsPanel({
  runs,
  limit,
  total,
  historyDays,
  onRollback,
  onDelete,
  onDeleteAll,
  onHistoryDays,
}: RunHistory) {
  if (!runs.length) return null
  const capped = limit > 0 && runs.length >= limit
  return (
    <div className="wpz-pis-runs">
      {/* Name the cap only when we are actually at it: on a site with three
          runs, "the 20 most recent" invites the reader to wonder what happened
          to the other seventeen. */}
      <h3>
        {capped
          ? `Your ${limit} most recent runs${total > runs.length ? ` (${total} in total)` : ''}`
          : 'Recent runs'}
      </h3>
      <table className="wp-list-table widefat striped">
        <thead>
          <tr>
            <th>When</th>
            <th>Products</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          {runs.map((r) => (
            <tr key={r.run_id}>
              <td>{r.created_at} UTC</td>
              <td>{r.products}</td>
              <td className="wpz-pis-run-actions">
                <button
                  className="button button-small"
                  onClick={() => onRollback(r.run_id)}
                  title="Put back the images these products had before this run"
                >
                  Undo
                </button>{' '}
                <button
                  className="button button-small button-link-delete"
                  onClick={() => onDelete(r.run_id)}
                  title="Remove from this list. Products keep their current images."
                >
                  Delete
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className="wpz-pis-runs-footer">
        <label>
          Keep run history for{' '}
          <select value={historyDays} onChange={(e) => onHistoryDays(Number(e.target.value))}>
            {HISTORY_DAY_CHOICES.map((c) => (
              <option key={c.days} value={c.days}>
                {c.label}
              </option>
            ))}
          </select>
        </label>
        <button className="button-link button-link-delete" onClick={onDeleteAll}>
          Delete all
        </button>
      </div>
      <p className="wpz-pis-muted">
        Deleting a run keeps your product images as they are. It only removes the run from this
        list, and that run can no longer be undone.
        {historyDays > 0 &&
          ` Runs older than ${historyDays} days are deleted automatically, once a day.`}
      </p>
    </div>
  )
}

/**
 * Why the cloud features are unavailable, in the store's own terms.
 *
 * A store that has a subscription and still cannot resize has not failed to
 * upgrade: its card failed, or it has spent the month. Telling it that resizing
 * "is a Pro feature" is both wrong and the first step towards a second
 * subscription.
 */
function cloudBlockedReason(c: CloudStatus): string {
  if (!c.connected) return 'Connect to the WPZealot cloud (below), then upgrade to enable resizing.'
  if (c.subscription_status === 'past_due' || c.subscription_status === 'unpaid') {
    return 'Your last payment failed. Update your card to keep using resizing and the other Pro features.'
  }
  if (c.has_subscription && c.resize_remaining === 0) {
    return 'You have used every resize credit on your plan this month. Your allowance resets on the 1st.'
  }
  return 'Image resizing, URL and SFTP import, and scheduled runs are Pro features.'
}

/**
 * Redirect to Stripe Checkout for the Pro upgrade.
 *
 * A store that ALREADY has a subscription gets Manage billing instead, wherever
 * this button appears. The cloud refuses a second checkout with a 409, so the
 * upgrade path is a dead end for those stores, and it is the exact path that
 * once left one shop paying for two subscriptions at the same time. Deciding it
 * here rather than at each call site means a new upsell cannot reintroduce that.
 */
function UpgradeButton({
  label = '⬆ Upgrade to Pro',
  small = false,
}: {
  label?: string
  small?: boolean
}) {
  const [busy, setBusy] = useState(false)
  const hasSubscription = cloud().has_subscription

  // Checkout is a signed cloud call, so it needs a paired site: the cloud has
  // to know which store the subscription belongs to. Unpaired, the request is
  // refused before Stripe is ever reached, and the old button surfaced that as
  // a raw "Not connected to the WPZealot cloud." alert on a button that
  // promised an upgrade. Send them to Connect instead, which is the actual
  // next step.
  const connected = cloud().connected

  const go = async () => {
    if (!connected) {
      document
        .getElementById('wpz-pis-cloud')
        ?.scrollIntoView({ behavior: 'smooth', block: 'start' })
      return
    }
    setBusy(true)
    try {
      const { url } = await api.checkout('monthly')
      window.location.href = url
    } catch (e) {
      window.alert((e as Error).message)
      setBusy(false)
    }
  }

  if (hasSubscription) return <ManageBillingButton small={small} />

  return (
    <button
      className={`wpz-pis-upgrade${small ? ' is-small' : ''}`}
      disabled={busy}
      onClick={go}
      title={connected ? '' : 'Connect to the WPZealot cloud first'}
    >
      {busy ? 'Opening…' : connected ? label : 'Connect to upgrade'}
    </button>
  )
}

/** Open the Stripe Customer Portal (any store with a subscription, failed card included). */
function ManageBillingButton({ small = false }: { small?: boolean }) {
  const [busy, setBusy] = useState(false)
  const go = async () => {
    setBusy(true)
    try {
      const { url } = await api.portal()
      window.location.href = url
    } catch (e) {
      window.alert((e as Error).message)
      setBusy(false)
    }
  }
  return (
    <button className={`wpz-pis-billing${small ? ' is-small' : ''}`} disabled={busy} onClick={go}>
      {busy ? 'Opening…' : '💳 Manage billing'}
    </button>
  )
}
