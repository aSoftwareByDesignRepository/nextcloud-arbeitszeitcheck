import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const originalConfig = {}

function buildCalendarDom() {
  document.body.innerHTML = `
    <div id="calendar-month-view"></div>
    <div id="calendar-week-view" style="display: none;"></div>`
}

function httpResponse(status) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => ({}),
  }
}

async function importApp(l10n) {
  vi.resetModules()
  globalThis.window.ArbeitszeitCheck = {
    page: 'none',
    apiUrl: {
      calendar: '/apps/arbeitszeitcheck/api/time-entries',
      absences: '/apps/arbeitszeitcheck/api/absences',
      holidays: '/apps/arbeitszeitcheck/api/holidays',
      modelChanges: '/apps/arbeitszeitcheck/api/settings/working-time-model-changes',
    },
    l10n,
  }
  await import('./arbeitszeitcheck-main.js')
  return globalThis.window.ArbeitszeitCheckApp
}

async function renderCalendarFailure(app) {
  app.calendarData = {
    timeEntries: [],
    absences: [],
    holidays: [],
    modelChanges: {},
    currentDate: new Date(2026, 11, 1, 12),
    currentView: 'month',
  }
  app.loadCalendarData()
  await vi.waitFor(() => expect(document.querySelector('.calendar-error')).toBeTruthy())
  return document.querySelector('.calendar-error').textContent.replace(/\s+/g, ' ').trim()
}

beforeEach(() => {
  originalConfig.ArbeitszeitCheck = globalThis.window.ArbeitszeitCheck
  buildCalendarDom()
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
  globalThis.window.ArbeitszeitCheck = originalConfig.ArbeitszeitCheck
  document.body.innerHTML = ''
})

describe('calendar load failure copy', () => {
  it('maps a stale-session response to plain refresh guidance without transport jargon', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => httpResponse(412)))
    const app = await importApp({
      loadingCalendar: 'Loading calendar…',
      calendarSessionExpired: 'SESSION_REFRESH_GUIDANCE',
      calendarNetworkFailed: 'NETWORK_GUIDANCE',
      calendarLoadFailed: 'SERVER_RETRY_GUIDANCE',
    })

    const text = await renderCalendarFailure(app)

    expect(text).toContain('SESSION_REFRESH_GUIDANCE')
    expect(text).not.toMatch(/HTTP error|status:\s*412/i)
  })

  it('maps a server failure to retry and administrator guidance without transport jargon', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => httpResponse(500)))
    const app = await importApp({
      loadingCalendar: 'Loading calendar…',
      calendarSessionExpired: 'SESSION_REFRESH_GUIDANCE',
      calendarNetworkFailed: 'NETWORK_GUIDANCE',
      calendarLoadFailed: 'SERVER_RETRY_GUIDANCE',
    })

    const text = await renderCalendarFailure(app)

    expect(text).toContain('SERVER_RETRY_GUIDANCE')
    expect(text).not.toMatch(/HTTP error|status:\s*500/i)
  })

  it('maps a network failure to connection retry guidance', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('fetch failed') }))
    const app = await importApp({
      loadingCalendar: 'Loading calendar…',
      calendarSessionExpired: 'SESSION_REFRESH_GUIDANCE',
      calendarNetworkFailed: 'NETWORK_GUIDANCE',
      calendarLoadFailed: 'SERVER_RETRY_GUIDANCE',
    })

    const text = await renderCalendarFailure(app)

    expect(text).toContain('NETWORK_GUIDANCE')
    expect(text).not.toMatch(/HTTP error|fetch failed/i)
  })
})
