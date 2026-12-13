/* global process */
import { defineConfig, devices } from '@playwright/test'
import { existsSync, readFileSync } from 'fs'
import { dirname, resolve } from 'path'
import { fileURLToPath } from 'url'

const configDir = dirname(fileURLToPath(import.meta.url))
const envFile = resolve(configDir, 'tests/e2e/.env')
if (existsSync(envFile)) {
  for (const line of readFileSync(envFile, 'utf8').split('\n')) {
    const trimmed = line.trim()
    if (!trimmed || trimmed.startsWith('#')) {
      continue
    }
    const eq = trimmed.indexOf('=')
    if (eq <= 0) {
      continue
    }
    const key = trimmed.slice(0, eq).trim()
    let value = trimmed.slice(eq + 1).trim()
    if ((value.startsWith('"') && value.endsWith('"')) || (value.startsWith("'") && value.endsWith("'"))) {
      value = value.slice(1, -1)
    }
    if (process.env[key] === undefined) {
      process.env[key] = value
    }
  }
}

const baseURL = process.env.NC_BASE_URL || 'http://localhost:8081'

// Specs that persist shared server state — per-user prefs (theme/language),
// global app settings (approval, clock stamping, country/holidays), or shared
// entities (teams config, the shared employee profile). All specs share one
// Nextcloud instance and the same test users, so a mutation mid-run bleeds
// into unrelated parallel tests (e.g. approval flag flipped while another
// spec asserts the create form). These run serialized via project deps below.
const STATEFUL_SPECS = [
	// Mutates the shared e2e_employee's absence rows AND its account-wide
	// mutation lock: while any sibling absence spec holds that lock, every
	// probe POST returns 'locked' regardless of date — day-scanning cannot
	// escape it (observed 2026-11-29, 240s budget exhausted under pool load).
	// In isolation 'locked' can only come from the test's own parallel posts,
	// which is exactly the race it proves.
	/atlas-absence-slot-api-probe\.spec\.js/,
  /bachus-theme-responsive\.spec\.js/,
  /feedback-companion-theme-a11y\.spec\.js/,
  /paid-absence-theme-responsive\.spec\.js/,
  /theme-responsive-a11y\.spec\.js/,
  /locale-rendering-overflow-rawkey\.spec\.js/,
  /admin-dach-country-region\.spec\.js/,
  // Break policy mutates shared org break_policy_json — an enforced policy
  // left behind locks the employee auto-break checkbox for sibling specs.
  /break-policy\.spec\.js/,
  // S5 flows mutate e2e_employee dismissed_hints + create a working time model.
  /s5-ux-flows\.spec\.js/,
  /admin-holidays-auto-restore\.spec\.js/,
  /admin-time-capture-org\.spec\.js/,
  // momos clocks in/out with the shared employee in its double-clock-in race
  // and toggles license/kiosk state — same shared-state race class.
  /momos-adversarial\.spec\.js/,
  // Drives the shared employee's live clock session through a pending
  // correction → withdraw → resumable cycle. A parallel spec stamping the
  // same employee lands `clocked_out` where the test expects the session
  // to resume (observed 2026-11-12, both fresh runs).
  /single-stamp-correction\.spec\.js/,
  /compliance-gate-smoke\.spec\.js/,
  /concurrent-pending-decision\.spec\.js/,
  /manual-create-pending-approval\.spec\.js/,
  /manual-entry-justification\.spec\.js/,
  /admin-teams-bulk-find-people\.spec\.js/,
  /admin-users-profile\.spec\.js/,
  // Mutates the shared employee's working-time assignment (personal model
  // create/assign/prune) — same shared-state class as admin-users-profile.
  /concurrent-personal-model\.spec\.js/,
  // Creates a 4-day model, assigns it to the shared employee, restores —
  // same working-time-assignment shared-state class as concurrent-personal-model.
  /absence-day-accuracy\.spec\.js/,
  // Paid breaks: creates a model, reassigns the shared employee, writes an
  // entry and toggles org manual-entry settings — serialized + restored.
  /paid-breaks\.spec\.js/,
  // Flips shared admin theme via OCS — same race class as theme-responsive.
  /paid-breaks-theme-matrix\.spec\.js/,
  // Live-clock mutators share the e2e_employee stamp session — running them in
  // the parallel pool lets one spec's clock-out / clock-in race another's
  // (observed: timezone-smoke "not currently clocked in", slice-c rest check
  // returning ok because a parallel clock-in already held the session).
  /workflows\.spec\.js/,
  /timezone-smoke\.spec\.js/,
  /overnight-daily-maximum\.spec\.js/,
  /lebenswelt-ux-slice-c-rest\.spec\.js/,
  /atlas-crud-web\.spec\.js/,
  // ds_chrome craft: flips shared-user themes via OCS + seeds entries — same
  // race class as the theme-responsive specs.
  /atlas-craft-web\.spec\.js/,
  // Durable-mutation sweep mutates org settings, clock state, teams, kiosk
  // config and licenses — must not interleave with the parallel pool.
  /atlas-api-mutations\.spec\.js/,
  // UI invariants create/delete completed entries for the shared employee —
  // same shared-state class as the mutation sweep.
  /atlas-ui-invariants\.spec\.js/,
  // work-location seeds entries in the shared employee's recent window and
  // asserts the badge inside the 100-row list — parallel seeders starve the
  // date probe and can evict the row mid-assert (workers>1 failure 2026-10-14).
  /work-location\.spec\.js/,
  // Business trips flip the global business_trips_enabled flag, create
  // org-scoped rule assignments, and share a tripId across tests — the
  // rollout+resolve chain races any parallel spec touching admin state.
  /business-trips\.spec\.js/,
  // Custom absence-type CRUD writes the shared type catalog — a parallel
  // spec enumerating types can observe a phantom row mid-flight.
  /admin-absence-types\.spec\.js/,
  // Holiday-rule writes hit the shared (state, rule_key) catalog AND the
  // gate-warning test flips the GLOBAL leave_soll_effects /
  // paid_absence_planned_hours_credit settings — parallel specs could
  // observe the flipped gates or a phantom rule row mid-assert. Same
  // shared-state class as admin-holidays-auto-restore + admin-absence-types.
  /admin-holidays-recurring\.spec\.js/,
  // Creates/deletes absence rows on the shared e2e_employee — a parallel
  // absence mutation holds the per-account change lock → "Another absence
  // change is in progress" (locked) mid-suite (observed 2026-10-17).
  /absence-new-types\.spec\.js/,
  // Seeds a pending absence on the shared e2e_employee — sibling absence
  // writers saturate its candidate windows (40×2d probe exhausted with
  // overlap, observed 2026-10-17). The intra-test approve+reject concurrency
  // is preserved; it is inter-test interference that must be removed.
  /concurrent-absence-decision\.spec\.js/,
  // Bulk decision creates + approves pending absences on the shared employee
  // — same absence-window/lock class as concurrent-absence-decision.
  /bulk-decision\.spec\.js/,
  // Reuses/converts a residue vacation on the shared employee across a
  // dry-run → real-convert → stale-CAS sequence — a parallel absence writer
  // mutating the same row between calls flips the CAS mid-assert. Same
  // per-account change-lock class as absence-new-types (observed 2026-11-12).
  /absence-vacation-to-sick\.spec\.js/,
  // Seeds a pending external stamp on the shared e2e_employee — the
  // "Suggested stamps" card is visible on that fixture's dashboard for the
  // probe's duration and must not appear mid-run on a parallel spec.
  /atlas-ext-stamps-grid\.spec\.js/,
  // Same pending-external-stamp dashboard fixture class as the grid probe.
  /dashboard-attention-visually-hidden\.spec\.js/,
  // Mutates the admin fixture's core/lang mid-probe — a parallel spec
  // reading admin UI text or API error strings could observe German.
  /api-error-l10n-boundary\.spec\.js/,
  // Flips the shared employee's theme via OCS (light/dark) mid-probe —
  // same race class as the theme-responsive specs.
  /atlas-btn-variant-dialog\.spec\.js/,
  // Flips the shared employee's theme via OCS (light/dark) mid-probe —
  // same race class as the theme-responsive specs.
  /select-chevron-contract\.spec\.js/,
  // Flips the GLOBAL manualTimeEntriesRequireApproval flag and seeds +
  // mutates rows on the shared employee — parallel sibling seeders collide
  // on its probe day ("correction overlaps existing time entries") and
  // parallel specs observe the flipped approval flag mid-assert.
  /atlas-split-cas-race\.spec\.js/,
  // Plants/deletes oc_file_locks rows on the shared 'azc/wtm/catalog' key and
  // deletes a working-time model — a parallel spec touching the model catalog
  // or lock provider races the planted rows mid-assert.
  /_probe-dblock\.spec\.js/,
  // Flips instance-global auto_clockout_* settings, force-runs the job and
  // stamps entries on dedicated users — parallel specs observe the flipped
  // global config and job side-effects mid-assert.
  /atlas-auto-clock-out\.spec\.js/,
  // Flips the global workforce_policy_json + vacation_unit and creates an
  // absence on the shared employee — parallel specs observe the flipped
  // policy mid-assert and the row hits the per-account change lock.
  /absence-hourly-mode\.spec\.js/,
  // Flips the GLOBAL workforce_policy_json yearEnd.manualEnabled flag via
  // occ config:app:set — every parallel spec observes the flipped org
  // policy mid-assert (same class as absence-hourly-mode).
  /atlas-year-end-reset\.spec\.js/,
  // POSTs/DELETEs assignment rows on the shared e2e_employee fixture via
  // /api/admin — the admin user detail page renders that assignment list,
  // so a parallel spec loading it observes the phantom row mid-assert.
  /assignments-manager\.spec\.js/,
  // Submits/approves trips on shared fixtures through /api/manager — the
  // per-account change lock serializes writers, so a parallel spec holding
  // it makes trip submits fail "423 Another change is in progress" on both
  // attempts (observed 2026-11-25; the lint's admin-only surface list does
  // not flag manager-scope writes).
  /manager-business-trips-concurrency\.spec\.js/,
  // Same shared-fixture trip-submit lock class as the concurrency spec —
  // overlay approve failed toBeHidden and the retry died on 423 (observed
  // 2026-11-25).
  /manager-business-trips-review\.spec\.js/,
  // Queue probes submit trips on the same shared fixture — 423 lock
  // collision recovered by retry in the 2026-11-25 run; serialized with
  // its sibling specs for class completeness.
  /manager-business-trips-queue\.spec\.js/,
  // seedEndedVacation scans bounded date windows on the shared employee
  // for a free gap — parallel absence writers exhaust every candidate
  // window ("no free ended vacation seed window found", observed
  // 2026-11-25; same saturation class as concurrent-absence-decision).
  /absence-correction-request\.spec\.js/,
  /absence-cancel-request\.spec\.js/,
  // Residual exact-oracle probes flip org feature flags and write direct
  // fixture rows/shared absences — same serialized shared-state class.
  /write-oracle-residual\.spec\.js/,
  // FM runtime verification exercises the shared admin notification test-mail
  // surface and drives the shared employee clock session through manual clock-out.
  /fm-runtime-verification\.spec\.js/,
]

