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

namespace local_oercourses\builder;

use local_oercourses\ai\enrichment_service;
use local_oercourses\parser\question_extractor;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(competency_linker::class)]
#[CoversClass(enrichment_service::class)]
#[CoversClass(question_extractor::class)]
/**
 * Tests for the competency mapper and the optional AI enrichment.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\builder\competency_linker
 * @covers     \local_oercourses\ai\enrichment_service
 * @covers     \local_oercourses\parser\question_extractor
 */
final class competency_ai_test extends \advanced_testcase {
    /**
     * Learning objectives under a heading or after an announcing sentence.
     */
    public function test_objectives(): void {
        $markdown = "# Regression\n\nIn this lesson, you will learn:\n\n- How to fit a **line** to data\n" .
            "- What [residuals](https://example.org) are\n\nMore text.\n\n## Lernziele\n\n1. Den Mittelwert berechnen\n" .
            "2. Ok\n\n## Weiter\n\n- Not an objective";
        $this->assertSame(
            ['How to fit a line to data', 'What residuals are', 'Den Mittelwert berechnen'],
            question_extractor::objectives($markdown)
        );
    }

    /**
     * Competencies per module, shared by courses built from the same files, linked to course and activity.
     */
    public function test_competencies(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source([
            'licensespdx' => 'CC-BY-4.0', 'name' => 'Advanced Networking']);
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $modules = [[
            'source' => $source, 'path' => 'module/netzwerke.md', 'title' => 'Netzwerke', 'sha' => str_repeat('a', 40),
            'objectives' => ['Subnetze berechnen', 'Router und Switches unterscheiden'], 'cmid' => (int)$page->cmid,
        ]];
        $this->assertTrue(competency_linker::available());
        $this->assertSame(1, competency_linker::link($course, $modules));

        $framework = \core_competency\competency_framework::get_record(['idnumber' => 'oercourses-source-' . $source->id]);
        $this->assertSame('Advanced Networking', $framework->get('shortname'));
        $competencies = array_values(\core_competency\competency::get_records(['competencyframeworkid' => $framework->get('id')]));
        $this->assertCount(1, $competencies);
        $this->assertStringContainsString('Subnetze berechnen', $competencies[0]->get('description'));
        $this->assertSame(1, $DB->count_records('competency_coursecomp', ['courseid' => $course->id]));
        $link = $DB->get_record('competency_modulecomp', ['cmid' => $page->cmid]);
        $this->assertEquals(\core_competency\course_module_competency::OUTCOME_COMPLETE, $link->ruleoutcome);

        // A second course reuses the framework and the competency; running twice adds no duplicates.
        $other = $this->getDataGenerator()->create_course();
        $otherpage = $this->getDataGenerator()->create_module('page', ['course' => $other->id]);
        $modules[0]['cmid'] = (int)$otherpage->cmid;
        competency_linker::link($other, $modules);
        competency_linker::link($other, $modules);
        $this->assertSame(1, $DB->count_records('competency_framework'));
        $this->assertSame(1, $DB->count_records('competency'));
        $this->assertSame(1, $DB->count_records('competency_coursecomp', ['courseid' => $other->id]));
    }

    /**
     * Without the setting or a provider, enrichment is off.
     */
    public function test_ai_unavailable(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->assertFalse(enrichment_service::available((int)$GLOBALS['USER']->id));
        set_config('aienrichment', 1, 'local_oercourses');
        // No AI provider is configured on a test site.
        $this->assertFalse(enrichment_service::available((int)$GLOBALS['USER']->id));
    }

    /**
     * Provider answers are validated, marked as AI-assisted and kept apart from the generated questions.
     */
    public function test_ai_output(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $answer = "Here you go:\n" . json_encode([
            ['question' => 'Why does a switch learn MAC addresses?', 'options' => ['To forward frames', 'To route',
                'To encrypt', 'To compress'], 'correct' => 0],
            ['question' => 'Broken item', 'options' => ['a', 'b'], 'correct' => 0],
            ['question' => 'Out of range', 'options' => ['a', 'b', 'c', 'd'], 'correct' => 4],
        ]);
        $this->assertCount(1, enrichment_service::parse_questions($answer));
        $this->assertSame([], enrichment_service::parse_questions('no json here'));

        $course = $this->getDataGenerator()->create_course();
        $service = new class (\context_course::instance($course->id), 2, $answer) extends enrichment_service {
            /** @var string Canned answer. */
            private string $answer;

            /**
             * Constructor.
             *
             * @param \context $context Context
             * @param int $userid User
             * @param string $answer Canned answer
             */
            public function __construct(\context $context, int $userid, string $answer) {
                parent::__construct($context, $userid);
                $this->answer = $answer;
            }

            /**
             * Returns the canned answer.
             *
             * @param string $prompt Prompt
             * @return string|null
             */
            protected function generate(string $prompt): ?string {
                return $this->answer;
            }
        };
        $this->assertSame(1, $service->questions($course, 'Netzwerke', 'Text', '<p>Quelle</p>'));
        $category = $DB->get_record('question_categories', ['name' => 'Netzwerke: AI-assisted drafts'], '*', MUST_EXIST);
        $question = $DB->get_record_sql('SELECT q.* FROM {question} q
            JOIN {question_versions} v ON v.questionid = q.id
            JOIN {question_bank_entries} e ON e.id = v.questionbankentryid WHERE e.questioncategoryid = ?', [$category->id]);
        $this->assertStringContainsString('local-oercourses-ai', $question->generalfeedback);
        $this->assertStringContainsString('Quelle', $question->generalfeedback);

        $source = (object)['id' => 1, 'name' => 'Statistik offen', 'repoowner' => 'uni', 'reponame' => 'kurs',
            'licensespdx' => 'CC-BY-4.0'];
        $summary = $service->bridge_summary('Woche 1', [['title' => 'Mittelwert', 'source' => $source, 'path' => 'a.md',
            'sha' => str_repeat('a', 40)]]);
        $this->assertStringContainsString('AI-assisted text, based on:', $summary);
        $this->assertStringContainsString('https://github.com/uni/kurs/blob/', $summary);
    }

    /**
     * Every request to the AI service has a time limit, and a build stops asking after two failures in a row.
     */
    public function test_ai_service_down(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $timeouts = [];
        $manager = $this->createStub(\core_ai\manager::class);
        $manager->method('process_action')->willReturnCallback(function () use (&$timeouts) {
            $timeouts[] = \core\di::get(\core\http_client::class)->getConfig('timeout');
            throw new \RuntimeException('Connection refused');
        });
        \core\di::set(\core_ai\manager::class, $manager);
        $client = \core\di::get(\core\http_client::class);

        $course = $this->getDataGenerator()->create_course();
        $service = new enrichment_service(\context_course::instance($course->id), 2);
        for ($i = 1; $i <= 3; $i++) {
            $this->assertSame($i > 2, $service->has_failed());
            $this->assertSame(0, $service->questions($course, 'Netzwerke', 'Text', '<p>Quelle</p>'));
        }
        $this->assertDebuggingCalledCount(2);
        $this->assertSame([180, 180], $timeouts);
        $this->assertSame($client, \core\di::get(\core\http_client::class));
    }
}
