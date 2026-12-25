// Release smoke suite — green, or no release.
// Runs against WordPress Playground with The Events Calendar installed and
// two seeded TEC events carrying PCO meta (tests/blueprint.json).
// No Planning Center credentials are configured, so the plugin must degrade
// gracefully — a friendly notice, never a fatal.
const { test, expect } = require('@playwright/test');

// PHP problems surface as text in the page body, not HTTP errors.
const PHP_ERRORS = /Fatal error|Parse error|Warning: |Notice: |Deprecated: /;

async function expectClean(page) {
  const body = await page.locator('body').innerText();
  expect(body).not.toMatch(PHP_ERRORS);
}

test.describe('The Events Calendar integration', () => {
  test('TEC REST API returns the seeded events', async ({ request }) => {
    const res = await request.get('/wp-json/tribe/events/v1/events');
    expect(res.status()).toBe(200);
    const data = await res.json();
    const titles = JSON.stringify(data.events || []);
    expect(titles).toContain('Youth Group Kickoff');
    expect(titles).toContain('Fall Marriage Retreat');
  });

  test('events archive renders the seeded events without PHP errors', async ({ page }) => {
    await page.goto('/?post_type=tribe_events');
    await expectClean(page);
    // Auto-retrying assertion: the custom-tables occurrence sync can lag the
    // first paint, so wait for the event to appear rather than snapshotting once.
    await expect(page.locator('body')).toContainText('Youth Group Kickoff');
  });

  test('single event page renders without PHP errors', async ({ page, request }) => {
    const data = await (await request.get('/wp-json/tribe/events/v1/events')).json();
    expect(data.events.length).toBeGreaterThanOrEqual(1);
    await page.goto(data.events[0].url);
    await expectClean(page);
    // Planning Center's ID numbers belong on the edit screen, not here.
    const workday = data.events.find((e) => e.title === 'Church Workday');
    await page.goto(workday.url);
    await expect(page.locator('body')).toContainText('Church Workday');
    await expect(page.locator('body')).not.toContainText(/Planning Center Source|PCO Event ID/);
  });
});

