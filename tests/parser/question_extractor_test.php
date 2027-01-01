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

namespace local_oercourses\parser;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(question_extractor::class)]
#[CoversClass(nbgrader_splitter::class)]
/**
 * Tests for the question material extractor and the nbgrader splitter.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\parser\question_extractor
 * @covers     \local_oercourses\parser\nbgrader_splitter
 */
final class question_extractor_test extends \basic_testcase {
    /**
     * Terms in both list and paragraph form, without duplicates.
     */
    public function test_terms(): void {
        $terms = question_extractor::terms(file_get_contents(__DIR__ . '/../fixtures/netzwerke.md') .
            "\n\n**Router**: A second definition that is ignored.\n**Kurz**: short\n");
        $this->assertSame(['Router', 'Switch', 'Subnetz', 'Latenz', 'Durchsatz'], array_column($terms, 'term'));
        $this->assertSame('Forwards packets between networks using routing tables.', $terms[0]['definition']);
    }

    /**
     * Output questions: short, deterministic outputs with three distractors from the other cells.
     */
    public function test_predict_output(): void {
        $items = question_extractor::predict_output(file_get_contents(__DIR__ . '/../fixtures/ausgaben.ipynb'));
        $this->assertCount(6, $items);
        $this->assertSame('print(2 ** 3)', $items[0]['code']);
        $this->assertSame('8', $items[0]['output']);
        $this->assertCount(3, $items[0]['distractors']);
        $this->assertNotContains('8', $items[0]['distractors']);

        // Cells with randomness are left out; a lone numeric output gets near misses as distractors.
        $notebook = ['cells' => [
            ['cell_type' => 'code', 'source' => 'import random; print(random.random())', 'outputs' => [
                ['output_type' => 'stream', 'name' => 'stdout', 'text' => '0.42']]],
            ['cell_type' => 'code', 'source' => 'print(1)', 'outputs' => [
                ['output_type' => 'stream', 'name' => 'stdout', 'text' => '1']]],
        ]];
        $this->assertSame(
            [['code' => 'print(1)', 'output' => '1', 'distractors' => ['0', '2', '-1']]],
            question_extractor::predict_output(json_encode($notebook))
        );
        $this->assertSame(['5.0', '3.0', '-4.0'], question_extractor::numeric_distractors('4.0'));
        $this->assertSame([], question_extractor::numeric_distractors('abc'));
        $this->assertSame([], question_extractor::predict_output('not json'));
    }

    /**
     * Cells that read names defined elsewhere cannot be asked about on their own.
     */
    public function test_self_contained(): void {
        $this->assertTrue(question_extractor::self_contained("a = 2.0\nb = -3.0\nprint(a * b)"));
        $this->assertTrue(question_extractor::self_contained("import numpy as np\nprint(np.ones(2).sum())"));
        $this->assertTrue(question_extractor::self_contained("def sq(x):\n    return x * x\nprint(sq(3), end='')"));
        $this->assertTrue(question_extractor::self_contained("print([n * 2 for n in range(3)])  # n is local"));
        $this->assertFalse(question_extractor::self_contained('f(3.0)'));
        $this->assertFalse(question_extractor::self_contained('print(loss.data)'));
    }

    /**
     * Exercises below an exercise heading, in English and German.
     */
    public function test_exercises(): void {
        $exercises = question_extractor::exercises(file_get_contents(__DIR__ . '/../fixtures/netzwerke.md'));
        $this->assertCount(2, $exercises);
        $this->assertStringStartsWith('Draw the topology', $exercises[0]);

        $markdown = "## Aufgaben\n\n- Berechnen Sie den Median der Stichprobe.\n  Begründen Sie Ihr Vorgehen.\n" .
            "- Kurz\n\n## Weiter\n\n- Not an exercise because of the heading.";
        $this->assertSame(
            ['Berechnen Sie den Median der Stichprobe. Begründen Sie Ihr Vorgehen.'],
            question_extractor::exercises($markdown)
        );
    }

    /**
     * The starter notebook has no solutions, hidden tests or outputs, and stays a valid notebook.
     */
    public function test_nbgrader_split(): void {
        $json = file_get_contents(__DIR__ . '/../fixtures/uebung.ipynb');
        $this->assertTrue(nbgrader_splitter::is_assignment($json));
        $this->assertFalse(nbgrader_splitter::is_assignment(file_get_contents(__DIR__ . '/../fixtures/ausgaben.ipynb')));

        $split = nbgrader_splitter::split($json);
        $this->assertSame(1, $split['tasks']);
        $this->assertSame(1, $split['tests']);
        $this->assertSame($json, $split['solution']);
        $this->assertStringNotContainsString('sum(values)', $split['starter']);
        $this->assertStringNotContainsString('mean([4])', $split['starter']);
        $this->assertStringContainsString('raise NotImplementedError()', $split['starter']);

        $starter = json_decode($split['starter'], true);
        $this->assertSame(
            "def mean(values):\n    # YOUR CODE HERE\n    raise NotImplementedError()\n",
            $starter['cells'][1]['source']
        );
        $this->assertSame([], $starter['cells'][2]['outputs']);
        $this->assertSame('mean', $starter['cells'][1]['metadata']['nbgrader']['grade_id']);
        $this->assertSame('{}', json_encode(json_decode($split['starter'])->cells[0]->metadata));

        $this->expectException(\moodle_exception::class);
        nbgrader_splitter::split('{"no": "cells"}');
    }

    /**
     * A forgotten end marker does not put the solution into the notebook of the students.
     */
    public function test_solution_without_end(): void {
        $cell = fn(string $source): array =>
            ['cell_type' => 'code', 'metadata' => (object)[], 'outputs' => [], 'source' => $source];
        $json = json_encode(['metadata' => (object)[], 'nbformat' => 4, 'cells' => [
            $cell("def mean(values):\n    ### BEGIN SOLUTION\n    return sum(values) / len(values)\n"),
            $cell("assert mean([2]) == 2\n### BEGIN HIDDEN TESTS\nassert mean([4]) == 4"),
            $cell("print('next task')"),
        ]]);
        $starter = nbgrader_splitter::split($json)['starter'];
        $this->assertStringContainsString('def mean(values)', $starter);
        $this->assertStringNotContainsString('sum(values)', $starter);
        $this->assertStringContainsString('mean([2])', $starter);
        $this->assertStringNotContainsString('mean([4])', $starter);
        $this->assertStringContainsString('next task', $starter);
    }
}
