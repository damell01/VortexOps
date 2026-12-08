require.cache[require.resolve('canvas')] = { exports: {} };
const { JSDOM } = require('jsdom');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const table = (id, headers) => `<table id="${id}" class="fi-ta-table"><thead><tr>${headers.map(h => `<th style="display:none">${h}</th>`).join('')}</tr></thead><tbody><tr>${headers.map(h => `<td>${h} value</td>`).join('')}</tr></tbody></table>`;
const dom = new JSDOM(`<main class="fi-main"><div data-vx-readable-log>${table('audit', ['#', 'Log', 'Description', 'Model', 'ID', 'Changed', 'By', 'When'])}</div>${table('report', ['Name', 'Status', 'Amount', 'Balance', 'Rate', 'Date'])}${table('short', ['Name', 'Stock', 'Price'])}<div class="fi-ta-content-ctn">${table('adaptive', ['Name', 'Status', 'Amount'])}</div></main>`, { runScripts: 'outside-only', pretendToBeVisual: true });
const w = dom.window;
// JSDOM does not implement matchMedia; model the phone width query and
// dispatch its real EventTarget change event when the fixture width changes.
const phone = new w.EventTarget();
phone.media = '(max-width: 767px)';
phone.matches = false;
w.matchMedia = (query) => {
    assert.equal(query, phone.media);
    return phone;
};
w.eval(fs.readFileSync('resources/js/responsive-data-tables.js', 'utf8'));
w.decorateTables();
const audit = w.document.querySelector('#audit');
assert(audit.classList.contains('vx-mobile-readable'));
assert.equal(audit.querySelector('.vx-mobile-title').dataset.vxLabel, 'description');
assert.equal(audit.querySelector('[data-vx-label="id"]').classList.contains('vx-mobile-omit'), false, 'Audit record IDs remain visible');
assert.equal(audit.querySelector('[data-vx-label="changed"]').textContent, 'Changed value');
assert(w.document.querySelector('#report').classList.contains('vx-mobile-readable'), 'Dense reports also use a readable phone layout');
assert.equal(w.document.querySelector('#short').classList.contains('vx-mobile-readable'), false, 'Compact tables retain their existing layout');
const adaptive = w.document.querySelector('#adaptive');
assert.equal(adaptive.classList.contains('vx-mlist'), false, 'Desktop tables stay tables');
phone.matches = true;
phone.dispatchEvent(new w.Event('change'));
assert(adaptive.classList.contains('vx-mlist'), 'A phone-width change enables the mobile list');
phone.matches = false;
phone.dispatchEvent(new w.Event('change'));
assert.equal(adaptive.classList.contains('vx-mlist'), false, 'Returning to desktop removes the mobile list');
w.close();
console.log('Readable mobile table labels, audit identifiers and dense report checks passed');
