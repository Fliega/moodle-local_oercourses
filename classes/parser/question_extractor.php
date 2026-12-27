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
 * Finds material for questions in a document, without any AI: glossary terms, code whose output can be predicted,
 * and exercises.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_extractor {
    /** @var int Longest code shown in an output question, in lines. */
    private const MAX_CODE_LINES = 12;

    /** @var int Longest output used as an answer, in characters. */
    private const MAX_OUTPUT = 80;

    /**
     * Glossary terms written as "**Term**: definition" or "- **Term** - definition".
     *
     * @param string $markdown Markdown
     * @return array<int, array{term: string, definition: string}>
     */
    public static function terms(string $markdown): array {
        $terms = [];
        $pattern = '/^\s*(?:[-*]\s+)?\*\*([^*\n]{2,60}?)\*\*\s*(?::|\x{2013}|\x{2014}|-)\s+(.{10,400}?)\s*$/mu';
        if (!preg_match_all($pattern, $markdown, $matches, PREG_SET_ORDER)) {
            return [];
        }
        foreach ($matches as $m) {
            $term = trim(rtrim($m[1], ':'));
            $definition = trim(markdown_renderer::strip_html(markdown_renderer::strip_roles($m[2])));
            $key = \core_text::strtolower($term);
            if ($definition !== '' && !isset($terms[$key])) {
                $terms[$key] = ['term' => $term, 'definition' => $definition];
            }
        }
        return array_values($terms);
    }

    /**
     * Code cells with a short, deterministic printed output, for "What does this code print?" questions.
     *
     * Each item comes with distractors taken from the outputs of the other cells of the same document,
     * or near misses when the output is a number and there are too few other outputs.
     *
     * @param string $json Notebook content
     * @return array<int, array{code: string, output: string, distractors: string[]}>
     */
    public static function predict_output(string $json): array {
        $notebook = json_decode($json, true);
        if (!is_array($notebook) || !isset($notebook['cells'])) {
            return [];
        }
        $candidates = [];
        foreach (notebook_parser::entries($notebook['cells']) as $cell) {
            if (($cell['cell_type'] ?? '') !== 'code') {
                continue;
            }
            $code = rtrim(notebook_parser::text($cell['source'] ?? ''));
            $lines = substr_count($code, "\n") + 1;
            if (
                $code === '' || $lines > self::MAX_CODE_LINES || !self::self_contained($code)
                    || preg_match('/random|time\.|datetime|input\(|^\s*[!%]/m', $code)
            ) {
                continue;
            }
            $output = '';
            foreach (notebook_parser::entries($cell['outputs'] ?? []) as $out) {
                if (($out['output_type'] ?? '') === 'error') {
                    continue 2;
                }
                if (($out['output_type'] ?? '') === 'stream' && ($out['name'] ?? '') === 'stdout') {
                    $output .= notebook_parser::text($out['text'] ?? '');
                } else if (in_array($out['output_type'] ?? '', ['execute_result'], true) && isset($out['data']['text/plain'])) {
                    $output .= notebook_parser::text($out['data']['text/plain']);
                }
            }
            $output = trim($output);
            // Memory addresses and long values make poor answers.
            if ($output === '' || \core_text::strlen($output) > self::MAX_OUTPUT || preg_match('/0x[0-9a-f]{6,}/i', $output)) {
                continue;
            }
            $candidates[] = ['code' => $code, 'output' => $output];
        }
        $outputs = array_values(array_unique(array_column($candidates, 'output')));
        $items = [];
        foreach ($candidates as $candidate) {
            $distractors = array_values(array_diff($outputs, [$candidate['output']]));
            if (count($distractors) < 3) {
                // Too few other outputs: numbers get near misses (off by one, sign, double).
                $distractors = array_values(array_unique(array_merge(
                    $distractors,
                    self::numeric_distractors($candidate['output'])
                )));
            }
            if (count($distractors) < 3) {
                continue;
            }
            // Deterministic choice: the outputs closest in length look most alike.
            usort($distractors, fn($a, $b) => abs(strlen($a) - strlen($candidate['output']))
                <=> abs(strlen($b) - strlen($candidate['output'])) ?: strcmp($a, $b));
            $items[] = $candidate + ['distractors' => array_slice($distractors, 0, 3)];
        }
        return $items;
    }

    /**
     * Exercises: the items of lists under headings such as "Exercises", "Assignment" or "Aufgaben".
     *
     * @param string $markdown Markdown
     * @return string[] Exercise texts in Markdown
     */
    public static function exercises(string $markdown): array {
        $exercises = [];
        $inside = false;
        $current = null;
        foreach (preg_split('/(?:\r\n|\n|\r)/', $markdown) as $line) {
            if (preg_match('/^#{1,6}\s+(.*)$/', $line, $m)) {
                if ($current !== null) {
                    $exercises[] = trim($current);
                    $current = null;
                }
                $inside = (bool)preg_match('/\b(exercises?|assignment|challenge|aufgaben?|übungen?)\b/iu', $m[1]);
                continue;
            }
            if (!$inside) {
                continue;
            }
            if (preg_match('/^\s{0,3}(?:\d+[.)]|[-*])\s+(.+)$/', $line, $m)) {
                if ($current !== null) {
                    $exercises[] = trim($current);
                }
                $current = $m[1];
            } else if ($current !== null && trim($line) !== '' && preg_match('/^\s+/', $line)) {
                $current .= ' ' . trim($line);
            }
        }
        if ($current !== null) {
            $exercises[] = trim($current);
        }
        return array_values(array_filter($exercises, fn($e) => \core_text::strlen($e) >= 15));
    }
    /**
     * Learning objectives: list items under a heading such as "Learning objectives" or "Lernziele",
     * or after a sentence such as "In this lesson, you will learn:".
     *
     * @param string $markdown Markdown
     * @return string[] Objectives as plain text, at most 12
     */
    public static function objectives(string $markdown): array {
        $objectives = [];
        $inside = false;
        foreach (preg_split('/(?:\r\n|\n|\r)/', $markdown) as $line) {
            if (preg_match('/^#{1,6}\s+(.*)$/', $line, $m)) {
                $inside = (bool)preg_match('/\b(learning (objectives|goals|outcomes)|objectives|lernziele|' .
                    'what you will learn|you will learn)\b/iu', $m[1]);
                continue;
            }
            if (preg_match('/\b(you will learn|you\'ll learn|you will be able to|lernen sie|werden sie)\b.*:\s*$/iu', $line)) {
                $inside = true;
                continue;
            }
            if (!$inside) {
                continue;
            }
            if (preg_match('/^\s{0,3}(?:\d+[.)]|[-*+])\s+(.+)$/', $line, $m)) {
                $text = trim(markdown_renderer::strip_html(markdown_renderer::strip_roles(preg_replace(
                    '/\[([^\]]*)\]\([^)]*\)/',
                    '$1',
                    str_replace(['**', '__', "\x60"], '', $m[1])
                ))));
                if (\core_text::strlen($text) >= 5) {
                    $objectives[] = \core_text::substr($text, 0, 255);
                }
            } else if (trim($line) !== '' && $objectives) {
                // The list ended.
                $inside = false;
            }
        }
        return array_slice(array_values(array_unique($objectives)), 0, 12);
    }

    /**
     * Wrong answers close to a numeric output, written the way Python prints them.
     *
     * @param string $output Output
     * @return string[]
     */
    public static function numeric_distractors(string $output): array {
        if (!preg_match('/^-?\d+(\.\d+)?$/', $output, $m)) {
            return [];
        }
        $value = (float)$output;
        $decimals = isset($m[1]) ? strlen($m[1]) - 1 : 0;
        $candidates = [$value + 1, $value - 1, -$value, $value * 2, $value + 2];
        $result = [];
        foreach ($candidates as $candidate) {
            $text = $decimals ? number_format($candidate, $decimals, '.', '') : (string)(int)$candidate;
            if ($text !== $output && $text !== '-0' && !in_array($text, $result, true)) {
                $result[] = $text;
            }
        }
        return array_slice($result, 0, 3);
    }

    /** @var string[] Python keywords and builtins that need no definition. */
    private const PYTHON_NAMES = ['False', 'None', 'True', 'and', 'as', 'assert', 'break', 'class', 'continue', 'def',
        'del', 'elif', 'else', 'except', 'finally', 'for', 'from', 'global', 'if', 'import', 'in', 'is', 'lambda',
        'nonlocal', 'not', 'or', 'pass', 'raise', 'return', 'try', 'while', 'with', 'yield', 'abs', 'all', 'any', 'bin',
        'bool', 'chr', 'dict', 'divmod', 'enumerate', 'filter', 'float', 'format', 'hex', 'int', 'isinstance', 'len',
        'list', 'map', 'max', 'min', 'oct', 'ord', 'pow', 'print', 'range', 'repr', 'reversed', 'round', 'set', 'sorted',
        'str', 'sum', 'tuple', 'type', 'zip', 'self', 'math'];

    /**
     * Whether a code cell can be understood on its own: every name it reads is a builtin or defined in the cell.
     *
     * A cell such as "f(3.0)" depends on earlier cells and would make an unanswerable question.
     *
     * @param string $code Python code
     * @return bool
     */
    public static function self_contained(string $code): bool {
        // Strings and comments hold no names.
        $code = preg_replace([
            '/("""|\'\'\')[\s\S]*?\1/',
            '/[rbfu]?"(?:\\\\.|[^"\\\\\n])*"|[rbfu]?\'(?:\\\\.|[^\'\\\\\n])*\'/i',
            '/#.*$/m',
        ], ' ', $code);
        $defined = [];
        $patterns = [
            '/^\s*([A-Za-z_]\w*(?:\s*,\s*[A-Za-z_]\w*)*)\s*(?:[-+*\/%]|\/\/|\*\*)?=(?!=)/m',
            '/\bfor\s+([A-Za-z_]\w*(?:\s*,\s*[A-Za-z_]\w*)*)\s+in\b/',
            '/\b(?:def|class)\s+([A-Za-z_]\w*)/',
            '/\bdef\s+\w+\s*\(([^)]*)\)/',
            '/\blambda\s+([^:]*):/',
            '/^\s*import\s+([\w.,\s]+?)\s*$/m',
            '/\bas\s+([A-Za-z_]\w*)/',
            '/^\s*from\s+[\w.]+\s+import\s+([\w,\s]+?)\s*$/m',
        ];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $code, $matches);
            foreach ($matches[1] as $group) {
                preg_match_all('/[A-Za-z_]\w*/', $group, $names);
                array_push($defined, ...$names[0]);
            }
        }
        // Keyword arguments and module paths are not reads.
        $code = preg_replace(['/\b[A-Za-z_]\w*\s*=(?!=)/', '/^\s*(?:from|import)\s.*$/m'], ' ', $code);
        preg_match_all('/(?<![.\w])[A-Za-z_]\w*/', $code, $used);
        return !array_diff($used[0], $defined, self::PYTHON_NAMES);
    }
}