// The blueprint runs three real syncs against a fake Planning Center
// (mu-plugins/smoke-pco-mock.php): a normal feed, the same feed with an event
// renamed, then a 401 with "delete removed events" on.
test.describe('PCO sync (mocked Planning Center)', () => {
  async function eventTitles(request) {
    const res = await request.get('/wp-json/tribe/events/v1/events?per_page=50');
    expect(res.status()).toBe(200);
    return ((await res.json()).events || []).map((e) => e.title);
  }

  test('all-day PCO event (midnight start) is created in TEC', async ({ request }) => {
    expect(await eventTitles(request)).toContain('Church Workday');
  });

  test('event renamed in PCO is updated even though its instance updated_at did not change', async ({ request }) => {
    const titles = await eventTitles(request);
    expect(titles).toContain('Leadership Prayer Breakfast');
    expect(titles).not.toContain('Leadership Breakfast');
  });

  // The first sync runs on WordPress's default UTC+0, so a 6 pm event lands at
  // 11 pm; the blueprint then sets America/New_York, as a church would on
  // noticing. Church Workday is unchanged in PCO, so only the timezone check
  // can move it — and it moves to midnight, which TEC once rejected.
  test('fixing the site timezone moves already-synced events to local time', async ({ request }) => {
    const res = await request.get('/wp-json/tribe/events/v1/events?per_page=50');
    expect(res.status()).toBe(200);
    const events = (await res.json()).events || [];
    const byTitle = (title) => events.find((e) => e.title === title);

    expect(byTitle('Church Workday').timezone).toBe('America/New_York');
    expect(byTitle('Church Workday').start_date).toMatch(/ 00:00:00$/);
    expect(byTitle('Leadership Prayer Breakfast').start_date).toMatch(/ 08:00:00$/);
  });

  test('an all-day event is marked all day, at the place Planning Center gives', async ({ request }) => {
    const events = (await (await request.get('/wp-json/tribe/events/v1/events?per_page=50')).json()).events;
    const workday = events.find((e) => e.title === 'Church Workday');
    expect(workday.all_day).toBe(true);
    expect(workday.venue).toMatchObject({ venue: 'Fellowship Hall', address: '12 Main St', city: 'Cedar Falls', zip: '17000' });
  });

  test('a canceled date shows its own name, its public time and "Canceled", with nothing to register for', async ({ page, request }) => {
    const events = (await (await request.get('/wp-json/tribe/events/v1/events?per_page=50')).json()).events;
    const picnic = events.find((e) => e.title === 'Picnic at the Lake');
    expect(picnic.start_date).toMatch(/ 12:00:00$/);
    expect(picnic.end_date).toMatch(/ 14:00:00$/);
    await page.goto(picnic.url);
    await expect(page.locator('body')).toContainText('Canceled');
    await expect(page.locator('.cctec-single-register')).toHaveCount(0);
  });

  test("an event card shows the church's local time", async ({ request }) => {
    const { breakfast } = await (await request.get('/?smoke_edits=state')).json();
    expect(breakfast.card).toContain('8:00 am – 9:00 am');
  });

  test('a second sync waits its turn', async ({ request }) => {
    expect(await (await request.get('/?smoke_edits=busy')).json()).toMatchObject({ busy: true, created: 0 });
  });

  // Two of the blueprint's syncs run while Registrations is down, the second with no saved
  // signups to fall back on: the link has to survive both.
  test('a matched signup links to its Church Center event page, not the login-gated form', async ({ request }) => {
    const res = await request.get('/wp-json/tribe/events/v1/events?per_page=50');
    expect(res.status()).toBe(200);
    const workday = ((await res.json()).events || []).find((e) => e.title === 'Church Workday');
    expect(workday.website).toBe('https://smoke.churchcenter.com/registrations/events/777');
  });

  test('events not listed in Church Center never reach the public site', async ({ request }) => {
    const titles = await eventTitles(request);
    expect(titles).toContain('Church Workday');
    expect(titles).not.toContain('Staff Meeting');
    expect(titles).not.toContain('Volunteer Thank-You Dinner');
  });

  test("stops, and removes nothing, when Planning Center doesn't say what's listed", async ({ page, request }) => {
    const titles = await eventTitles(request);
    expect(titles).toContain('Church Workday');
    expect(titles).toContain('Leadership Prayer Breakfast');

    await page.goto('/wp-admin/options-general.php?page=cctec-settings');
    await expect(page.locator('#cctec-log')).toContainText("didn't say which events are listed in Church Center");
  });

  test('a PCO API error is logged and does not trash synced events', async ({ page, request }) => {
    const titles = await eventTitles(request);
    expect(titles).toContain('Church Workday');
    expect(titles).toContain('Leadership Prayer Breakfast');

    await page.goto('/wp-admin/options-general.php?page=cctec-settings');
    await expect(page.locator('#cctec-log')).toContainText('Failed to fetch event instances');
    await expect(page.locator('#cctec-log')).not.toContainText('Trashed post');
  });
});

test.describe('Admin pages', () => {
  test('settings page (options-general.php?page=cctec-settings) renders without PHP errors', async ({ page }) => {
    await page.goto('/wp-admin/options-general.php?page=cctec-settings');
    // Playground --login auto-authenticates as admin; if we ended up on a
    // login form, auth is broken and every admin assertion is meaningless.
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    const body = await page.locator('body').innerText();
    expect(body).toContain('PCO Events Sync');
  });

  // The blueprint's last step deletes the scheduled sync, as happened to a live
  // site: the plugin was still active, so activation never ran to recreate it.
  test('a scheduled sync that went missing is put back', async ({ page }) => {
    await page.goto('/wp-admin/options-general.php?page=cctec-settings');
    await expect(page.locator('.cctec-status-bar')).toContainText('Next sync:');
    await expect(page.locator('.cctec-status-bar')).not.toContainText('Not scheduled');
  });

  test('settings page warns when the site timezone is a UTC offset, not a city', async ({ page }) => {
    const settings = '/wp-admin/options-general.php?page=cctec-settings';
    async function setTimezone(value) {
      await page.goto('/wp-admin/options-general.php');
      await page.locator('#timezone_string').selectOption(value);
      // Submitted directly: while the site is on UTC, TEC's own timezone notice
      // keeps Save Changes from ever counting as "stable" for a click.
      await page.locator('#submit').evaluate((btn) => btn.form.requestSubmit(btn));
      // Not waitForURL: WordPress strips settings-updated=true from the address
      // bar (replaceState) before the load event fires.
      await expect(page.locator('#setting-error-settings_updated')).toBeVisible();
    }

    await page.goto(settings);
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expect(page.locator('.cctec-timezone-warning')).toHaveCount(0);

    await setTimezone('UTC+0');
    try {
      await page.goto(settings);
      await expect(page.locator('.cctec-timezone-warning')).toContainText('UTC+0');
    } finally {
      await setTimezone('America/New_York');
    }
  });

  test('TEC events list shows seeded events with PCO meta intact', async ({ page }) => {
    await page.goto('/wp-admin/edit.php?post_type=tribe_events');
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    // Auto-retrying assertion on the list-table row: the WP_List_Table body can
    // render a beat after #wpwrap on a cold Playground boot.
    await expect(page.locator('#the-list')).toContainText('Youth Group Kickoff');
  });

  test('plugins screen shows both plugins active without notices', async ({ page }) => {
    await page.goto('/wp-admin/plugins.php');
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    const body = await page.locator('body').innerText();
    expect(body).toContain('PCO Events');
    expect(body).toContain('The Events Calendar');
  });
});

