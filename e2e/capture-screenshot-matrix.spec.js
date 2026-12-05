/* eslint-env node */
// @ts-check
/**
 * ATLAS screenshot-matrix capture (design-system checklist §VISUAL gate).
 *
 * Drives every surface in e2e/screenshot-matrix.json through the declared
 * viewport × state × theme grid and writes PNGs into
 * .cursor/atlas-farm-v3/artifacts/arbeitszeitcheck/craft/web/. The companion
 * gate scripts/check-screenshot-matrix.py verifies completeness — a declared
 * matrix cell that produces no artifact fails the ready-gate craft stage.
 *
 * States:
 *   populated — seeded fixture data visible (manager scope lists, admin users)
 *   empty     — deterministic empty render: select the manager member with
 *               no seeded subordinate workload, then apply a real quick filter
 *   current   — state-invariant chrome (dashboard, settings, get-the-app) or
 *               surfaces whose population depends on fixture data we do not
 *               control here
 *
 * Roles: surfaces carry a `role` (EMPLOYEE/MANAGER/ADMIN) — the matrix logs in
 * once per role and captures that role's surfaces in one session.
 *
 * Run (opt-in — the env flag keeps the capture out of default suite runs):
 *   AZC_MATRIX=1 npx playwright test --project=screenshot-matrix
 */
import { test, expect } from '@playwright/test';
import { existsSync, mkdirSync, readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { login, credsFromEnv, hasCreds } from '../tests/e2e/helpers/auth.js';
import { apiAllowFailure } from '../tests/e2e/helpers/api.js';

const HERE = dirname(fileURLToPath(import.meta.url));
const MANIFEST = JSON.parse(readFileSync(join(HERE, 'screenshot-matrix.json'), 'utf8'));
const OUT = resolve(HERE, '../../../../.cursor/atlas-farm-v3/artifacts/arbeitszeitcheck', MANIFEST.outDir);
const APP = '/apps/arbeitszeitcheck';
const COMPOSE_CWD = resolve(HERE, '../../..');
const MATRIX_TS = new Date().toISOString().replace(/[-:]/g, '').replace(/\..*/, '') + 'Z';
const MATRIX_RUN_ID = `AZCDS-${MATRIX_TS}-${process.pid}`;
const MATRIX_FIXTURES = {
	timeEntryIds: [],
	absences: [],
	emptyUsers: [],
};

function composeExec(args, env = {}) {
	const envArgs = [];
	for (const [key, value] of Object.entries(env)) {
		envArgs.push('-e', `${key}=${value}`);
	}
	return execFileSync('docker', [
		'compose', 'exec', '-T', ...envArgs, ...args,
	], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 });
}

function matrixSql(sql) {
	return composeExec([
		'mariadb', 'mariadb', '-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-N', '-B', '-e', sql,
	]).trim();
}

function createEmptyPeopleFixture() {
	const uid = `azcds${Date.now().toString(36)}${process.pid.toString(36)}`.slice(0, 60);
	composeExec([
		'-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:add',
		'--generate-password', `--display-name=AZCDS empty ${uid}`, uid,
	]);
	const fixture = { uid, teamId: null };
	MATRIX_FIXTURES.emptyUsers.push(fixture);
	const managerUid = process.env.NC_MANAGER_USER || 'e2e_manager';
	const teamId = matrixSql(`SELECT team_id FROM oc_at_team_managers WHERE user_id = '${managerUid.replace(/'/g, "''")}' ORDER BY team_id LIMIT 1`).split(/\s+/)[0];
	if (!/^\d+$/.test(teamId)) {
		throw new Error(`no manager team available for matrix empty fixture (teamId=${teamId})`);
	}
	matrixSql(`INSERT INTO oc_at_team_members (team_id, user_id) VALUES (${Number(teamId)}, '${uid.replace(/'/g, "''")}')`);
	fixture.teamId = Number(teamId);
	return uid;
}

