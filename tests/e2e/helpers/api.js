import { expect } from '@playwright/test'
import fs from 'node:fs'

export async function getRequestToken(page) {
  // A just-triggered navigation can destroy the JS execution context between
  // waitForLoadState and this evaluate (e.g. a dialog-accept that reloads the
  // page). The token read is read-only, so retrying after the page settles is
  // safe and removes the recurring "Execution context was destroyed" flake.
  let lastErr
  for (let attempt = 0; attempt < 3; attempt++) {
    try {
      const token = await page.evaluate(() => {
        return (
          (typeof window !== 'undefined' && window.OC && window.OC.requestToken) ||
          (document.querySelector('head') && document.querySelector('head').getAttribute('data-requesttoken')) ||
          ''
        )
      })
      if (!token) {
        throw new Error('Could not determine request token')
      }
      return token
    } catch (e) {
      lastErr = e
      if (!/Execution context was destroyed|frame was detached|Target closed/i.test(String(e?.message ?? e))) {
        throw e
      }
      await page.waitForLoadState('load').catch(() => {})
      await page.waitForLoadState('domcontentloaded').catch(() => {})
    }
  }
  throw lastErr
}

export function traceApiExchange(method, fullUrl, status, ok) {
  const file = process.env.AZC_ORACLE_TRACE_FILE
  if (!file) return
  const upper = String(method || 'GET').toUpperCase()
  let path = String(fullUrl)
  try {
    const u = new URL(String(fullUrl), 'http://oracle.invalid')
    path = u.pathname.replace(/^\/apps\/arbeitszeitcheck/, '') || '/'
  } catch {}
  const oraclePath = path
    .replace(/\/\d{4}-\d{2}-\d{2}(?=\/|$)/g, '/{date}')
    .replace(/\/[0-9a-f]{8}-[0-9a-f-]{27,}(?=\/|$)/gi, '/{terminalUid}')
    .replace(/\/\d+(?=\/|$)/g, '/{id}')
    .replace(/\/(e2e_employee|e2e_manager|e2e_substitute)(?=\/|$)/g, '/{userId}')
  fs.appendFileSync(file, JSON.stringify({ ts: new Date().toISOString(), method: upper, path, oraclePath, status, ok }) + '\n')
  fs.appendFileSync(file, `write_oracle.exchange method=${upper} path=${oraclePath} status=${status} ok=${ok}\n`)
  const slug = oraclePath
    .replace(/^\//, '')
    .replace(/[{}]/g, '')
    .replace(/[^A-Za-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .toLowerCase() || 'root'
  const leg = upper === 'GET' ? 'reread' : 'exchange'
  fs.appendFileSync(file, `write_oracle.${leg}.${upper.toLowerCase()}.${slug}.status_${status}\n`)
}

export async function api(page, method, url, { data } = {}) {
  const requesttoken = await getRequestToken(page)
  const headers = { requesttoken, 'Content-Type': 'application/json' }

  const fullUrl = new URL(url, page.url()).toString()
  const upper = String(method || 'GET').toUpperCase()
  const mutating = upper === 'POST' || upper === 'PUT' || upper === 'PATCH' || upper === 'DELETE'
  // 423 = designed retryable busy: parallel specs share fixture users, and
  // same-user+same-month mutations serialize on the user-month lock.
  let res
  for (let attempt = 0; attempt < 3; attempt++) {
    res = await page.request.fetch(fullUrl, {
      method,
      headers,
      // Always send a JSON body for mutating methods (proxy-safe), even when empty.
      data: data !== undefined ? data : (mutating ? {} : undefined),
    })
    if (res.status() !== 423 || attempt === 2) {
      break
    }
    await new Promise((r) => setTimeout(r, 250 * (attempt + 1)))
  }

  const json = await res.json().catch(() => null)
  traceApiExchange(method, fullUrl, res.status(), res.ok())
  if (!res.ok()) {
    const msg = json?.error || `${method} ${url} failed (${res.status()})`
    throw new Error(msg)
  }
  expect(json).not.toBeNull()
  return json
}

export async function apiAllowFailure(page, method, url, { data } = {}) {
  const requesttoken = await getRequestToken(page)
  const headers = { requesttoken, 'Content-Type': 'application/json' }

  const fullUrl = new URL(url, page.url()).toString()
  const upper = String(method || 'GET').toUpperCase()
  const mutating = upper === 'POST' || upper === 'PUT' || upper === 'PATCH' || upper === 'DELETE'
  // Same 423 retryable-busy handling as api() — transient lock contention
  // between specs must not masquerade as the failure a test asserts.
  let res
  for (let attempt = 0; attempt < 3; attempt++) {
    res = await page.request.fetch(fullUrl, {
      method,
      headers,
      data: data !== undefined ? data : (mutating ? {} : undefined),
    })
    if (res.status() !== 423 || attempt === 2) {
      break
    }
    await new Promise((r) => setTimeout(r, 250 * (attempt + 1)))
  }

  const json = await res.json().catch(() => null)
  traceApiExchange(method, fullUrl, res.status(), res.ok())
  return { ok: res.ok(), status: res.status(), json }
}

