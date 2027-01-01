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
 * In-browser Python runner for code cells of generated Books, using Pyodide (WebAssembly).
 *
 * Pyodide is loaded only when a student presses Run for the first time. Cells on one page share one interpreter,
 * like a notebook. The code comes from repositories and students, so it runs in a sandboxed frame with an origin of its
 * own: it cannot reach the page, the session or the site. The frame only sends back text and PNG data, which this
 * module checks and shows. Code that needs frameworks Pyodide cannot provide gets a pointer to Colab instead of a Run button.
 *
 * @module     local_oercourses/runner
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-disable max-len */

import {getStrings} from 'core/str';
import Notification from 'core/notification';
import Pending from 'core/pending';

const SELECTOR = '.local-oercourses-cell.local-oercourses-lang-python';
const UNSUPPORTED = /^\s*(?:import|from)\s+(torch|tensorflow|jax|flax|optax|transformers|diffusers|mxnet|keras|lightning|datasets)\b/m;
const SHELL = /^\s*(!|%(?!matplotlib|config))/m;
const MAGIC = /^\s*%(matplotlib|config)\b.*$/gm;

const BASE64 = /^[A-Za-z0-9+/]+={0,2}$/;
const MAXFIGURES = 50;

/**
 * Page of the sandboxed frame. It loads Pyodide on the first request and runs the requests one after the other.
 */
const FRAME = `<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><script>
(() => {
    let loading = null;
    let queue = Promise.resolve();
    const load = (baseUrl) => {
        loading = loading || new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = baseUrl + 'pyodide.js';
            script.onload = () => window.loadPyodide({indexURL: baseUrl}).then(resolve, reject);
            script.onerror = () => reject(new Error('pyodide.js'));
            document.head.appendChild(script);
        }).catch((error) => {
            loading = null;
            throw error;
        });
        return loading;
    };
    const run = async({id, code, baseUrl, figurecode}) => {
        const send = (message) => window.parent.postMessage({id, ...message}, '*');
        const lines = [];
        const answer = {type: 'result', failed: false, lines, result: null, figures: []};
        let pyodide;
        try {
            pyodide = await load(baseUrl);
        } catch (error) {
            send({type: 'loadfailed'});
            return;
        }
        send({type: 'loaded'});
        try {
            pyodide.setStdout({batched: (text) => lines.push(text)});
            pyodide.setStderr({batched: (text) => lines.push(text)});
            await pyodide.loadPackagesFromImports(code);
            if (/matplotlib/.test(code)) {
                await pyodide.runPythonAsync("import matplotlib; matplotlib.use('AGG')");
            }
            try {
                const result = await pyodide.runPythonAsync(code);
                if (result !== undefined && result !== null) {
                    answer.result = String(result);
                    if (result.destroy) {
                        result.destroy();
                    }
                }
            } catch (error) {
                answer.failed = true;
                lines.push(String(error.message || error));
            }
            const figures = await pyodide.runPythonAsync(figurecode);
            answer.figures = figures.toJs();
            figures.destroy();
        } catch (error) {
            answer.failed = true;
            lines.push(String(error.message || error));
        }
        send(answer);
    };
    window.addEventListener('message', (event) => {
        if (event.source === window.parent) {
            queue = queue.then(() => run(event.data));
        }
    });
})();
</script></body></html>`;

let framePromise = null;
let pythonLoaded = false;
let lastRequest = 0;

/** Functions that end the requests still waiting for the frame. */
const waiting = new Set();
let strings = null;

/**
 * Adds the sandboxed frame once. Without allow-same-origin it has an opaque origin.
 *
 * @returns {Promise<HTMLIFrameElement>}
 */
const getFrame = () => {
    framePromise = framePromise || new Promise((resolve) => {
        const frame = document.createElement('iframe');
        frame.setAttribute('sandbox', 'allow-scripts');
        frame.setAttribute('aria-hidden', 'true');
        frame.referrerPolicy = 'no-referrer';
        frame.tabIndex = -1;
        frame.hidden = true;
        frame.addEventListener('load', () => resolve(frame), {once: true});
        frame.srcdoc = FRAME;
        document.body.appendChild(frame);
    });
    return framePromise;
};

/**
 * Python run after each cell: collects Matplotlib figures as PNG data.
 */
const FIGURES = `
import sys
_oerc_figs = []
if 'matplotlib' in sys.modules:
    import io, base64
    import matplotlib.pyplot as _oerc_plt
    for _n in _oerc_plt.get_fignums():
        _b = io.BytesIO()
        _oerc_plt.figure(_n).savefig(_b, format='png', bbox_inches='tight')
        _oerc_figs.append(base64.b64encode(_b.getvalue()).decode())
    _oerc_plt.close('all')
_oerc_figs
`;

