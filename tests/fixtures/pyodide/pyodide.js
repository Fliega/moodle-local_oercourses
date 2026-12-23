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
 * Stand-in for Pyodide in Behat tests. Instead of running Python it reports what code in the frame can reach.
 *
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
window.loadPyodide = async() => {
    const attempt = (name, action) => {
        try {
            action();
            return name + ' open';
        } catch (error) {
            return name + ' blocked';
        }
    };
    return {
        setStdout: () => null,
        setStderr: () => null,
        loadPackagesFromImports: async() => null,
        runPythonAsync: async(code) => {
            if (code.includes('_oerc_figs')) {
                return {toJs: () => [], destroy: () => null};
            }
            return [
                attempt('page', () => window.parent.document.title),
                attempt('cookies', () => document.cookie),
            ].join(', ');
        },
    };
};
