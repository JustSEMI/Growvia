import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { browser } from './browser.mjs';

let page;
before(async () => { page = await browser(); });
after(async () => { await page?.dispose(); });

const buildPageHtml = (value, badgeText) => `
  <script>
    window.__capturedIntervals = [];
    window.__origSetInterval = window.setInterval;
    window.setInterval = (fn, ms, ...args) => {
      if (typeof ms === 'number' && ms >= 5000) {
        window.__capturedIntervals.push({ fn, ms });
      }
      return window.__origSetInterval(fn, ms, ...args);
    };
    window.__pollCount = 0;
    window.__nextResponseHtml = '';
    window.fetch = async () => {
      window.__pollCount += 1;
      return new Response(window.__nextResponseHtml, {
        status: 200,
        headers: { 'Content-Type': 'text/html; charset=utf-8' },
      });
    };
  </script>
  <header>
    <div class="header-actions" data-live-sync="header-actions">
      <span class="badge">${badgeText}</span>
    </div>
  </header>
  <turbo-frame id="dashboard-live" refresh="morph" data-turbo-refresh-interval="15000">
    <p id="live-reading">${value}</p>
    <input id="control-input" type="text" value="">
  </turbo-frame>
  <section class="status-panel" data-live-sync="status-panel">
    <span id="row-count">10</span>
  </section>
`;

const settle = () => page.evaluate('new Promise(resolve => setTimeout(resolve, 60))');

test('live refresh polls every 15s and morphs frame and synced regions', async () => {
    await page.load(buildPageHtml('26.4 °C', 'Terakhir 08:50'), ['app.js']);
    await page.evaluate(`
      window.__nextResponseHtml = ${JSON.stringify(
        '<!doctype html><html><body>'
        + '<div class="header-actions" data-live-sync="header-actions"><span class="badge">Live</span></div>'
        + '<turbo-frame id="dashboard-live" refresh="morph" data-turbo-refresh-interval="15000"><p id="live-reading">28.9 °C</p><input id="control-input" type="text" value=""></turbo-frame>'
        + '<section class="status-panel" data-live-sync="status-panel"><span id="row-count">12</span></section>'
        + '</body></html>'
      )};
    `);

    const count = await page.evaluate('window.__capturedIntervals.length');
    assert.equal(count, 1);
    assert.equal(await page.evaluate('window.__capturedIntervals[0].ms'), 15000);

    await page.evaluate('window.__capturedIntervals[0].fn()');
    await settle();

    assert.equal(await page.evaluate('window.__pollCount'), 1);
    assert.equal(await page.evaluate('document.getElementById("live-reading").textContent'), '28.9 °C');
    assert.equal(await page.evaluate('document.querySelector(".header-actions .badge").textContent'), 'Live');
    assert.equal(await page.evaluate('document.getElementById("row-count").textContent'), '12');
    assert.deepEqual(page.errors, []);
});

test('live refresh skips polling while user is typing in an input inside the frame', async () => {
    await page.load(buildPageHtml('26.4 °C', 'Live'), ['app.js']);
    await page.evaluate('document.getElementById("control-input").focus()');
    await page.evaluate('window.__capturedIntervals[0].fn()');
    await settle();
    assert.equal(await page.evaluate('window.__pollCount'), 0);
    assert.deepEqual(page.errors, []);
});