export default defineConfig({
  testDir: 'tests/e2e',
  // 14 workers saturate the shared NC instance: login + page loads sporadically
  // exceed 60s (three canonical runs died on different victims mid-goto/login,
  // zero assertion failures). The budget must outlast the slowest legit page
  // load or pool flakes gate the entire stateful chain behind `dependencies`.
  timeout: 120_000,
  // One transient shared-instance flake must not abort the 31-project
  // dependent chain: project `dependencies` skip all downstream stateful
  // specs when any earlier project fails. A single retry recovers genuine
  // environmental blips (session-load races, NC throttle echoes) while real
  // defects still fail both attempts and correctly gate the tail — failed
  // tests surface as "flaky" in the report, never silently.
  retries: 1,
  // Normalize the shared instance before the first browser opens: fixture
  // passwords (external churn), brute-force testing mode, leaked core/lang.
  globalSetup: './tests/e2e/global-setup.js',
  // Durable user-language restore even when a run is interrupted (SIGINT /
  // crash): locale specs mutate shared users' core/lang via occ. Without this,
  // a killed run leaves e.g. pt_BR and poisons every sibling spec.
  globalTeardown: './tests/e2e/global-teardown.js',
  expect: { timeout: 10_000 },
  use: {
    baseURL,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  projects: [
    // Specs that persist per-user server state (theme/language) must not
    // interleave with the parallel pool or with each other — they share the
    // same test users. Each runs as its own project chained via
    // `dependencies`, which serializes them after the parallel suite.
    // For targeted local runs use `npx playwright test --no-deps`.
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
      testIgnore: STATEFUL_SPECS,
    },
    ...STATEFUL_SPECS.map((match, i) => ({
      name: `stateful-${i}`,
      use: { ...devices['Desktop Chrome'] },
      testMatch: match,
      dependencies: [i === 0 ? 'chromium' : `stateful-${i - 1}`],
    })),
    // Screenshot-matrix capture lives at e2e/ (gate contract: check-
    // screenshot-matrix.py looks for e2e/screenshot-matrix.json + spec).
    // Opt-in only — run with `--project=screenshot-matrix`; it is not part
    // of the default suite and never gates a regular test run.
    {
      name: 'screenshot-matrix',
      testDir: 'e2e',
      testMatch: 'capture-screenshot-matrix.spec.js',
      use: { ...devices['Desktop Chrome'] },
    },
  ],
})

