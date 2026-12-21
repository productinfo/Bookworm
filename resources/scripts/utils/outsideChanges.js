// Keeps an open page in step with changes made elsewhere: another tab, another
// device or an AI app. The page asks every few seconds and when the person comes
// back to it, and shows what is new only while nothing is being typed or clicked.

const CHECK_EVERY_MS = 10_000
// Longer than the book page waits before it saves a change.
const QUIET_MS = 1_000
const ACTIVITY_EVENTS = ['keydown', 'input', 'compositionstart', 'pointerdown']

// Fails at once when signed out. main.js would otherwise go to the login page,
// which only something the person did should cause.
export const askQuietly = url => axios.get(url, { _retry: true })

let lastActivityAt = -Infinity

function noteActivity(event) {
    // The click that brings the window back is the person arriving, not editing.
    if (event.type === 'pointerdown' && !document.hasFocus()) return
    lastActivityAt = Date.now()
}

// Capture, so a handler that stops the event does not hide it from here.
ACTIVITY_EVENTS.forEach(type => window.addEventListener(type, noteActivity, { capture: true, passive: true }))

// The checks of the pages open now.
const openChecks = new Set()

/** Asks right away, after a save that the other open pages do not know of. */
export const checkOpenPages = () => openChecks.forEach(checkNow => checkNow())

/**
 * `load()` resolves to what changed, or to undefined when nothing did or it cannot
 * be shown now. `show(changed)` puts it on the page. Returns a function that stops.
 */
export function watchForOutsideChanges(load, show) {
    let stopped = false
    let checking = false
    let timer = null

    const schedule = ms => {
        clearTimeout(timer)
        if (!stopped) timer = setTimeout(check, ms)
    }

    async function check() {
        // A hidden tab asks again when it is shown.
        if (stopped || checking || document.visibilityState === 'hidden') return

        const quietFor = Date.now() - lastActivityAt
        if (quietFor < QUIET_MS) return schedule(QUIET_MS - quietFor)

        checking = true
        const startedAt = Date.now()
        let changed
        try {
            changed = await load()
        } catch {
            // Offline or signed out. The next check asks again.
        }
        checking = false
        if (stopped) return

        if (changed !== undefined && lastActivityAt >= startedAt) return schedule(QUIET_MS)
        if (changed !== undefined) show(changed)
        schedule(CHECK_EVERY_MS)
    }

    const checkNow = () => schedule(0)
    openChecks.add(checkNow)
    document.addEventListener('visibilitychange', checkNow)
    window.addEventListener('focus', checkNow)
    window.addEventListener('online', checkNow)
    schedule(CHECK_EVERY_MS)

    return () => {
        stopped = true
        openChecks.delete(checkNow)
        clearTimeout(timer)
        document.removeEventListener('visibilitychange', checkNow)
        window.removeEventListener('focus', checkNow)
        window.removeEventListener('online', checkNow)
    }
}
