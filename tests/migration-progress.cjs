const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const card = (state, badge, progress) => `
    <section data-migration-status data-state="${state}">
        <p class="badge">${badge}</p>
        <section id="migration-progress" data-poll="${state === 'preflight_running'}">${progress}</section>
        <details><summary>Mailboxes and selected folders</summary></details>
    </section>`;

async function main() {
    const { window } = new JSDOM(card('preflight_running', 'Checking connections', 'Connecting…'), {
        url: 'https://migrator.example/operator/requests/example',
        pretendToBeVisual: true,
        runScripts: 'outside-only',
    });
    const { document } = window;
    const polls = [];
    let response;
    window.AbortSignal.timeout = () => new window.AbortController().signal;
    window.setTimeout = (callback) => polls.push(callback);
    window.fetch = async () => ({ ok: true, text: async () => response });
    window.eval(fs.readFileSync(path.resolve(__dirname, '../public/migration-progress.js'), 'utf8'));

    response = '<h1>Sign in</h1>';
    await polls.shift()();
    assert.equal(document.querySelector('#migration-progress').textContent, 'Connecting…');

    response = card('preflight_running', 'Checking folders', 'Analyzing Archive');
    await polls.shift()();
    assert.equal(document.querySelector('.badge').textContent, 'Checking folders');
    assert.equal(document.querySelector('#migration-progress').textContent, 'Analyzing Archive');

    document.querySelector('details').open = true;
    response = card('preflight_running', 'Checking folders', 'Analyzing Inbox');
    await polls.shift()();
    assert.equal(document.querySelector('details').open, true);
    assert.equal(document.querySelector('#migration-progress').textContent, 'Analyzing Inbox');

    response = card('preflight_ready', 'Review preflight', 'Ready for approval');
    await polls.shift()();
    assert.equal(document.querySelector('.badge').textContent, 'Review preflight');
    assert.equal(document.querySelector('#migration-progress').textContent, 'Ready for approval');
    assert.equal(document.querySelector('#migration-progress').dataset.poll, 'false');
    console.log('PASS: preflight progress survives card refresh, an open disclosure, and the transition to review');
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