// Planning Center's sign-in is faked by mu-plugins/smoke-oauth.php. Each test
// stands in for Planning Center and the comms.church relay: it reads where the
// plugin sends the admin, then comes back the way the relay would.
test.describe.serial('Connect to Planning Center', () => {
  const SETTINGS = '/wp-admin/options-general.php?page=cctec-settings';
  const card = (page) => page.locator('.cctec-connection');
  // Pressed directly: in the test browser these never count as "stable" for a
  // click (same as Save Changes above), though the page itself runs smoothly.
  const press = (locator) => locator.evaluate((el) => el.click());
  const lastLog = (page) => page.locator('.cctec-log-table tbody tr').first();

  async function startConnecting(page) {
    await page.goto(SETTINGS);
    return follow(page, page.getByRole('link', { name: /^(Connect|Reconnect) to Planning Center$/ }));
  }

  async function follow(page, link) {
    const href = await link.getAttribute('href');
    const res = await page.request.get(href, { maxRedirects: 0 });
    expect(res.status()).toBe(302);
    const sentTo = new URL(res.headers().location);
    const state = JSON.parse(Buffer.from(sentTo.searchParams.get('state'), 'base64url').toString());
    return { sentTo, state };
  }

  async function comeBack(page, state, params) {
    const back = new URL(state.r);
    for (const [k, v] of Object.entries({ n: state.n, ...params })) back.searchParams.set(k, v);
    await page.goto(back.href);
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
  }

  async function connect(page, kind, extra = {}) {
    const { sentTo, state } = await startConnecting(page);
    await comeBack(page, state, { code: `${kind}.${sentTo.searchParams.get('code_challenge')}`, ...extra });
  }

  // From the "wrong church" notice: agree to switch, then come back as `kind`.
  async function switchTo(page, kind) {
    const { sentTo, state } = await follow(page, page.getByRole('link', { name: /^Switch this site to / }));
    await comeBack(page, state, { code: `${kind}.${sentTo.searchParams.get('code_challenge')}` });
  }

  async function disconnect(page) {
    await page.goto(SETTINGS);
    await press(card(page).getByRole('link', { name: 'Disconnect', exact: true }));
    await expect(card(page)).toContainText('Connect to Planning Center');
  }

  async function syncNow(page) {
    await page.goto(SETTINGS);
    await press(page.getByRole('button', { name: 'Sync Now' }));
    await expect(page.locator('.notice', { hasText: 'Sync complete' })).toBeVisible({ timeout: 30_000 });
  }

  test.afterAll(async ({ browser }) => {
    const context = await browser.newContext({ storageState: 'test-results/.auth/admin.json', baseURL: 'http://127.0.0.1:9402' });
    const page = await context.newPage();
    await page.goto(SETTINGS);
    if (await card(page).getByRole('link', { name: 'Disconnect', exact: true }).count()) await disconnect(page);
    await context.close();
  });

  test('stays hidden until the plugin has an app to connect with', async ({ page }) => {
    await page.goto(`${SETTINGS}&smoke_no_oauth=1`);
    await expect(page.locator('#cctec_app_id')).toBeVisible();
    await expect(card(page)).toHaveCount(0);
  });

  test('the saved secret is never printed back, and a blank field keeps it', async ({ page }) => {
    const form = `${SETTINGS}&smoke_no_oauth=1`;
    const save = async (id, secret) => {
      await page.goto(form);
      await page.locator('#cctec_app_id').fill(id);
      await page.locator('#cctec_secret').fill(secret);
      await page.locator('#cctec_secret').evaluate((el) => el.form.requestSubmit());
      await expect(page.locator('#setting-error-settings_updated')).toBeVisible();
    };
    const stored = async () => {
      await page.goto('/wp-admin/options.php');
      const field = page.locator('[name="cctec_secret"]');
      return (await field.count()) ? field.inputValue() : '';
    };
    await save('old-id', 'hush-hush');
    await page.goto(form);
    expect(await page.content()).not.toContain('hush-hush');
    await expect(page.locator('#cctec_secret')).toHaveAttribute('placeholder', /Saved/);
    await save('old-id', '');
    expect(await stored()).toBe('hush-hush');
    // Clearing the Application ID clears both.
    await save('', '');
    expect(await stored()).toBe('');
  });

  test('sends the admin to Planning Center with nothing secret', async ({ page }) => {
    const { sentTo, state } = await startConnecting(page);
    expect(sentTo.origin + sentTo.pathname).toBe('https://api.planningcenteronline.com/oauth/authorize');
    const q = Object.fromEntries(sentTo.searchParams);
    expect(q).toMatchObject({
      client_id: 'smoke-client', response_type: 'code', code_challenge_method: 'S256',
      redirect_uri: 'https://relay.example/pco-connect/', scope: 'openid registrations calendar',
    });
    expect(q.code_challenge).toMatch(/^[\w-]{43}$/);
    expect(sentTo.href).not.toContain('secret');
    // The relay refuses anything that isn't shaped exactly like this.
    expect(state.r).toMatch(/\/wp-admin\/admin-post\.php\?action=cctec_oauth_return$/);
    expect(state.n).toMatch(/^[\w-]{16,128}$/);
  });

  test('ignores an approval this admin did not start', async ({ page }) => {
    const { sentTo, state } = await startConnecting(page);
    const code = `good.${sentTo.searchParams.get('code_challenge')}`;
    await comeBack(page, { ...state, n: 'x'.repeat(32) }, { code });
    await expect(page.locator('.notice-warning', { hasText: 'expired' })).toBeVisible();
    await expect(card(page)).toContainText('Connect to Planning Center');
    // It doesn't spoil the real attempt, which then works exactly once.
    await comeBack(page, state, { code });
    await expect(card(page)).toContainText('Connected to Smoke Church');
    await comeBack(page, state, { code });
    await expect(page.locator('.notice-warning', { hasText: 'expired' })).toBeVisible();
    await disconnect(page);
  });

  test('saying no at Planning Center connects nothing', async ({ page }) => {
    const { state } = await startConnecting(page);
    await comeBack(page, state, { error: 'denied' });
    await expect(page.locator('.notice-warning', { hasText: "wasn't connected" })).toBeVisible();
    await expect(card(page)).toContainText('Connect to Planning Center');
  });

  test('refuses someone who cannot see the events, and says which product', async ({ page }) => {
    await connect(page, 'noaccess');
    await expect(page.locator('.notice-warning', { hasText: 'Not connected' })).toContainText("doesn't have access to Calendar");
    await expect(card(page)).toContainText('Connect to Planning Center');
  });

  const wrongChurch = (page) => page.locator('.notice-warning', { hasText: 'Not connected' });

  test("refuses another church, which would trash this church's events", async ({ page }) => {
    await connect(page, 'church2');
    await expect(wrongChurch(page)).toContainText("You signed in to Second Church, but this site's events come from Smoke Church");
    await expect(card(page)).toContainText('Connect to Planning Center');

    // Agreeing to switch to one church doesn't cover a different one.
    await switchTo(page, 'church3');
    await expect(wrongChurch(page)).toContainText('You signed in to Third Church');
    await expect(card(page)).toContainText('Connect to Planning Center');
  });

  test('can switch churches on purpose, and then belongs to the new one', async ({ page }) => {
    await connect(page, 'church2');
    await switchTo(page, 'church2');
    await expect(card(page)).toContainText('Connected to Second Church');
    await disconnect(page);

    await connect(page, 'good');
    await expect(wrongChurch(page)).toContainText("this site's events come from Second Church");
    await switchTo(page, 'good');
    await expect(card(page)).toContainText('Connected to Smoke Church');
    await disconnect(page);
  });

  test("asks first when it can't tell whose events the site already has", async ({ page }) => {
    await connect(page, 'good', { smoke_unknown_church: 1 });
    await expect(wrongChurch(page)).toContainText("couldn't tell which church");
    await expect(page.getByRole('link', { name: 'Switch this site to Smoke Church' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Yes, connect Smoke Church' })).toBeVisible();
    await expect(card(page)).toContainText('Connect to Planning Center');
  });

  test('connects, replaces the pasted token, and syncs', async ({ page }) => {
    await page.goto(`${SETTINGS}&smoke_no_oauth=1`);
    await page.locator('#cctec_app_id').fill('old-id');
    await page.locator('#cctec_secret').fill('old-secret');
    await page.locator('#submit').evaluate((btn) => btn.form.requestSubmit(btn));
    await expect(page.locator('#setting-error-settings_updated')).toBeVisible();
    await page.goto(SETTINGS);
    await expect(card(page)).toContainText('still uses the Personal Access Token');

    // The token is the only clue to whose events these are.
    await connect(page, 'church2', { smoke_unknown_church: 1 });
    await expect(wrongChurch(page)).toContainText("this site's events come from Smoke Church");
    await expect(card(page)).toContainText('still uses the Personal Access Token');

    await connect(page, 'good', { smoke_unknown_church: 1 });
    await expect(card(page)).toContainText('Connected to Smoke Church by Pat Smith.');
    await expect(page.locator('#cctec_app_id')).toHaveCount(0);
    await page.goto(`${SETTINGS}&smoke_no_oauth=1`);
    await expect(page.locator('body')).not.toContainText('old-id');

    await syncNow(page);
    await expect(lastLog(page)).toContainText('errors 0');

    await disconnect(page);
    await page.goto(`${SETTINGS}&smoke_no_oauth=1`);
    await expect(page.locator('#cctec_app_id')).toHaveValue('');
  });

  test('publishes hidden events only when the church opts in, and takes them down again', async ({ page, request }) => {
    const titles = async () => ((await (await request.get('/wp-json/tribe/events/v1/events?per_page=50')).json()).events || []).map((e) => e.title);
    const setHidden = async (on) => {
      await page.goto(SETTINGS);
      await page.locator('#cctec_include_hidden').evaluate((box, value) => { box.checked = value; }, on);
      await page.locator('#submit').evaluate((btn) => btn.form.requestSubmit(btn));
      await expect(page.locator('#setting-error-settings_updated')).toBeVisible();
    };

    await connect(page, 'good');
    await syncNow(page);
    expect(await titles()).not.toContain('Staff Meeting');

    await setHidden(true);
    await syncNow(page);
    expect(await titles()).toEqual(expect.arrayContaining(['Staff Meeting', 'Volunteer Thank-You Dinner', 'Church Workday']));

    await setHidden(false);
    await syncNow(page);
    const after = await titles();
    expect(after).not.toContain('Staff Meeting');
    expect(after).not.toContain('Volunteer Thank-You Dinner');
    expect(after).toContain('Church Workday');
    await expect(page.locator('#cctec-log')).toContainText('not listed in Church Center');

    await disconnect(page);
  });

  test('Manual wins keeps an edited event, and one button goes back to Planning Center', async ({ page, request }) => {
    const events = async (what = 'state') => (await request.get(`/?smoke_edits=${what}`)).json();
    const setStrategy = async (value) => {
      await page.goto(SETTINGS);
      await page.locator('#cctec_conflict_strategy').selectOption(value);
      await page.locator('#submit').evaluate((btn) => btn.form.requestSubmit(btn));
      await expect(page.locator('#setting-error-settings_updated')).toBeVisible();
    };
    const openWorkday = async () => {
      const { workday } = await events();
      await page.goto(`/wp-admin/post.php?post=${workday.id}&action=edit`);
      return page.locator('#cctec-event');
    };

    await connect(page, 'good');
    await setStrategy('manual_wins');
    // Nobody has edited anything: both follow Planning Center.
    expect(await events('changed')).toMatchObject({ workday: { edited: false }, breakfast: { edited: false } });
    await syncNow(page);
    expect(await events()).toMatchObject({ workday: { edited: false, current: true }, breakfast: { edited: false, current: true } });
    await expect(await openWorkday()).toContainText('This event follows Planning Center');
    await expect(page.locator('.cctec-repull')).toHaveCount(0);

    await events('edit');
    await events('changed');
    await syncNow(page);
    expect(await events()).toMatchObject({
      workday: { title: 'Workday, Bring Gloves', edited: true, current: false },
      breakfast: { edited: false, current: true },
    });

    await expect(await openWorkday()).toContainText('It has changed in Planning Center since');
    page.once('dialog', (dialog) => dialog.accept());
    await press(page.locator('.cctec-repull'));
    await expect(page.locator('#cctec-event')).toContainText('This event follows Planning Center', { timeout: 30_000 });
    expect(await events()).toMatchObject({ workday: { title: 'Church Workday', edited: false, current: true } });

    await setStrategy('pco_wins');
    await events('edit');
    await events('changed');
    await syncNow(page);
    expect((await events()).workday.title).toBe('Church Workday');
    await disconnect(page);
  });

  for (const [kind, label] of [['expired', 'has expired'], ['cutoff', 'was ended early']]) {
    test(`renews by itself when its access ${label}`, async ({ page }) => {
      await connect(page, kind);
      await expect(card(page)).toContainText('Connected to Smoke Church');
      await syncNow(page);
      await expect(lastLog(page)).toContainText('errors 0');
      await expect(card(page)).toContainText('Connected to Smoke Church');
      await disconnect(page);
    });
  }

  test('warns everywhere when it can no longer renew, and keeps the events', async ({ page, request }) => {
    const before = (await (await request.get('/wp-json/tribe/events/v1/events?per_page=50')).json()).events.length;
    await connect(page, 'revoked');
    await syncNow(page);
    await expect(lastLog(page)).toContainText('errors 1');
    await expect(page.locator('.cctec-api-status')).toHaveText(/Planning Center disconnected/);

    await page.goto('/wp-admin/index.php');
    await expect(page.locator('.cctec-oauth-lost')).toContainText('events have stopped syncing');
    const after = (await (await request.get('/wp-json/tribe/events/v1/events?per_page=50')).json()).events.length;
    expect(after).toBe(before);

    await connect(page, 'good');
    await expect(card(page)).toContainText('Connected to Smoke Church');
    await page.goto('/wp-admin/index.php');
    await expect(page.locator('.cctec-oauth-lost')).toHaveCount(0);
  });

  test('the saved connection is encrypted', async ({ page }) => {
    await page.goto('/wp-admin/options.php');
    const saved = await page.locator('[name="cctec_oauth"]').inputValue();
    expect(saved.length).toBeGreaterThan(40);
    const raw = saved + Buffer.from(saved, 'base64').toString('latin1');
    expect(raw).not.toMatch(/good|renewable|Smoke Church/);
  });
});

// Registrations mode through mu-plugins/smoke-signups.php: two signups, one of them hidden
// in Church Center, which Planning Center's API doesn't mention.
test.describe.serial('Public signups', () => {
  const run = async (page, q = {}) => {
    const res = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'smoke_signups', q: JSON.stringify(q) } });
    expect(res.ok()).toBeTruthy();
    const { data } = await res.json();
    expect(data.html).not.toMatch(PHP_ERRORS);
    return data;
  };

  test('only chosen signups reach the calendar, and unticking takes one off', async ({ page }) => {
    expect((await run(page, { ids: [] })).published).toEqual([]);
    expect((await run(page, { ids: ['901'] })).published).toEqual(['Family Camp']);
    expect((await run(page, { ids: ['901'], categories: ['5'] })).published).toEqual(['Elder Retreat', 'Family Camp']);
    expect((await run(page, { ids: ['901'] })).published).toEqual(['Family Camp']);
  });

  test('unticking a signup takes every copy of its event off', async ({ page }) => {
    const before = await run(page, { ids: ['901', '902'], copies: '902', screen: true });
    expect(before.published.filter((title) => title === 'Elder Retreat').length).toBeGreaterThanOrEqual(3);
    expect((await run(page, { ids: ['901'] })).published).toEqual(['Family Camp']);
  });

  test('a sync clears copies older versions left, and keeps one', async ({ page }) => {
    const { published } = await run(page, { ids: ['901', '902'], copies: '902' });
    expect(published).toEqual(['Elder Retreat', 'Family Camp']);
    expect((await run(page, { ids: ['901'] })).published).toEqual(['Family Camp']);
  });

  test('an updated site keeps its events, adds nothing new, and is asked to review', async ({ page }) => {
    const data = await run(page, { forget: true });
    expect(data).toMatchObject({ published: ['Family Camp'], chosen: ['901'], review: 1 });
    const { html } = await run(page, { screen: true });
    expect(html).toContain('cctec-review-signups');
    expect(html).toMatch(/value="901"\s+checked/);
    expect(html).toMatch(/value="902"\s*>/);
  });

  test('saving the list ends the review and keeps the other settings', async ({ page }) => {
    const { html } = await run(page, { screen: true });
    await page.goto('/wp-admin/');
    await page.evaluate((h) => { document.body.innerHTML = h; }, html);
    await page.locator('[name="cctec_public_signups[]"][value="902"]').evaluate((c) => { c.checked = true; });
    await page.locator('#cctec_save_signups').evaluate((b) => b.form.requestSubmit(b));
    await page.waitForURL(/settings-updated|options/);
    const after = await run(page, {});
    expect(after).toMatchObject({ review: 0, chosen: ['901', '902'], published: ['Elder Retreat', 'Family Camp'] });
    expect((await run(page, { ids: [] })).published).toEqual([]);
    await page.goto('/wp-admin/options-general.php?page=cctec-settings');
    await expect(page.locator('[name="cctec_sync_source"][value="calendar_all"]')).toBeChecked();
  });

  test('syncing again never adds copies of undated or past events', async ({ page }) => {
    const all = ['901', '903', '904'];
    const once = ['Family Camp', 'Past Picnic', 'Set-Up Team'];
    for (let sync = 0; sync < 3; sync++) {
      expect((await run(page, { ids: all, loose: true })).published).toEqual(once);
    }
    // Gone from Planning Center: the ongoing team goes too, and the past event stays as a record.
    expect((await run(page, { ids: all })).published).toEqual(['Family Camp', 'Past Picnic']);
    // Not chosen: even a past event comes off.
    expect((await run(page, { ids: ['901'], loose: true })).published).toEqual(['Family Camp']);
  });

  test('an empty reply leaves five or more events alone, and says so', async ({ page }) => {
    const stock = (n) => Array(n).fill('Stock Event');
    expect((await run(page, { ids: ['901'] })).published).toEqual(['Family Camp']);
    // Family Camp and four more.
    expect((await run(page, { stock: 4, empty: true })).published).toEqual(['Family Camp', ...stock(4)]);
    const { html } = await run(page, { screen: true });
    expect(html).toContain('cctec-empty-reply');
    expect(html).toContain('the 5 upcoming events');
    // A normal reply: what's gone from Planning Center goes, and so does the notice.
    expect((await run(page, {})).published).toEqual(['Family Camp']);
    expect((await run(page, { screen: true })).html).not.toContain('cctec-empty-reply');
    // Four in all is few enough to believe.
    expect((await run(page, { stock: 3, empty: true })).published).toEqual([]);
    expect((await run(page, {})).published).toEqual(['Family Camp']);
  });

  test('switching Sync Source leaves one copy of an event', async ({ page }) => {
    // Same title and start as the signup's event: gone. On another day: a different event.
    expect(await run(page, { ids: ['901'], twins: true })).toMatchObject({ twins: ['other_day'], published: ['Family Camp'] });
    expect(await run(page, { twins: true, strategy: 'manual_wins' })).toMatchObject({ twins: ['edited', 'other_day'], published: ['Family Camp'] });
  });

  test('Manual wins keeps an edited signup, until staff ask for the original', async ({ page }) => {
    const mine = { strategy: 'manual_wins' };
    expect(await run(page, { ...mine, ids: ['901'], name: 'Family Camp 2' })).toMatchObject({ camp: 'Family Camp 2', held: false });
    expect(await run(page, { ...mine, name: 'Family Camp 3', edit: 'Our Camp' })).toMatchObject({ camp: 'Our Camp', held: true });
    // Planning Center doesn't send it: nothing changes, and it's still protected.
    expect(await run(page, { ...mine, ids: ['901'], stock: 4, empty: true, repull: true })).toMatchObject({ camp: 'Our Camp', repulled: false });
    expect(await run(page, { ...mine, name: 'Family Camp 4' })).toMatchObject({ camp: 'Our Camp', held: true });
    expect(await run(page, { ...mine, repull: true })).toMatchObject({ camp: 'Family Camp', repulled: true, held: false });
    // PCO wins, the default, still replaces edits.
    expect(await run(page, { name: 'Family Camp 5', edit: 'Our Camp' })).toMatchObject({ camp: 'Family Camp 5' });
    expect((await run(page, {})).published).toEqual(['Family Camp']);
  });
});

