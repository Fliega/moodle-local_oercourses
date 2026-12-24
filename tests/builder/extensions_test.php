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

namespace local_oercourses\builder;

use core_competency\competency;
use core_competency\competency_framework;
use core_competency\course_competency;
use core_competency\course_module_competency;
use local_oercourses\ai\enrichment_service;
use local_oercourses\generation\job_manager;
use local_oercourses\source\indexer;
use local_oercourses\tests\fake_github_client;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_github_client.php');

#[CoversClass(extensions::class)]
#[CoversClass(competency_linker::class)]
/**
 * Tests for the steps that run once all modules of a course are built, with real course requests.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\builder\extensions
 * @covers     \local_oercourses\builder\competency_linker
 */
final class extensions_test extends \advanced_testcase {
    /** @var \stdClass[] The two sources. */
    private array $sources = [];

    /**
     * Prepares the site, two sources and a teacher who may request courses.
     *
     * @param string $title Title of the module on networks
     */
    private function prepare(string $title = 'Advanced Networking'): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->enablecompletion = 1;
        $CFG->enableavailability = 1;
        set_config('enabled', 1, 'core_competency');
        $generator = $this->getDataGenerator();
        foreach (['Networks', 'Python course'] as $name) {
            $source = $generator->get_plugin_generator('local_oercourses')->create_source([
                'licensespdx' => 'CC-BY-4.0', 'name' => $name]);
            (new indexer($this->client($title)))->index($source->id);
            $this->sources[] = $source;
        }
        $teacher = $generator->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator'], MUST_EXIST);
        role_assign($roleid, $teacher->id, \context_system::instance());
        $this->setUser($teacher);
    }

    /**
     * Files of both sources.
     *
     * @param string $title Title of the module on networks
     * @return fake_github_client
     */
    private function client(string $title = 'Advanced Networking'): fake_github_client {
        $networks = file_get_contents(__DIR__ . '/../fixtures/netzwerke.md');
        return new fake_github_client([
            'module/netzwerke.md' => str_replace('# Advanced Networking', '# ' . $title, $networks) .
                "\n## Learning objectives\n\n- Compare routers and switches\n",
            'module/uebung.ipynb' => file_get_contents(__DIR__ . '/../fixtures/uebung.ipynb'),
        ]);
    }

    /**
     * Requests and builds a course: the first section combines both sources, the second uses one.
     *
     * @param string $shortname Short name of the course
     * @param string $title Title of the module on networks
     * @param enrichment_service|null $enrichment AI enrichment
     * @return array{0: \stdClass, 1: \stdClass} Job and course
     */
    private function build(
        string $shortname = 'NP1',
        string $title = 'Advanced Networking',
        ?enrichment_service $enrichment = null
    ): array {
        global $DB;
        $id = fn(int $source, string $path): int => (int)$DB->get_field(
            indexer::TABLE,
            'id',
            ['sourceid' => $this->sources[$source]->id, 'filepath' => $path],
            MUST_EXIST
        );
        $job = job_manager::create(
            ['sections' => [
                ['title' => 'Week 1', 'items' => [$id(0, 'module/netzwerke.md'), $id(1, 'module/uebung.ipynb')]],
                ['title' => 'Week 2', 'items' => [$id(1, 'module/netzwerke.md')]],
            ]],
            ['fullname' => 'Networks and Python', 'shortname' => $shortname,
                'categoryid' => \core_course_category::get_default()->id],
            false
        );
        $assembler = new course_assembler($this->client($title));
        extensions::register($assembler, $enrichment);
        $job = $assembler->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status, (string)$job->message);
        return [$job, get_course((int)$job->courseid)];
    }

    /**
     * Turns the AI enrichment on, with canned answers instead of a provider.
     *
     * @param bool $fail Whether the requests for introductions end with an exception
     * @return enrichment_service With the prompts it was sent in the property "prompts"
     */
    private function enrichment(bool $fail = false): enrichment_service {
        set_config('aienrichment', 1, 'local_oercourses');
        $service = new class (\context_system::instance(), 0) extends enrichment_service {
            /** @var string[] Prompts. */
            public array $prompts = [];

            /** @var bool Whether requests for introductions fail. */
            public bool $fail = false;

            /**
             * Returns a canned answer.
             *
             * @param string $prompt Prompt
             * @return string|null
             */
            protected function generate(string $prompt): ?string {
                $this->prompts[] = $prompt;
                if (str_contains($prompt, 'JSON array')) {
                    return json_encode([['question' => 'Why?', 'options' => ['a', 'b', 'c', 'd'], 'correct' => 0]]);
                }
                if ($this->fail) {
                    throw new \moodle_exception('error');
                }
                return 'Both parts <img src=x onerror=alert(1)>belong together.';
            }
        };
        $service->fail = $fail;
        return $service;
    }

    /**
     * Course module id of the first activity of a type in a section.
     *
     * @param \stdClass $course Course
     * @param int $section Section number
     * @param string $type Module name
     * @return int
     */
    private function cmid(\stdClass $course, int $section, string $type): int {
        foreach (get_fast_modinfo($course)->get_instances_of($type) as $cm) {
            if ((int)$cm->sectionnum === $section) {
                return (int)$cm->id;
            }
        }
        $this->fail("No $type in section $section");
    }

    /**
     * Each module is linked to its own competency by the activity that closes it, also when two share a section.
     */
    public function test_competencies(): void {
        $this->prepare();
        set_config('mapcompetencies', 1, 'local_oercourses');
        [$job, $course] = $this->build();
        $this->assertStringNotContainsString('ompetenc', (string)$job->message);

        $this->assertSame(2, competency_framework::count_records());
        $this->assertSame(3, course_competency::count_records(['courseid' => $course->id]));
        $linked = [];
        foreach (course_module_competency::get_records() as $link) {
            $linked[$link->get('cmid')] = competency::get_record(['id' => $link->get('competencyid')]);
        }
        $expected = [$this->cmid($course, 1, 'book'), $this->cmid($course, 1, 'assign'), $this->cmid($course, 2, 'book')];
        $this->assertEqualsCanonicalizing($expected, array_keys($linked));
        $this->assertSame('Advanced Networking', $linked[$expected[0]]->get('shortname'));
        $this->assertStringContainsString('Compare routers and switches', $linked[$expected[0]]->get('description'));
        $this->assertSame('Übung: Mittelwert', $linked[$expected[1]]->get('shortname'));

        // A second course from the same files shares the competencies.
        [, $second] = $this->build('NP2');
        $this->assertSame(2, competency_framework::count_records());
        $this->assertSame(3, competency::count_records());
        $this->assertSame(3, course_competency::count_records(['courseid' => $second->id]));

        // An administrator hides the framework of one source.
        $framework = competency_framework::get_record(['idnumber' => 'oercourses-source-' . $this->sources[1]->id]);
        $framework->set('visible', 0);
        $framework->update();
        [, $third] = $this->build('NP3');
        $this->assertSame(1, course_competency::count_records(['courseid' => $third->id]));
    }

    /**
     * Titles from a repository may hold markup that the fields of competencies refuse.
     */
    public function test_competency_with_markup_in_title(): void {
        $this->prepare('Lists <T> & sorting a < b');
        set_config('mapcompetencies', 1, 'local_oercourses');
        [$job, $course] = $this->build('NP1', 'Lists <T> & sorting a < b');
        $this->assertStringNotContainsString(get_string('mapcompetencies', 'local_oercourses'), (string)$job->message);
        $this->assertSame(3, course_competency::count_records(['courseid' => $course->id]));
        foreach (competency::get_records() as $competency) {
            $this->assertStringNotContainsString('<T>', $competency->get('shortname'));
        }
    }

    /**
     * Nothing is linked without the setting, without competencies on the site or without the right to manage them.
     */
    public function test_competencies_not_allowed(): void {
        global $DB;
        $this->prepare();
        $this->build('NP1');
        $this->assertSame(0, competency_framework::count_records());

        set_config('mapcompetencies', 1, 'local_oercourses');
        set_config('enabled', 0, 'core_competency');
        [$job] = $this->build('NP2');
        $this->assertStringContainsString(get_string('warningnocompetencies', 'local_oercourses'), $job->message);

        set_config('enabled', 1, 'core_competency');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability(
            'moodle/competency:coursecompetencymanage',
            CAP_PROHIBIT,
            $roleid,
            \context_system::instance()->id,
            true
        );
        [$job] = $this->build('NP3');
        $this->assertStringContainsString(get_string('warningcompetencypermission', 'local_oercourses'), $job->message);
        $this->assertSame(0, competency_framework::count_records());
    }

    /**
     * Sections that combine sources get an introduction, and each module gets draft questions.
     */
    public function test_enrichment(): void {
        global $DB;
        $this->prepare();
        $service = $this->enrichment();
        [, $course] = $this->build('NP1', 'Advanced Networking', $service);

        $modinfo = get_fast_modinfo($course);
        $summary = $modinfo->get_section_info(1)->summary;
        $this->assertStringContainsString('belong together', $summary);
        $this->assertStringNotContainsString('onerror', $summary);
        $this->assertStringContainsString('local-oercourses-ai', $summary);
        // The upstream notebook with the solutions is not linked, the other file is.
        $this->assertMatchesRegularExpression('~href="[^"]*netzwerke\.md~', $summary);
        $this->assertStringNotContainsString('uebung.ipynb', $summary);
        // The second section has one source only.
        $this->assertSame('', (string)$modinfo->get_section_info(2)->summary);

        $this->assertCount(4, $service->prompts);
        $this->assertStringNotContainsString('sum(values)', implode('', $service->prompts));
        $drafts = $DB->count_records_select('question_categories', $DB->sql_like('name', '?'), ['%: AI-assisted drafts']);
        $this->assertSame(3, $drafts);
    }

    /**
     * A step that fails is reported; the course is complete and the other steps run.
     */
    public function test_failing_step(): void {
        $this->prepare();
        set_config('mapcompetencies', 1, 'local_oercourses');
        [$job, $course] = $this->build('NP1', 'Advanced Networking', $this->enrichment(true));
        $this->assertStringContainsString('"AI enrichment" could not be completed', $job->message);
        $this->assertSame(3, course_competency::count_records(['courseid' => $course->id]));
        $this->assertNotNull(get_fast_modinfo($course)->get_section_info(2)->availability);
    }

    /**
     * With the setting off, or without a provider, nothing is generated.
     */
    public function test_no_enrichment(): void {
        $this->prepare();
        $service = $this->enrichment();
        [, $course] = $this->build('NP1');
        $this->assertSame('', (string)get_fast_modinfo($course)->get_section_info(1)->summary);

        set_config('aienrichment', 0, 'local_oercourses');
        $this->build('NP2', 'Advanced Networking', $service);
        $this->assertSame([], $service->prompts);
    }
}