/**
 * Runs code in the frame.
 *
 * @param {string} code Python code
 * @param {string} baseUrl Pyodide folder
 * @param {Function} onLoaded Called when Python is ready and the code starts
 * @returns {Promise<object|null>} Message with the result, {stopped: true}, or null when Python could not be loaded
 */
const execute = (code, baseUrl, onLoaded) => new Promise((resolve) => {
    // From the first moment on, so that Stop also ends a request whose frame is not there yet.
    let end = resolve;
    const finish = (data) => {
        waiting.delete(finish);
        end(data);
    };
    waiting.add(finish);
    getFrame().then((frame) => {
        if (!waiting.has(finish)) {
            return;
        }
        const id = ++lastRequest;
        const listener = (event) => {
            // The origin of the frame is opaque ("null"), so the sender is checked by its window.
            if (event.source !== frame.contentWindow || !event.data || event.data.id !== id) {
                return;
            }
            if (event.data.type === 'loaded') {
                onLoaded();
                return;
            }
            finish(event.data.type === 'result' ? event.data : null);
        };
        end = (data) => {
            window.removeEventListener('message', listener);
            resolve(data);
        };
        window.addEventListener('message', listener);
        // An opaque origin cannot be named as the target. The message holds nothing but the code to run.
        frame.contentWindow.postMessage({id, code, baseUrl, figurecode: FIGURES}, '*');
        return;
    }).catch(() => finish(null));
});

/**
 * Removes the frame, which is the only way to end an endless loop or a load that never answers.
 *
 * All cells share it, so the cells that wait for their turn end too. The next run starts with a new frame.
 */
const stop = () => {
    framePromise?.then((frame) => frame.remove()).catch(() => null);
    framePromise = null;
    pythonLoaded = false;
    [...waiting].forEach((finish) => finish({stopped: true}));
};

/**
 * Adds a block of plain text to the output of a cell.
 *
 * @param {HTMLElement} output Output element
 * @param {string} text Text
 * @param {boolean} failed Whether it reports an error
 */
const addText = (output, text, failed) => {
    const pre = document.createElement('pre');
    pre.className = failed ? 'local-oercourses-stderr' : 'local-oercourses-stdout';
    pre.textContent = text;
    output.appendChild(pre);
};

/**
 * Shows a result. The frame is not trusted: everything is shown as text or as a PNG image.
 *
 * @param {HTMLElement} output Output element
 * @param {object} data Message from the frame
 */
const showResult = (output, data) => {
    const lines = Array.isArray(data.lines) ? data.lines : [];
    if (lines.length) {
        addText(output, lines.map(String).join('\n'), !!data.failed);
    }
    if (!data.failed && typeof data.result === 'string') {
        addText(output, data.result, false);
    }
    const figures = Array.isArray(data.figures) ? data.figures : [];
    figures.slice(0, MAXFIGURES).filter((figure) => typeof figure === 'string' && BASE64.test(figure)).forEach((figure) => {
        const img = document.createElement('img');
        img.src = 'data:image/png;base64,' + figure;
        img.alt = strings.figure;
        img.className = 'img-fluid';
        output.appendChild(img);
    });
};

/**
 * Runs the code of a cell and shows the result.
 *
 * @param {HTMLElement} cell Cell
 * @param {string} baseUrl Pyodide folder
 */
const run = async(cell, baseUrl) => {
    const pending = new Pending('local_oercourses/runner:run');
    const button = cell.querySelector('[data-action="run"]');
    const stopButton = cell.querySelector('[data-action="stop"]');
    const output = cell.querySelector('.local-oercourses-liveoutput');
    const status = cell.querySelector('.local-oercourses-status');
    const source = cell.querySelector('textarea') ? cell.querySelector('textarea').value
        : cell.querySelector('pre.local-oercourses-code').textContent;
    // IPython plotting magics are not Python; figures are collected after each run anyway.
    const code = source.replace(MAGIC, '');
    button.disabled = true;
    stopButton.hidden = false;
    output.replaceChildren();
    status.textContent = pythonLoaded ? strings.running : strings.loading;
    try {
        const data = await execute(code, baseUrl, () => {
            pythonLoaded = true;
            status.textContent = strings.running;
        });
        if (!data) {
            throw new Error(strings.loadfailed);
        }
        if (data.stopped) {
            status.textContent = strings.stopped;
            return;
        }
        showResult(output, data);
        status.textContent = data.failed ? strings.failed : strings.done;
    } catch (error) {
        status.textContent = strings.failed;
        Notification.exception(error);
    } finally {
        button.disabled = false;
        if (document.activeElement === stopButton) {
            button.focus();
        }
        stopButton.hidden = true;
        pending.resolve();
    }
};