test.describe('Updates', () => {
  test('a new version is offered by the check WordPress runs in the background', async ({ request }) => {
    const check = async (latest) => (await request.get(`/?smoke_update_check=${latest}`)).json();
    expect(await check('99.0.0')).toEqual({ offered: '99.0.0', package: 'https://example.com/comms-church-pco-tec.zip', current: false });
    expect(await check('0.0.1')).toEqual({ offered: null, package: null, current: true });
  });
});

test.describe.serial('A copied or deleted site', () => {
  const ask = async (request, what) => (await request.get(`/?smoke_connection=${what}`)).json();
  test.afterAll(async ({ playwright, baseURL }) => {
    const request = await playwright.request.newContext({ baseURL });
    await ask(request, 'restore');
    await request.dispose();
  });

  test("a copy doesn't use, renew or cancel the original site's connection", async ({ request }) => {
    const r = await ask(request, 'copy');
    const works = { status: 'connected', token: 'new', calls: ['token'] };
    expect(r.here).toEqual(works);
    expect(r.www).toEqual(works); // same site, only https and www
    expect(r.copy).toEqual({ status: 'lost', token: null, calls: [] });
    expect(r.back).toEqual(works);
  });

  test('deleting the plugin cancels its access and leaves no keys behind', async ({ request }) => {
    expect(await ask(request, 'seed')).toBe('seeded');
    expect(await ask(request, 'uninstall')).toEqual({ loaded: false, calls: ['revoke'], left: [] });
    expect(await ask(request, 'restore')).toBe('restored');
    // Deleting it from a copy must not cut off the original.
    expect(await ask(request, 'seed')).toBe('seeded');
    expect(await ask(request, 'uninstall_copy')).toEqual({ loaded: false, calls: [], left: [] });
  });
});

