<?php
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

declare(strict_types=1);

namespace local_oercourses\parser;

/**
 * Splits nbgrader-style notebooks into a starter notebook for students and the full solution for teachers.
 *
 * Code between "### BEGIN SOLUTION" and "### END SOLUTION" is replaced with a placeholder; hidden tests are removed
 * from the starter. Cells whose source contains assert statements are kept as visible tests.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class nbgrader_splitter {
    /** @var string Code that replaces a solution. */
    public const PLACEHOLDER = "# YOUR CODE HERE\nraise NotImplementedError()";

    /**
     * Whether a notebook uses solution markers.
     *
     * @param string $json Notebook content
     * @return bool
     */
    public static function is_assignment(string $json): bool {
        return (bool)preg_match('/#{2,3}\s*BEGIN SOLUTION/', $json);
    }

    /**
     * Splits a notebook.
     *
     * @param string $json Notebook content
     * @return array{starter: string, solution: string, tests: int, tasks: int}
     * @throws \moodle_exception When the file is not a notebook
     */
    public static function split(string $json): array {
        // Decoded as objects so empty metadata stays "{}" and the starter remains a valid notebook.
        $starter = json_decode($json);
        if (!is_object($starter) || !isset($starter->cells) || !is_array($starter->cells)) {
            throw new \moodle_exception('errornotebook', 'local_oercourses', '', 'notebook.ipynb');
        }
        $tests = 0;
        $tasks = 0;
        foreach ($starter->cells as $cell) {
            $source = notebook_parser::text(is_array($cell->source ?? null) ? $cell->source : ($cell->source ?? ''));
            $original = $source;
            // A marker without its end hides the rest of the cell: too little in the starter is better than the solution.
            $source = preg_replace(
                '/^([ \t]*)#{2,3}\s*BEGIN SOLUTION.*?(?:^[ \t]*#{2,3}\s*END SOLUTION[^\n]*\n?|\z)/ms',
                '$1' . str_replace("\n", "\n\$1", self::PLACEHOLDER) . "\n",
                $source,
                -1,
                $count
            );
            $tasks += $count;
            $source = preg_replace(
                '/^[ \t]*#{2,3}\s*BEGIN HIDDEN TESTS.*?(?:^[ \t]*#{2,3}\s*END HIDDEN TESTS[^\n]*\n?|\z)/ms',
                '',
                $source
            );
            if (preg_match('/^\s*assert\b/m', $source)) {
                $tests++;
            }
            if ($source !== $original) {
                $cell->source = $source;
            }
            // Outputs of the solution would give the answer away.
            if (($cell->cell_type ?? '') === 'code') {
                $cell->outputs = [];
                $cell->execution_count = null;
            }
        }
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        return [
            'starter' => json_encode($starter, $flags),
            'solution' => $json,
            'tests' => $tests,
            'tasks' => $tasks,
        ];
    }
}
