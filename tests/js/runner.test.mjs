// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Python cells of a Book: results, failures, Stop, and what the page takes from the frame.
 *
 * @module     local_oercourses/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {load, modules, page, seen, send, settle} from './kit/moodle.mjs';

const BASE = 'https://python.test/';
const COLAB = '<p class="local-oercourses-notebooklinks"><a href="https://colab.research.google.com/github/a/b">Colab</a></p>';

for (const name of modules()) {
    test(`${name} loads and exports something`, async() => {
        page();
        assert.ok(Object.keys(await load(name)).length);
    });
}

/**
 * A page with one cell for each code.
 *
 * @param {String[]} codes
 * @param {String} [extra] Further HTML
 * @returns {Promise<Object>}
 */
const book = async(codes, extra = '') => {
    page(extra + codes.map(() => '<div class="local-oercourses-cell local-oercourses-lang-python">'
        + '<pre class="local-oercourses-code"></pre></div>').join(''));
    const cells = [...document.querySelectorAll('.local-oercourses-cell')];
    cells.forEach((cell, place) => {
        cell.querySelector('pre').textContent = codes[place];
    });
    const {init} = await load('runner');
    await init(BASE);
    return cells.map((cell) => ({
        cell,
        button: (name) => cell.querySelector(`[data-action="${name}"]`),
        press: (name) => cell.querySelector(`[data-action="${name}"]`).click(),
        status: () => cell.querySelector('.local-oercourses-status').textContent,
        output: () => cell.querySelector('.local-oercourses-liveoutput'),
    }));
};

/**
 * The newest frame, with the requests it got. It never answers by itself.
 *
 * @returns {Promise<Object>}
 */
const frame = async() => {
    const element = [...document.querySelectorAll('iframe')].at(-1);
    const requests = [];
    element.contentWindow = {postMessage: (data) => requests.push(data)};
    send(element, 'load');
    await settle();
    const answer = async(data, source = element.contentWindow) => {
        window.dispatchEvent(new Event('message', {data, source, origin: 'null'}));
        await settle();
    };
    return {element, requests, answer};
};

const result = (id, more = {}) => ({id, type: 'result', failed: false, lines: [], result: null, figures: [], ...more});

test('Run shows the output, the value and the pictures, and Stop is there only meanwhile', async() => {
    const [one] = await book(['%matplotlib inline\nprint(1)']);
    assert.equal(one.button('stop').hidden, true);
    one.press('run');
    const python = await frame();
    assert.equal(python.requests[0].code.trim(), 'print(1)');
    assert.equal(python.requests[0].baseUrl, BASE);
    assert.deepEqual([one.button('run').disabled, one.button('stop').hidden], [true, false]);
    await python.answer({id: 1, type: 'loaded'});
    assert.equal(one.status(), 'Running...');
    await python.answer(result(1, {lines: ['p<0.05', '<img src=x onerror=alert(1)>'], result: 'True', figures: ['iVBORw0=']}));
    assert.deepEqual([...one.output().querySelectorAll('pre')].map((pre) => pre.textContent),
        ['p<0.05\n<img src=x onerror=alert(1)>', 'True']);
    assert.equal(one.output().querySelectorAll('img').length, 1);
    assert.equal(one.output().querySelector('img').getAttribute('src'), 'data:image/png;base64,iVBORw0=');
    assert.equal(one.status(), 'Done');
    assert.deepEqual([one.button('run').disabled, one.button('stop').hidden, seen.pending.length], [false, true, 0]);
});

test('The frame is closed off from the page', async() => {
    const [one] = await book(['print(1)']);
    one.press('run');
    const {element} = await frame();
    assert.equal(element.getAttribute('sandbox'), 'allow-scripts');
});

test('Messages of others and damaged ones change nothing', async() => {
    const [one] = await book(['print(1)']);
    one.press('run');
    const python = await frame();
    await python.answer(result(1, {result: 'Fake'}), window);
    await python.answer(result(99, {result: 'Fake'}));
    await python.answer(null);
    assert.equal(one.output().textContent, '');
    assert.equal(one.button('run').disabled, true);
    await python.answer(result(1, {lines: 'no list', result: {a: 1}, figures: ['x" onerror="alert(1)', 5, 'iVBO"', null]}));
    assert.equal(one.output().children.length, 0);
    assert.equal(one.button('run').disabled, false);
});