test('an event card or button disappears when its event is hidden', async ({ request }) => {
  const hidden = [false, false];
  expect(await (await request.get('/?smoke_hidden=1')).json()).toEqual({
    publish: [true, true], draft: hidden, private: hidden, trash: hidden, password: hidden,
  });
});

test('each event gets its own photo, and a re-signed link is still the same photo', async ({ request }) => {
  expect(await (await request.get('/?smoke_photos=1')).json()).toEqual({
    own: true, shared: true, downloads: 2, resigned: false, changed: true,
  });
});

test("places are read as names or addresses, and staff's own venue stays", async ({ request }) => {
  expect(await (await request.get('/?smoke_places=1')).json()).toEqual({
    read: [
      ['Main Campus - Room 101', ''],
      ['Ås Hall', ''],
      ['Gym - East', '12-14 Main St, Cedar Falls, PA 17000'],
      ['Kirche', 'Hauptstrasse 5'],
      ['Grace Chapel', 'One Church Plaza, Cedar Falls'],
      ['Annex - Building B, Room 3', ''],
    ],
    kept: true,
    removed: true,
    tries: 1,
  });
});

test('a Registrations outage costs no register link, price or staff edit', async ({ request }) => {
  const edited = 'Workday, Bring Gloves';
  const [before, during, stillOut, back, changed] = await (await request.get('/?smoke_outage=1')).json();
  expect(before.slice(0, 2)).toEqual(['Church Workday', '777']);
  expect(during).toEqual(['Church Workday', '777', '5']);
  expect(stillOut).toEqual([edited, '777', '5']);
  expect(back.slice(0, 2)).toEqual([edited, '777']);
  expect(changed.slice(0, 2)).toEqual(['Church Workday', '777']);
});