function cleanupEmptyPeopleFixtures() {
	const outcomes = [];
	while (MATRIX_FIXTURES.emptyUsers.length > 0) {
		const fixture = MATRIX_FIXTURES.emptyUsers.shift();
		try {
			if (fixture.teamId) {
				matrixSql(`DELETE FROM oc_at_team_members WHERE team_id = ${Number(fixture.teamId)} AND user_id = '${fixture.uid.replace(/'/g, "''")}'`);
			}
			composeExec(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:delete', fixture.uid]);
			outcomes.push(`${fixture.uid}:deleted`);
		} catch (error) {
			outcomes.push(`${fixture.uid}:cleanup_failed:${String(error?.message ?? error).slice(0, 120)}`);
		}
	}
	return outcomes;
}

/**
 * Apply a user theme client-side (theme--* / data-theme-* / data-themes) —
 * the same mechanism Nextcloud emits for a user-pinned theme, so pixels are
 * identical but no occ writes hit the shared instance.
 */
async function applyTheme(page, theme) {
	await page.evaluate((id) => {
		const body = document.body;
		['theme--light', 'theme--dark', 'theme--dark-highcontrast', 'theme--light-highcontrast']
			.forEach((c) => body.classList.remove(c));
		['data-theme-default', 'data-theme-light', 'data-theme-dark', 'data-theme-dark-highcontrast', 'data-theme-light-highcontrast']
			.forEach((a) => body.removeAttribute(a));
		body.removeAttribute('data-themes');
		if (id === 'dark') {
			body.classList.add('theme--dark');
			body.setAttribute('data-theme-dark', 'true');
			body.setAttribute('data-themes', 'dark');
		} else {
			body.classList.add('theme--light');
			body.setAttribute('data-theme-light', 'true');
			body.setAttribute('data-themes', 'default');
		}
	}, theme);
}

/**
 * Two painted frames — the real "rendered" signal — but bounded: in old
 * headless the compositor only produces frames on demand, so an unbounded
 * requestAnimationFrame evaluate can starve forever on an otherwise static
 * page (observed: EMPLOYEE sweep hung >10min on /timeline with an idle
 * renderer, 2026-10-22). 10s cap keeps the painted-frame guarantee while
 * never stalling a cell.
 */
async function paintedFrames(page) {
	await page.evaluate(() => new Promise((res) => {
		const t = setTimeout(res, 10_000);
		requestAnimationFrame(() => requestAnimationFrame(() => { clearTimeout(t); res(); }));
	})).catch(() => {});
}

/** Wait for a painted frame — the real "rendered" signal, not a blind settle. */
async function settle(page, path) {
	await page.goto(`${APP}${path}`, { waitUntil: 'domcontentloaded' });
	await page.waitForLoadState('networkidle', { timeout: 15_000 }).catch(() => {});
	await page.waitForSelector('#app-content', { timeout: 30_000 });
	// two painted frames before the shutter
	await paintedFrames(page);
}

/**
 * The scope-list pages gate their results behind a "Show" submit AND ambient
 * seed data ages out of the default range (see table-width-desktop.spec.js).
 * Populated producers therefore seed a row via the manager API first, then
 * drive the filter form — same as the sibling specs.
 */
const SEED_EMP = () => process.env.NC_EMPLOYEE_USER || 'e2e_employee';
const fmtDE = (d) => `${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}.${d.getFullYear()}`;
const fmtISO = (d) => d.toISOString().slice(0, 10);

/**
 * Range pickers are readonly inputs driven by the calendar widget — fill()
 * rejects them. Set the value via the DOM and dispatch input/change so the
 * page's own listeners pick it up (same pattern as bachus-web-list-filters).
 */
async function setDateValue(page, selector, value) {
	await page.locator(selector).evaluate((el, v) => {
		el.removeAttribute('readonly');
		el.value = v;
		el.dispatchEvent(new Event('input', { bubbles: true }));
		el.dispatchEvent(new Event('change', { bubbles: true }));
	}, value);
}

async function fillRangeAndShow(page, startSel, endSel, submitSel, days) {
	const start = new Date(Date.now() - days * 86400000);
	const end = new Date(Date.now() + days * 86400000);
	await setDateValue(page, startSel, fmtDE(start));
	await setDateValue(page, endSel, fmtDE(end));
	await page.locator(submitSel).click();
}

const STATE_PRODUCERS = {
	populated: {
		'manager-people': async (page) => {
			const search = page.locator('#manager-people-employee-filter-search');
			if (await search.count()) {
				await search.fill('');
				await page.locator('#manager-people-filter-form').evaluate((f) => f.requestSubmit());
			}
			await expect(page.locator('#manager-people-body tr').first()).toBeVisible({ timeout: 30_000 });
		},
		'manager-time-entries': async (page) => {
			const yesterday = new Date(Date.now() - 86400000);
			const seeded = await apiAllowFailure(page, 'POST', `${APP}/api/manager/employee-time-entries`, {
				data: {
					userId: SEED_EMP(),
					date: fmtDE(yesterday),
					startTime: '08:00',
					endTime: '12:00',
					reason: `${MATRIX_RUN_ID} populated time entry`,
				},
			});
			if (seeded.ok && seeded.json?.entry?.id) {
				MATRIX_FIXTURES.timeEntryIds.push(Number(seeded.json.entry.id));
			}
			await fillRangeAndShow(page, '#start-date-filter', '#end-date-filter', '#employee-time-entries-submit', 60);
			await expect(page.locator('.manager-scope-page__results-table tbody tr').first()).toBeVisible({ timeout: 30_000 });
		},
		'manager-absences': async (page) => {
			// Probe forward weeks for a free window — shared dev users
			// accumulate approved absences across runs (atlas-api-mutations).
			// Track the accepted window so the Show range actually covers it.
			let seededSd = null;
			for (let w = 0; w < 40 && !seededSd; w++) {
				const sd = new Date(Date.now() + (7 + w * 7) * 86400000);
				const ed = new Date(Date.now() + (8 + w * 7) * 86400000);
				const res = await apiAllowFailure(page, 'POST', `${APP}/api/manager/employee-absences`, {
					data: {
						userId: SEED_EMP(),
						type: 'special_leave',
						startDate: fmtISO(sd),
						endDate: fmtISO(ed),
						reason: `${MATRIX_RUN_ID} populated absence`,
					},
				});
				if (res.ok) {
					seededSd = sd;
					if (res.json?.absence?.id) {
						MATRIX_FIXTURES.absences.push({ id: Number(res.json.absence.id), updatedAt: res.json.absence.updatedAt || '' });
					}
				}
			}
			// Default to a wide window when no fresh seed landed — ambient rows
			// may still exist inside it.
			const start = seededSd ? new Date(seededSd.getTime() - 30 * 86400000) : new Date(Date.now() - 180 * 86400000);
			const end = new Date(start.getTime() + 360 * 86400000);
			await setDateValue(page, '#employee-absences-start-date-filter', fmtDE(start));
			await setDateValue(page, '#employee-absences-end-date-filter', fmtDE(end));
			await page.locator('#employee-absences-submit').click();
			await expect(page.locator('.manager-scope-page__results-table tbody tr').first()).toBeVisible({ timeout: 30_000 });
		},
		'admin-users': async (page) => {
			await expect(page.locator('tbody tr').first()).toBeVisible({ timeout: 30_000 });
		},
	},
	empty: {
		'manager-people': async (page) => {
			// Pick a freshly provisioned scoped member through the combobox,
			// then apply the pending-requests quick filter. The unique account
			// has no workload rows, so this exercises a real server-filtered
			// empty list rather than a validation error or a mocked response.
			const emptyUid = createEmptyPeopleFixture();
			await page.locator('#manager-people-employee-filter-search').fill(emptyUid);
			await page.locator(`#manager-people-employee-filter-listbox .user-picker__item[data-user-id="${emptyUid}"]`).click();
			await page.locator('#manager-people-quick-filters [data-value="pending_absences"]').click();
			await expect(page.locator('#manager-people-filter-error')).toBeHidden({ timeout: 30_000 });
			await expect(page.locator('#manager-people-empty')).toBeVisible({ timeout: 30_000 });
		},
	},
};

function shotName(surface, state, vp, theme) {
	return `${MANIFEST.prefix}-${surface.id}-${state}-${vp.name}${theme === 'dark' ? '-dark' : ''}.png`;
}

function* matrixCells(theme, role) {
	for (const surface of MANIFEST.surfaces) {
		if ((surface.role || 'EMPLOYEE') !== role) { continue; }
		for (const state of surface.states) {
			for (const vp of MANIFEST.viewports) {
				if (theme === 'dark' && (!surface.dark || vp.name !== 'desktop' || state !== surface.states[0])) { continue; }
				yield { surface, state, vp };
			}
		}
	}
}

const ROLES = [...new Set(MANIFEST.surfaces.map((s) => s.role || 'EMPLOYEE'))];

test.describe('SCREENSHOT_MATRIX capture', () => {
	// One role sweep = up to ~33 cells × full goto+settle+shot. On the shared
	// farm instance under parallel load a cell costs ~30-50s, so EMPLOYEE
	// needs ~20-30 min; 600s repeatedly timed out mid-sweep (2026-10-22).
	test.setTimeout(1_800_000);
	test.skip(!process.env.AZC_MATRIX, 'Opt-in capture — run with AZC_MATRIX=1 --project=screenshot-matrix');

	test.afterEach(async ({ browser }) => {
		const timeEntryIds = MATRIX_FIXTURES.timeEntryIds.splice(0);
		const absences = MATRIX_FIXTURES.absences.splice(0);
		const outcome = { timeEntries: [], absences: [], emptyUsers: [] };
		if (timeEntryIds.length > 0) {
			let ctx = null;
			try {
				ctx = await browser.newContext();
				const page = await ctx.newPage();
				await login(page, credsFromEnv('EMPLOYEE'));
				await page.goto(`${APP}/time-entries`);
				for (const id of timeEntryIds) {
					const res = await apiAllowFailure(page, 'DELETE', `${APP}/api/time-entries/${id}`, {});
					outcome.timeEntries.push({ id, status: res.status, ok: res.ok });
				}
			} catch (error) {
				outcome.timeEntries.push({ error: String(error?.message ?? error).slice(0, 160) });
			} finally {
				if (ctx) await ctx.close().catch(() => {});
			}
		}
		if (absences.length > 0) {
			let ctx = null;
			try {
				ctx = await browser.newContext();
				const page = await ctx.newPage();
				await login(page, credsFromEnv('MANAGER'));
				await page.goto(`${APP}/manager/absences`);
				for (const absence of absences) {
					const res = await apiAllowFailure(page, 'POST', `${APP}/api/manager/employee-absences/${absence.id}/cancel`, {
						data: { expectedUpdatedAt: absence.updatedAt, reason: `${MATRIX_RUN_ID} teardown` },
					});
					outcome.absences.push({ id: absence.id, status: res.status, ok: res.ok });
				}
			} catch (error) {
				outcome.absences.push({ error: String(error?.message ?? error).slice(0, 160) });
			} finally {
				if (ctx) await ctx.close().catch(() => {});
			}
		}
		outcome.emptyUsers = cleanupEmptyPeopleFixtures();
		if (outcome.timeEntries.length || outcome.absences.length || outcome.emptyUsers.length) {
			console.log(`[matrix] teardown ${JSON.stringify(outcome)}`);
		}
	});

	for (const role of ROLES) {
		test(`captures every manifest cell as ${role}`, async ({ page }) => {
			test.skip(!hasCreds(role), `Requires NC_${role}_USER / NC_${role}_PASS`);
			await login(page, credsFromEnv(role));
			page.setDefaultTimeout(30_000);
			mkdirSync(OUT, { recursive: true });
			const missing = [];

			for (const theme of ['light', 'dark']) {
				for (const { surface, state, vp } of matrixCells(theme, role)) {
					await page.setViewportSize({ width: vp.width, height: vp.height });
					await settle(page, surface.path);
					await applyTheme(page, theme);
					const produce = (STATE_PRODUCERS[state] || {})[surface.id];
					if (state === 'empty') {
						expect(produce, `no empty-state producer for ${surface.id}`).toBeTruthy();
					}
					if (produce) { await produce(page); }
					const file = join(OUT, shotName(surface, state, vp, theme));
					// #app-content scrolls internally — a viewport-height screenshot
					// would only capture the fold. Grow the viewport to the
					// scroller's full content height (capped for pathological pages).
					const contentH = await page.evaluate(() =>
						(document.querySelector('#app-content') || document.documentElement).scrollHeight);
					const shotH = Math.min(Math.max(contentH + 60, vp.height), 8192);
					if (shotH !== vp.height) {
						await page.setViewportSize({ width: vp.width, height: shotH });
						await paintedFrames(page);
					}
					console.log(`[matrix] ${shotName(surface, state, vp, theme)}`);
					await page.screenshot({ path: file, timeout: 60_000 });
					if (!existsSync(file)) { missing.push(file); }
				}
			}

			expect(missing, `matrix cells missing: ${missing.join(', ')}`).toEqual([]);
		});
	}
});