/**
 * Turns the code of a cell into an editable text area, or back.
 *
 * @param {HTMLElement} cell Cell
 */
const toggleEdit = (cell) => {
    const pre = cell.querySelector('pre.local-oercourses-code');
    const existing = cell.querySelector('textarea');
    const button = cell.querySelector('[data-action="edit"]');
    if (existing) {
        existing.remove();
        pre.hidden = false;
        button.textContent = strings.edit;
        button.setAttribute('aria-pressed', 'false');
        return;
    }
    const textarea = document.createElement('textarea');
    textarea.className = 'form-control font-monospace local-oercourses-editor';
    textarea.value = pre.textContent;
    textarea.rows = Math.min(30, pre.textContent.split('\n').length + 1);
    textarea.spellcheck = false;
    textarea.setAttribute('aria-label', strings.editlabel);
    pre.hidden = true;
    pre.after(textarea);
    textarea.focus();
    button.textContent = strings.reset;
    button.setAttribute('aria-pressed', 'true');
};

/**
 * Adds the toolbar to a cell.
 *
 * @param {HTMLElement} cell Cell
 * @param {string} baseUrl Pyodide folder
 * @param {string} colabUrl Colab link of the notebook, if any
 */
const enhance = (cell, baseUrl, colabUrl) => {
    const code = cell.querySelector('pre.local-oercourses-code')?.textContent ?? '';
    const bar = document.createElement('div');
    bar.className = 'local-oercourses-toolbar d-flex flex-wrap align-items-center gap-2 my-2';
    if (UNSUPPORTED.test(code) || SHELL.test(code)) {
        const note = document.createElement('span');
        note.className = 'small text-body-secondary';
        note.textContent = strings.unsupported;
        bar.appendChild(note);
        if (colabUrl) {
            const link = document.createElement('a');
            link.href = colabUrl;
            link.className = 'small';
            link.textContent = strings.colab;
            bar.appendChild(link);
        }
        cell.prepend(bar);
        return;
    }
    const runButton = document.createElement('button');
    runButton.type = 'button';
    runButton.className = 'btn btn-sm btn-primary';
    runButton.dataset.action = 'run';
    runButton.textContent = strings.run;
    const stopButton = document.createElement('button');
    stopButton.type = 'button';
    stopButton.className = 'btn btn-sm btn-outline-danger';
    stopButton.dataset.action = 'stop';
    stopButton.textContent = strings.stop;
    stopButton.hidden = true;
    const editButton = document.createElement('button');
    editButton.type = 'button';
    editButton.className = 'btn btn-sm btn-secondary';
    editButton.dataset.action = 'edit';
    editButton.setAttribute('aria-pressed', 'false');
    editButton.textContent = strings.edit;
    const status = document.createElement('span');
    status.className = 'small text-body-secondary local-oercourses-status';
    status.setAttribute('role', 'status');
    bar.append(runButton, stopButton, editButton, status);
    cell.prepend(bar);
    const output = document.createElement('div');
    output.className = 'local-oercourses-liveoutput';
    output.setAttribute('aria-live', 'polite');
    cell.appendChild(output);
    runButton.addEventListener('click', () => run(cell, baseUrl));
    stopButton.addEventListener('click', stop);
    editButton.addEventListener('click', () => toggleEdit(cell));
};

/**
 * Starts the runner on the current page.
 *
 * @param {string} baseUrl Pyodide folder URL, ending with a slash
 */
export const init = async(baseUrl) => {
    const cells = document.querySelectorAll(SELECTOR);
    if (!cells.length) {
        return;
    }
    const keys = ['runnerrun', 'runneredit', 'runnerreset', 'runnerloading', 'runnerrunning', 'runnerdone', 'runnerfailed',
        'runnerloadfailed', 'runnerunsupported', 'openincolab', 'runnereditlabel', 'imageoutput',
        'runnerstop', 'runnerstopped'];
    const values = await getStrings(keys.map((key) => ({key, component: 'local_oercourses'})));
    const names = ['run', 'edit', 'reset', 'loading', 'running', 'done', 'failed', 'loadfailed', 'unsupported', 'colab',
        'editlabel', 'figure', 'stop', 'stopped'];
    strings = Object.fromEntries(names.map((name, i) => [name, values[i]]));
    const colab = document.querySelector('.local-oercourses-notebooklinks a[href^="https://colab.research.google.com/"]');
    cells.forEach((cell) => enhance(cell, baseUrl, colab ? colab.href : ''));
};
