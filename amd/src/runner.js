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
 * like a notebook. Code that needs frameworks Pyodide cannot provide gets a pointer to Colab instead of a Run button.
 *
 * @module     local_oercourses/runner
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';
import Notification from 'core/notification';
import Pending from 'core/pending';

const SELECTOR = '.local-oercourses-cell.local-oercourses-lang-python';
const UNSUPPORTED = /^\s*(?:import|from)\s+(torch|tensorflow|jax|flax|optax|transformers|diffusers|mxnet|keras|lightning|datasets)\b/m;
const SHELL = /^\s*(!|%(?!matplotlib|config))/m;
const MAGIC = /^\s*%(matplotlib|config)\b.*$/gm;

let pyodidePromise = null;
let strings = null;

/**
 * Loads Pyodide once.
 *
 * @param {string} baseUrl Folder that holds pyodide.js and the packages
 * @returns {Promise<object>}
 */
const loadPyodideOnce = (baseUrl) => {
    if (pyodidePromise) {
        return pyodidePromise;
    }
    pyodidePromise = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = baseUrl + 'pyodide.js';
        script.onload = () => {
            // The global comes from the script just loaded.
            window.loadPyodide({indexURL: baseUrl}).then(resolve).catch(reject);
        };
        script.onerror = () => reject(new Error(strings.loadfailed));
        document.head.appendChild(script);
    }).catch((error) => {
        pyodidePromise = null;
        throw error;
    });
    return pyodidePromise;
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
 * Runs the code of a cell and shows the result.
 *
 * @param {HTMLElement} cell Cell
 * @param {string} baseUrl Pyodide folder
 */
const run = async(cell, baseUrl) => {
    const pending = new Pending('local_oercourses/runner:run');
    const button = cell.querySelector('[data-action="run"]');
    const output = cell.querySelector('.local-oercourses-liveoutput');
    const status = cell.querySelector('.local-oercourses-status');
    const source = cell.querySelector('textarea') ? cell.querySelector('textarea').value
        : cell.querySelector('pre.local-oercourses-code').textContent;
    // IPython plotting magics are not Python; figures are collected after each run anyway.
    const code = source.replace(MAGIC, '');
    button.disabled = true;
    output.replaceChildren();
    status.textContent = pyodidePromise ? strings.running : strings.loading;
    try {
        const pyodide = await loadPyodideOnce(baseUrl);
        status.textContent = strings.running;
        const lines = [];
        pyodide.setStdout({batched: (text) => lines.push(text)});
        pyodide.setStderr({batched: (text) => lines.push(text)});
        await pyodide.loadPackagesFromImports(code);
        if (/matplotlib/.test(code)) {
            await pyodide.runPythonAsync("import matplotlib\nmatplotlib.use('AGG')");
        }
        let result;
        let failed = false;
        try {
            result = await pyodide.runPythonAsync(code);
        } catch (error) {
            failed = true;
            lines.push(String(error.message || error));
        }
        if (lines.length) {
            const pre = document.createElement('pre');
            pre.className = failed ? 'local-oercourses-stderr' : 'local-oercourses-stdout';
            pre.textContent = lines.join('\n');
            output.appendChild(pre);
        }
        if (!failed && result !== undefined && result !== null) {
            const pre = document.createElement('pre');
            pre.className = 'local-oercourses-stdout';
            pre.textContent = String(result);
            output.appendChild(pre);
            if (result.destroy) {
                result.destroy();
            }
        }
        const figures = await pyodide.runPythonAsync(FIGURES);
        for (const data of figures.toJs()) {
            const img = document.createElement('img');
            img.src = 'data:image/png;base64,' + data;
            img.alt = strings.figure;
            img.className = 'img-fluid';
            output.appendChild(img);
        }
        figures.destroy();
        status.textContent = failed ? strings.failed : strings.done;
    } catch (error) {
        status.textContent = strings.failed;
        Notification.exception(error);
    } finally {
        button.disabled = false;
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
    const editButton = document.createElement('button');
    editButton.type = 'button';
    editButton.className = 'btn btn-sm btn-secondary';
    editButton.dataset.action = 'edit';
    editButton.setAttribute('aria-pressed', 'false');
    editButton.textContent = strings.edit;
    const status = document.createElement('span');
    status.className = 'small text-body-secondary local-oercourses-status';
    status.setAttribute('role', 'status');
    bar.append(runButton, editButton, status);
    cell.prepend(bar);
    const output = document.createElement('div');
    output.className = 'local-oercourses-liveoutput';
    output.setAttribute('aria-live', 'polite');
    cell.appendChild(output);
    runButton.addEventListener('click', () => run(cell, baseUrl));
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
        'runnerloadfailed', 'runnerunsupported', 'openincolab', 'runnereditlabel', 'imageoutput'];
    const values = await getStrings(keys.map((key) => ({key, component: 'local_oercourses'})));
    const names = ['run', 'edit', 'reset', 'loading', 'running', 'done', 'failed', 'loadfailed', 'unsupported', 'colab',
        'editlabel', 'figure'];
    strings = Object.fromEntries(names.map((name, i) => [name, values[i]]));
    const colab = document.querySelector('.local-oercourses-notebooklinks a[href^="https://colab.research.google.com/"]');
    cells.forEach((cell) => enhance(cell, baseUrl, colab ? colab.href : ''));
};
