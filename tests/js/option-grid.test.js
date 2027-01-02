/**
 * The store's side of the size grid (assets/js/tack-option-grid.js): the cart, the quote
 * list, the nonce, the text and the theme's colours. The grid itself is tested in tack.
 *
 * Run: node tests/js/option-grid.test.js   (Node 18+, no dependencies; exit 1 on any failure)
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// A jQuery that answers from a script and records what was asked.
let answers = [];
let asked = [];
const events = [];
const chain = (outcome) => {
  const c = {
    done(fn) {
      if (outcome.ok) fn(outcome.body);
      return c;
    },
    fail(fn) {
      if (!outcome.ok) fn({ responseJSON: outcome.body });
      return c;
    },
  };
  return c;
};
global.document = { body: { dispatchEvent: (e) => events.push(e.type) } };
global.window = {
  CustomEvent: class {
    constructor(type) {
      this.type = type;
    }
  },
  TackOptionGrid: { cartUrl: '/cart/', checkUrl: '/check', addUrl: '/add' },
};
global.TackQuotes = { nonce: 'old', nonceUrl: '/nonce' };
global.jQuery = Object.assign(() => ({ trigger: (name) => events.push(name) }), {
  post(url, data) {
    asked.push([url, data]);
    return chain(answers.shift());
  },
  get(url) {
    asked.push([url]);
    return chain(answers.shift());
  },
});
const api = require(path.join(__dirname, '..', '..', 'assets', 'js', 'tack-option-grid.js'));

let failures = 0;
async function check(label, fn) {
  answers = [];
  asked = [];
  events.length = 0;
  try {
    await fn();
    console.log('  PASS  ' + label);
  } catch (e) {
    failures++;
    console.log('  FAIL  ' + label + '\n        ' + e.message);
  }
}
const ok = (data) => ({ ok: true, body: { success: true, data } });
const no = (data) => ({ ok: false, body: data && { success: false, data } });
const LINES = [{ id: '7001', quantity: 3 }, { id: '7002', quantity: 2 }];

(async () => {
  await check('an old nonce on a cached page is refreshed once, then the same is asked again', async () => {
    answers = [no({ code: 'tack_nonce_expired' }), ok({ nonce: 'new' }), ok({ cart: null })];
    await api.post('/check', { product: '7000' }, true);
    assert.deepEqual(asked, [
      ['/check', { nonce: 'old', product: '7000' }],
      ['/nonce'],
      ['/check', { nonce: 'new', product: '7000' }],
    ]);
  });
  await check('...once only', async () => {
    answers = [no({ code: 'tack_nonce_expired' }), ok({ nonce: 'x' }), no({ code: 'tack_nonce_expired' })];
    await assert.rejects(() => api.post('/check', {}, true).catch((e) => Promise.reject(new Error(e.code))), /tack_nonce_expired/);
    assert.equal(asked.length, 3);
  });
  await check('add: what went in, and the mini cart is told (classic and block)', async () => {
    answers = [ok({ added: ['7001'], refused: ['7002'], reasons: { 7002: 'Only 1 left' }, cart: { units: { 7001: 3 }, count: 3 } })];
    const got = await api.cartOf('7000', api.post).add(LINES);
    assert.deepEqual(got.added, ['7001']);
    assert.deepEqual(got.refused, ['7002']);
    assert.equal(got.unsure, false);
    assert.deepEqual(events, ['wc_fragment_refresh', 'wc-blocks_added_to_cart']);
    assert.deepEqual(asked[0], ['/add', { nonce: 'x', product: '7000', lines: JSON.stringify(LINES) }]);
  });
  await check('add: the store refused before trying: nothing is lost, nothing is unsure', async () => {
    answers = [no({ code: 'tack_grid_unavailable' })];
    const got = await api.cartOf('7000', api.post).add(LINES);
    assert.deepEqual([got.added, got.refused, got.unsure], [[], ['7001', '7002'], false]);
    assert.deepEqual(events, []);
  });
  await check('add: no answer at all: says it is not sure, never that it failed', async () => {
    answers = [no(null)];
    const got = await api.cartOf('7000', api.post).add(LINES);
    assert.deepEqual([got.added, got.refused, got.unsure], [[], [], true]);
  });
  await check('a cart that cannot be read is null, not empty', async () => {
    answers = [no(null)];
    assert.equal(await api.cartOf('7000', api.post).read(), null);
  });
  await check('text: names filled in, an unknown one left as it is', () => {
    const t = api.translator({ a: 'Add {count} to {place}', b: 'Zero {count}' });
    assert.equal(t('a', { count: 3 }), 'Add 3 to {place}');
    assert.equal(t('b', { count: 0 }), 'Zero 0');
    assert.equal(t('missing'), '');
  });
  await check('quote rows carry the variation, its SKU and the newest net price', () => {
    const cell = (id, net) => ({ id, net, name: 'Tee - ' + id, sku: 'TEE-' + id });
    assert.deepEqual(
      api.quoteRows('7000', [{ cell: cell('7001', 10), quantity: 3 }, { cell: cell('7002', 10), quantity: 2 }, { cell: cell('7003'), quantity: 1 }], { 7001: 8 }),
      [
        { productId: 7000, variationId: 7001, name: 'Tee - 7001', sku: 'TEE-7001', price: 8, quantity: 3 },
        { productId: 7000, variationId: 7002, name: 'Tee - 7002', sku: 'TEE-7002', price: 10, quantity: 2 },
        { productId: 7000, variationId: 7003, name: 'Tee - 7003', sku: 'TEE-7003', price: 0, quantity: 1 },
      ]
    );
  });
  await check('colours: the theme\'s when they can be read, black or white when not', () => {
    const white = [255, 255, 255, 1];
    const black = [0, 0, 0, 1];
    const good = api.palette({ page: white, text: [40, 40, 40, 1], fill: [0, 70, 160, 1], words: white });
    assert.deepEqual([good.text, good.accent, good.onAccent, good.dark], [[40, 40, 40, 1], [0, 70, 160, 1], white, false]);
    const pale = api.palette({ page: white, text: [200, 200, 200, 1], fill: [240, 240, 240, 1], words: black });
    assert.deepEqual([pale.text, pale.accent, pale.onAccent], [black, black, white]);
    const dark = api.palette({ page: [20, 20, 20, 1], text: null, fill: null, words: null });
    assert.deepEqual([dark.text, dark.accent, dark.dark], [white, white, true]);
    assert.deepEqual(api.colour('rgba(1, 2, 3, 0.5)'), [1, 2, 3, 0.5]);
  });

  await check('green, red and amber are used only where they can be read', () => {
    // WCAG 2 contrast, worked out here on its own.
    const light = (c) => {
      const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
      return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
    };
    const on = (gray) => {
      const p = api.palette({ page: [gray, gray, gray, 1], text: null, fill: null, words: null });
      return [p.good, p.bad, p.warn].map((c) => c.slice(0, 3));
    };
    for (let gray = 0; gray <= 255; gray++) {
      for (const c of on(gray)) {
        const pair = [light(c), light([gray, gray, gray])];
        const ratio = Math.max(...pair) / Math.min(...pair);
        assert.ok(ratio >= 4.5, `${c} on gray ${gray} is ${ratio.toFixed(2)}:1`);
      }
    }

    // On a white and on a black page they are the shared grid's own.
    const sheet = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'shared', 'option-grid.js'), 'utf8');
    ['good', 'bad', 'warn'].forEach((name, i) => {
      const own = [...sheet.matchAll(new RegExp(`var\\(--tq-${name},#(\\w{6})\\)`, 'g'))].map((m) =>
        m[1].match(/../g).map((hex) => parseInt(hex, 16))
      );
      assert.deepEqual(own, [on(255)[i], on(0)[i]], name);
    });
  });

  await check("the boxes' lines can be seen on a mid-gray page and are today's anywhere else", () => {
    document.querySelector = () => null;
    // WCAG 2 contrast, worked out here on its own.
    const light = (c) => {
      const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
      return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
    };
    const ratio = (a, b) => Math.max(light(a), light(b)) / Math.min(light(a), light(b));
    const rgb = (c) => `rgb(${c.join(', ')})`;
    // What the page's script puts on the grid for the boxes; `own` is a theme's.
    const line = (page, text, own = '') => {
      const set = {};
      window.getComputedStyle = () => ({ backgroundColor: rgb(page), color: rgb(text), getPropertyValue: () => own });
      api.dress({ parentElement: null, style: { setProperty: (name, value) => (set[name] = value) } });
      assert.ok(set['--tq-bg'], 'the page was read');
      return set['--tq-input-border'];
    };
    // The shared grid's own line on that page: gray at 40%.
    const sheet = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'shared', 'option-grid.js'), 'utf8');
    assert.ok(sheet.includes("'var(--tq-input-border,rgba(127,127,127,.4))'"), 'the line this test is about');
    const today = (page) => ratio(page.map((n) => Math.round(127 * 0.4 + n * 0.6)), page);
    const look = (page, text) => {
      const now = line(page, text);
      if (today(page) >= 1.3) assert.equal(now, undefined, `${page} keeps today's line`);
      else assert.ok(now && ratio(now.match(/\d+/g).map(Number), page) >= 3, `${now} on ${page}`);
    };
    for (let gray = 0; gray <= 255; gray++) for (const text of [0, 51, 255]) look([gray, gray, gray], [text, text, text]);
    for (let n = 0; n < 216; n++) look([n % 6, Math.floor(n / 6) % 6, Math.floor(n / 36)].map((c) => c * 51), [34, 34, 34]);

    // White, light and dark pages are not touched; mid-gray ones are.
    for (const gray of [0, 17, 34, 51, 68, 204, 221, 238, 245, 255])
      assert.equal(line([gray, gray, gray], [0, 0, 0]), undefined, `gray ${gray}`);
    for (const gray of [96, 112, 128, 136, 153, 170]) assert.ok(line([gray, gray, gray], [0, 0, 0]), `gray ${gray}`);
    // A theme's own line stays.
    assert.equal(line([128, 128, 128], [0, 0, 0], ' #123456'), undefined);
  });

  await check('the page gives the shared grid everything it calls', async () => {
    const js = (file) => fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', file), 'utf8');
    const called = [...new Set([...js('shared/option-grid.js').matchAll(/\bctx\.(\w+)\(/g)].map((m) => m[1]))];
    assert.ok(called.includes('canCart') && called.includes('themeButton'), 'the names were read');
    let given = null;
    let removed = false;
    const set = {};
    const host = {
      getAttribute: () => '7000',
      style: { setProperty: (name, value) => (set[name] = value) },
      parentElement: null,
      remove: () => (removed = true),
    };
    answers = [ok({ status: 'ok', grid: { name: 'Tee' }, text: {}, cart: true })];
    vm.runInNewContext(js('tack-option-grid.js'), {
      window: {
        TackOptionGrid: { gridUrl: '/grid' },
        TackQuoteList: { money: String, add() {}, open() {} },
        TackQuoteOptionGrid: { mount: (_, ctx) => (given = ctx) },
        getComputedStyle: () => ({ backgroundColor: 'rgb(136, 136, 136)', color: 'rgb(0, 0, 0)', getPropertyValue: () => '' }),
      },
      document: { querySelectorAll: () => [host], querySelector: () => null },
      TackQuotes: global.TackQuotes,
      jQuery: Object.assign((ready) => ready(), global.jQuery),
    });
    for (let i = 0; i < 20 && !given && !removed; i++) await new Promise((done) => setTimeout(done, 5));
    assert.ok(given, 'the grid was drawn');
    // `swatchOf` may be left out; the shared grid asks first.
    const missing = [...called, 'openQuote'].filter((name) => typeof given[name] !== 'function');
    assert.deepEqual(missing, ['swatchOf']);
    for (const name of ['--tq-good', '--tq-bad', '--tq-warn']) assert.equal(set[name], 'rgb(0, 0, 0)', name);
  });

  if (failures) {
    console.log('\n' + failures + ' failure(s)');
    process.exit(1);
  }
  console.log('\nAll checks passed');
})();