test('An error of Python is shown as such, and other pictures than text are left out', async() => {
    const [one] = await book(['1/0']);
    one.press('run');
    const python = await frame();
    await python.answer(result(1, {failed: true, lines: ['ZeroDivisionError'], result: 'old'}));
    assert.equal(one.output().querySelector('.local-oercourses-stderr').textContent, 'ZeroDivisionError');
    assert.equal(one.output().children.length, 1);
    assert.equal(one.status(), 'Failed');
});

test('Python that cannot be loaded gives a message, and the next try works', async() => {
    const [one] = await book(['print(1)']);
    one.press('run');
    const python = await frame();
    await python.answer({id: 1, type: 'loadfailed'});
    assert.match(seen.exceptions[0].message, /could not be loaded/);
    assert.deepEqual([one.status(), one.button('run').disabled], ['Failed', false]);
    one.press('run');
    await settle();
    await python.answer(result(2, {result: '1'}));
    assert.equal(one.output().textContent, '1');
    assert.equal(one.status(), 'Done');
});

test('Stop ends an endless loop and all cells that wait behind it, and a new frame starts', async() => {
    const [one, two] = await book(['while True: pass', 'print(2)']);
    one.press('run');
    const python = await frame();
    await python.answer({id: 1, type: 'loaded'});
    two.press('run');
    await settle();
    two.press('stop');
    await settle();
    assert.equal(python.element.isConnected, false);
    for (const each of [one, two]) {
        assert.match(each.status(), /^Stopped/);
        assert.deepEqual([each.button('run').disabled, each.button('stop').hidden], [false, true]);
    }
    assert.deepEqual([seen.pending.length, seen.exceptions.length], [0, 0]);

    two.press('run');
    // Python has to be loaded again in the new frame.
    assert.match(two.status(), /^Loading Python/);
    const next = await frame();
    assert.notEqual(next.element, python.element);
    await python.answer(result(1, {result: 'late'}));
    await next.answer(result(next.requests[0].id, {result: '2'}));
    assert.deepEqual([one.output().textContent, two.output().textContent], ['', '2']);
});

test('Stop works before the frame is there, and the frame does not start the code afterwards', async() => {
    const [one] = await book(['print(1)']);
    one.press('run');
    const element = document.querySelector('iframe');
    const requests = [];
    element.contentWindow = {postMessage: (data) => requests.push(data)};
    one.press('stop');
    await settle();
    assert.match(one.status(), /^Stopped/);
    send(element, 'load');
    await settle();
    assert.deepEqual([requests.length, element.isConnected], [0, false]);
});

test('Two quick clicks run a cell once', async() => {
    const [one] = await book(['print(1)']);
    one.press('run');
    one.press('run');
    const python = await frame();
    assert.equal(python.requests.length, 1);
});

test('Edited code is what runs, and Reset brings the original back', async() => {
    const code = 'if a<b & c>d: print("<b>")';
    const [one] = await book([code]);
    one.press('edit');
    const field = one.cell.querySelector('textarea');
    assert.equal(field.value, code);
    assert.equal(one.cell.querySelector('pre').hidden, true);
    field.value = 'print(2)';
    one.press('run');
    const python = await frame();
    assert.equal(python.requests[0].code, 'print(2)');
    one.press('edit');
    assert.equal(one.cell.querySelector('textarea'), null);
    assert.equal(one.cell.querySelector('pre').hidden, false);
    assert.equal(one.button('edit').getAttribute('aria-pressed'), 'false');
});

test('Code that a browser cannot run gets a note and the link to Colab in place of the buttons', async() => {
    const cells = await book(['import torch', '!pip install x', 'x = 1\nfrom tensorflow import keras', '# import torch\nprint(1)'], COLAB);
    assert.deepEqual(cells.map(({cell}) => cell.querySelectorAll('button').length), [0, 0, 0, 3]);
    assert.deepEqual(cells.map(({cell}) => cell.querySelectorAll('a').length), [1, 1, 1, 0]);
    assert.match(cells[0].cell.textContent, /libraries that do not run in the browser/);
});

test('A page without Python stays as it is', async() => {
    page('<div class="local-oercourses-cell local-oercourses-lang-r"><pre class="local-oercourses-code">x</pre></div>');
    const before = document.body.innerHTML;
    await (await load('runner')).init(BASE);
    assert.equal(document.body.innerHTML, before);
});
