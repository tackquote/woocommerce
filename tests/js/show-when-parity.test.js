/**
 * `showWhen` in the page script (assets/js/tack-storefront-forms.js) decides exactly as
 * the TackQuote server: every case in tests/fixtures/show-when-parity.json was computed by
 * TackQuote's own apps/api/src/common/forms/form-conditions.ts (`visibilityFor()`), see
 * tests/fixtures/generate-show-when-parity.mjs. Then the wiring: the rows the PHP renders
 * are hidden and un-required as the answers change.
 *
 * Run: node tests/js/show-when-parity.test.js   (Node 18+, no dependencies; exit 1 on any failure)
 *
 * MUTATIONS (each turned this red, then was restored; recorded in the 1.20.0 PR):
 *   J1 `contains` without toLowerCase()          -> "every fixture case" red
 *   J2 `not_equals` false for an empty answer    -> "every fixture case" red
 *   J3 `match: 'any'` read as all                -> "every fixture case" red
 *   J4 the "only a field ABOVE" check removed    -> "every fixture case" red
 *   J5 apply() ignores data-tack-show-when       -> "the page hides" red
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'tack-storefront-forms.js'), 'utf8');
const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'show-when-parity.json'), 'utf8'));

let failures = 0;
function check(label, fn) {
  try {
    fn();
    console.log('  PASS  ' + label);
  } catch (e) {
    failures++;
    console.log('  FAIL  ' + label + '\n        ' + e.message);
  }
}

// A small DOM: enough for the selectors the script uses on a form.
function El(tag, attrs, children) {
  this.tag = tag;
  this.attrs = Object.assign({}, attrs || {});
  this.children = children || [];
  this.hidden = 'hidden' in this.attrs;
  this.required = 'required' in this.attrs;
  this.checked = 'checked' in this.attrs;
  this.value = this.attrs.value || '';
  this.listeners = {};
  const self = this;
  this.classList = {
    contains: (c) => (self.attrs.class || '').split(' ').indexOf(c) >= 0,
  };
}
El.prototype.getAttribute = function (k) {
  return k in this.attrs ? this.attrs[k] : null;
};
El.prototype.setAttribute = function (k, v) {
  this.attrs[k] = String(v);
};
El.prototype.removeAttribute = function (k) {
  delete this.attrs[k];
};
El.prototype.hasAttribute = function (k) {
  return k in this.attrs;
};
El.prototype.addEventListener = function (type, fn) {
  this.listeners[type] = fn;
};
El.prototype.descendants = function () {
  const out = [];
  for (const c of this.children) out.push(c, ...c.descendants());
  return out;
};
El.prototype.querySelectorAll = function (sel) {
  const all = this.descendants();
  if (sel === '[data-tack-field]') return all.filter((e) => e.hasAttribute('data-tack-field'));
  if (sel === 'input[type="checkbox"]') return all.filter((e) => e.tag === 'input' && e.attrs.type === 'checkbox');
  if (sel === 'input, select, textarea') return all.filter((e) => ['input', 'select', 'textarea'].includes(e.tag));
  if (sel === 'input[data-tack-seller-today]') return all.filter((e) => e.hasAttribute('data-tack-seller-today'));
  throw new Error('selector not in the stand-in: ' + sel);
};
El.prototype.querySelector = function (sel) {
  return this.querySelectorAll(sel)[0] || null;
};

function load(forms) {
  const window = {};
  const document = {
    readyState: 'complete',
    documentElement: { lang: 'en-US' },
    querySelectorAll: (sel) => (sel === 'form[data-tack-form]' ? forms : []),
    getElementById: () => null,
    addEventListener() {},
  };
  vm.runInNewContext(source, { window, document, Intl, Date });
  return window.TackQuoteForms;
}

const api = load([]);

check('the fixture comes from TackQuote form-conditions.ts and is not trivially small', () => {
  assert.equal(fixture.source, 'apps/api/src/common/forms/form-conditions.ts');
  assert.match(fixture.commit, /^[0-9a-f]{40}$/);
  assert.ok(fixture.cases.length > 400, `${fixture.cases.length} cases`);
});

check('every fixture case: the script shows exactly the fields the TackQuote server shows', () => {
  let compared = 0;
  const wrong = [];
  for (const c of fixture.cases) {
    const fields = c.fields.map((f) => ({
      key: f.key,
      type: f.type,
      showWhen: f.showWhen,
      showIf: f.showIf ? { field: f.showIf.field, equals: String(f.showIf.equals) } : null,
    }));
    const shown = api.visibility(
      fields,
      (f) => c.values[f.key],
      (f) => (c.values[f.key] === undefined ? null : String(c.values[f.key]).trim()),
    );
    for (const f of fields) {
      compared++;
      if (shown(f) !== c.expect[f.key]) wrong.push(`${c.name} :: ${f.key} expected ${c.expect[f.key]}`);
    }
  }
  assert.deepEqual(wrong.slice(0, 5), []);
  assert.ok(compared > 2000, `${compared} comparisons`);
});

check('a rule the page says is hidden or below is false (lookup null)', () => {
  assert.equal(api.showWhen({ match: 'all', rules: [{ field: 't', op: 'empty' }] }, () => null), false);
});

// The wiring, on rows shaped like render_field()'s output.
function row(key, type, attrs, controls) {
  return new El('p', Object.assign({ 'data-tack-field': key, 'data-tack-field-type': type }, attrs), controls);
}
function page() {
  const trade = new El('input', { type: 'checkbox', value: '1' });
  const qty = new El('input', { type: 'number', value: '' });
  const licence = new El('input', { type: 'text', required: '' });
  const notes = new El('textarea', {});
  const legacy = new El('input', { type: 'text', required: '' });
  const form = new El('form', { 'data-tack-form': 'wholesale' }, [
    row('trade', 'checkbox', { class: 'tackquote-field tackquote-field-checkbox' }, [trade]),
    row('qty', 'number', {}, [qty]),
    row('licence', 'text', {
      'data-tack-show-when': JSON.stringify({
        match: 'all',
        rules: [
          { field: 'trade', op: 'equals', value: true },
          { match: 'any', rules: [{ field: 'qty', op: 'gt', value: 50 }, { field: 'qty', op: 'empty' }] },
        ],
      }),
    }, [licence]),
    row('notes', 'textarea', { 'data-tack-show-when': JSON.stringify({ match: 'any', rules: [{ field: 'licence', op: 'not_empty' }] }) }, [notes]),
    row('legacy', 'text', { 'data-tack-show-if-field': 'trade', 'data-tack-show-if-equals': 'true' }, [legacy]),
  ]);
  return { form, trade, qty, licence, notes, legacy, rows: form.children };
}

check('the page hides a showWhen row, and takes its required off while hidden', () => {
  const p = page();
  load([p.form]);
  assert.equal(p.rows[2].hidden, true);
  assert.equal(p.licence.required, false);
  assert.equal(p.licence.getAttribute('data-tack-was-required'), '1');
  assert.equal(p.rows[3].hidden, true, 'a rule on a hidden row is false');
  assert.equal(p.rows[4].hidden, true, 'showIf rows work as before');
});

check('...and shows it again, required, when the answers satisfy the rules', () => {
  const p = page();
  load([p.form]);
  p.trade.checked = true;
  p.form.listeners.change();
  assert.equal(p.rows[2].hidden, false, 'ticked and quantity empty');
  assert.equal(p.licence.required, true);
  assert.equal(p.rows[4].hidden, false);
  p.qty.value = '20';
  p.form.listeners.input();
  assert.equal(p.rows[2].hidden, true, 'quantity 20 is neither empty nor over 50');
  p.qty.value = ' 51 ';
  p.form.listeners.input();
  assert.equal(p.rows[2].hidden, false);
  assert.equal(p.rows[3].hidden, true, 'licence still empty');
  p.licence.value = 'L-1';
  p.form.listeners.input();
  assert.equal(p.rows[3].hidden, false);
});

check('a row without a condition is never touched', () => {
  const p = page();
  load([p.form]);
  assert.equal(p.rows[0].hidden, false);
  assert.equal(p.rows[1].hidden, false);
});

check('unreadable rules hide the row (a set condition that is not a group)', () => {
  const input = new El('input', { type: 'text', required: '' });
  const form = new El('form', { 'data-tack-form': 'x' }, [row('a', 'text', { 'data-tack-show-when': '{not json' }, [input])]);
  load([form]);
  assert.equal(form.children[0].hidden, true);
  assert.equal(input.required, false);
});

console.log(failures ? `\n${failures} failure(s)` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
