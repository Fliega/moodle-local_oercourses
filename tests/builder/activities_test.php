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

use local_oercourses\generation\job_manager;
use local_oercourses\source\indexer;
use local_oercourses\tests\fake_github_client;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_github_client.php');

#[CoversClass(extensions::class)]
#[CoversClass(question_bank_builder::class)]
#[CoversClass(quiz_builder::class)]
#[CoversClass(glossary_builder::class)]
#[CoversClass(h5p_compiler::class)]
#[CoversClass(assignment_builder::class)]
#[CoversClass(completion_chainer::class)]
/**
 * Tests for the activities built next to each Book: questions, quizzes, glossary, flashcards, assignments
 * and the completion chain.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\builder\extensions
 * @covers     \local_oercourses\builder\question_bank_builder
 * @covers     \local_oercourses\builder\quiz_builder
 * @covers     \local_oercourses\builder\glossary_builder
 * @covers     \local_oercourses\builder\h5p_compiler
 * @covers     \local_oercourses\builder\assignment_builder
 * @covers     \local_oercourses\builder\completion_chainer
 */
final class activities_test extends \advanced_testcase {
    /**
     * Builds a course of three sections: terms, code outputs and an nbgrader notebook.
     *
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass} Job, course, teacher
     */
    private function build_course(): array {
        global $CFG, $DB;
        $CFG->enablecompletion = 1;
        $CFG->enableavailability = 1;
        $client = new fake_github_client([
            'module/netzwerke.md' => file_get_contents(__DIR__ . '/../fixtures/netzwerke.md'),
            'module/ausgaben.ipynb' => file_get_contents(__DIR__ . '/../fixtures/ausgaben.ipynb'),
            'module/uebung.ipynb' => file_get_contents(__DIR__ . '/../fixtures/uebung.ipynb'),
        ]);
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source([
            'licensespdx' => 'CC-BY-4.0', 'name' => 'Advanced Networking']);
        (new indexer($client))->index($source->id);
        $id = fn(string $path) => (int)$DB->get_field(indexer::TABLE, 'id', ['sourceid' => $source->id, 'filepath' => $path]);

        $teacher = $this->getDataGenerator()->create_user(['firstname' => 'James', 'lastname' => 'Carter']);
        $category = $this->getDataGenerator()->create_category(['name' => 'Informatik']);
        role_assign(
            $DB->get_field('role', 'id', ['shortname' => 'coursecreator']),
            $teacher->id,
            \context_coursecat::instance($category->id)
        );
        $this->setUser($teacher);

        $job = job_manager::create(['sections' => [
            ['title' => 'Grundlagen', 'items' => [$id('module/netzwerke.md')]],
            ['title' => 'Python', 'items' => [$id('module/ausgaben.ipynb')]],
            ['title' => 'Übung', 'items' => [$id('module/uebung.ipynb')]],
        ]], ['fullname' => 'Netzwerke und Python', 'shortname' => 'NP1', 'categoryid' => $category->id], false);

        $assembler = new course_assembler($client);
        extensions::register($assembler);
        $job = $assembler->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status, (string)$job->message);
        return [$job, get_course($job->courseid), $teacher];
    }

    /**
     * The full set: quiz from code outputs, glossary, exercises, assignment and the chain.
     */
    public function test_activities(): void {
        global $DB;
        $this->resetAfterTest();
        [$job, $course, $teacher] = $this->build_course();
        $this->assertEquals(1, $course->enablecompletion);
        $modinfo = get_fast_modinfo($course);

        // Without the Dialog Cards content type, flashcards are skipped with one warning.
        $this->assertStringContainsString(get_string('warningnoh5p', 'local_oercourses'), (string)$job->message);
        $this->assertCount(0, $modinfo->get_instances_of('h5pactivity'));

        // Section 2: six output questions, all drawn at random by the quiz.
        $quizzes = array_values($modinfo->get_instances_of('quiz'));
        $this->assertCount(1, $quizzes);
        $this->assertEquals(2, $quizzes[0]->sectionnum);
        $quiz = $DB->get_record('quiz', ['id' => $quizzes[0]->instance]);
        $this->assertEquals(60, $DB->get_field('grade_items', 'gradepass', ['itemmodule' => 'quiz',
            'iteminstance' => $quiz->id]));
        $this->assertSame(6, $DB->count_records('quiz_slots', ['quizid' => $quiz->id]));
        $this->assertEquals(6, $quiz->sumgrades);
        $category = $DB->get_record('question_categories', ['name' => 'Ausgaben in Python'], '*', MUST_EXIST);
        $this->assertSame(6, $DB->count_records('question_bank_entries', ['questioncategoryid' => $category->id]));
        $this->assertSame(question_bank_builder::bank_context($course)->id, (int)$category->contextid);

        // Section 1 has five terms: one matching question, too few for a quiz. Its exercises are essays.
        $terms = $DB->get_record('question_categories', ['name' => 'Advanced Networking'], '*', MUST_EXIST);
        $this->assertSame(1, $DB->count_records('question_bank_entries', ['questioncategoryid' => $terms->id]));
        $exercises = $DB->get_record('question_categories', ['name' => 'Advanced Networking: exercises'], '*', MUST_EXIST);
        $sql = 'SELECT q.qtype FROM {question} q
                  JOIN {question_versions} v ON v.questionid = q.id
                  JOIN {question_bank_entries} e ON e.id = v.questionbankentryid
                 WHERE e.questioncategoryid = ?';
        $this->assertSame(['essay', 'essay'], $DB->get_fieldset_sql($sql, [$exercises->id]));

        // One glossary for the course, in section 0.
        $glossaries = array_values($modinfo->get_instances_of('glossary'));
        $this->assertCount(1, $glossaries);
        $this->assertEquals(0, $glossaries[0]->sectionnum);
        $this->assertSame(5, $DB->count_records('glossary_entries', ['glossaryid' => $glossaries[0]->instance,
            'approved' => 1]));
        $this->assertTrue($DB->record_exists('glossary_entries', ['concept' => 'Subnetz']));

        // Section 3: the Book and the assignment hold the starter only; the solution is hidden.
        $book = $DB->get_record('book', ['course' => $course->id, 'name' => 'Übung: Mittelwert']);
        $content = implode('', $DB->get_fieldset_select('book_chapters', 'content', 'bookid = ?', [$book->id]));
        $this->assertStringContainsString('NotImplementedError', $content);
        $this->assertStringNotContainsString('sum(values)', $content);
        // Nothing a student can open leads to the upstream notebook with the solutions, and the teacher gets a note.
        $this->assertStringContainsString('module/uebung.ipynb', $content);
        $texts = array_merge(
            [$content],
            $DB->get_fieldset('book', 'intro', ['course' => $course->id]),
            $DB->get_fieldset('assign', 'intro', ['course' => $course->id]),
            $DB->get_fieldset('quiz', 'intro', ['course' => $course->id]),
            $DB->get_fieldset('question', 'generalfeedback', [])
        );
        foreach ($texts as $text) {
            $this->assertDoesNotMatchRegularExpression('~href="[^"]*uebung\.ipynb~', $text);
        }
        // Other files keep their link.
        $this->assertMatchesRegularExpression('~href="[^"]*ausgaben\.ipynb~', implode('', $texts));
        $this->assertStringNotContainsString('local-oercourses-notebooklinks', $content);
        $this->assertStringContainsString(
            get_string('warningsolutionpublic', 'local_oercourses', 'Übung: Mittelwert'),
            (string)$job->message
        );

        $assigns = array_values($modinfo->get_instances_of('assign'));
        $this->assertCount(1, $assigns);
        $context = \context_module::instance($assigns[0]->id);
        $files = get_file_storage()->get_area_files($context->id, 'mod_assign', 'introattachment', 0, 'id', false);
        $this->assertCount(1, $files);
        $starter = reset($files)->get_content();
        $this->assertStringNotContainsString('sum(values)', $starter);
        $this->assertSame('rubric', get_grading_manager($context, 'mod_assign', 'submissions')->get_active_method());
        $this->assertSame(3, $DB->count_records_sql('SELECT COUNT(1) FROM {gradingform_rubric_criteria} c
            JOIN {grading_definitions} d ON d.id = c.definitionid
            JOIN {grading_areas} a ON a.id = d.areaid WHERE a.contextid = ?', [$context->id]));

        $resources = array_values($modinfo->get_instances_of('resource'));
        $this->assertCount(1, $resources);
        $this->assertEquals(0, $resources[0]->visible);
        $this->assertEquals(3, $resources[0]->sectionnum);

        // The chain: section 2 waits for the Book of section 1, section 3 for the quiz of section 2.
        $books = $modinfo->get_instances_of('book');
        $this->assertEquals(COMPLETION_TRACKING_AUTOMATIC, reset($books)->completion);
        $this->assertNull($modinfo->get_section_info(1)->availability);
        $section1book = $DB->get_field('local_oercourses_sync', 'cmid', ['courseid' => $course->id,
            'filepath' => 'module/netzwerke.md']);
        $availability = json_decode($modinfo->get_section_info(2)->availability);
        $this->assertEquals($section1book, $availability->c[0]->cm);
        $availability = json_decode($modinfo->get_section_info(3)->availability);
        $this->assertEquals($quizzes[0]->id, $availability->c[0]->cm);
    }

    /**
     * Question texts from a repository are cleaned, because questions are shown without cleaning.
     */
    public function test_question_texts_are_cleaned(): void {
        $terms = [
            ['term' => 'Router', 'definition' => 'Forwards packets, [see](javascript:alert(1)).'],
            ['term' => 'Switch', 'definition' => 'Forwards **frames**.'],
            ['term' => 'Latenz', 'definition' => 'Delay.'],
        ];
        $exercises = ['Draw a topology <img src="x.png" onerror="alert(1)"> and label it.'];
        $xml = question_bank_builder::build_xml($terms, [], $exercises, '<p>Source</p>')['xml'];
        $this->assertStringNotContainsString('javascript:', $xml);
        $this->assertStringNotContainsString('onerror', $xml);
        $this->assertStringContainsString('<strong>frames</strong>', $xml);
        $this->assertStringContainsString('Draw a topology', $xml);
    }

    /**
     * Settings switch every builder off; completion stays off as well.
     */
    public function test_disabled(): void {
        $this->resetAfterTest();
        foreach (array_keys(extensions::DEFAULTS) as $name) {
            set_config($name, 0, 'local_oercourses');
        }
        [$job, $course] = $this->build_course();
        $this->assertEquals(0, $course->enablecompletion);
        $modinfo = get_fast_modinfo($course);
        $this->assertSame(['book'], array_values(array_diff(array_keys($modinfo->get_instances()), ['forum'])));
        $this->assertNull($modinfo->get_section_info(2)->availability);
    }

    /**
     * Flashcards when the Dialog Cards content type is installed: package layout and the H5P activity.
     */
    public function test_flashcards(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->insert_record('h5p_libraries', (object)['machinename' => h5p_compiler::LIBRARY, 'title' => 'Dialog Cards',
            'majorversion' => 1, 'minorversion' => 9, 'patchversion' => 3, 'runnable' => 1, 'fullscreen' => 0,
            'embedtypes' => 'iframe', 'semantics' => '[]']);
        $library = h5p_compiler::library();
        $this->assertSame(9, (int)$library->minorversion);

        $terms = [['term' => 'Router', 'definition' => 'Forwards packets.'], ['term' => 'Switch', 'definition' => 'Frames.'],
            ['term' => 'Latenz', 'definition' => 'Delay.']];
        $file = make_request_directory() . '/test.h5p';
        file_put_contents($file, h5p_compiler::package('Netzwerke', $terms, $library, 'CC BY', 'https://example.org'));
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file));
        $h5p = json_decode($zip->getFromName('h5p.json'), true);
        $content = json_decode($zip->getFromName('content/content.json'), true);
        $zip->close();
        $this->assertSame('H5P.Dialogcards', $h5p['mainLibrary']);
        $this->assertSame(
            ['machineName' => 'H5P.Dialogcards', 'majorVersion' => 1, 'minorVersion' => 9],
            $h5p['preloadedDependencies'][0]
        );
        $this->assertSame('CC BY', $h5p['license']);
        $this->assertCount(3, $content['dialogs']);
        $this->assertStringContainsString('Router', $content['dialogs'][0]['text']);

        $this->assertSame('CC BY-SA', h5p_compiler::license_code('CC-BY-SA-4.0'));
        $this->assertSame('CC BY-NC-ND', h5p_compiler::license_code('CC-BY-NC-ND-4.0'));
        $this->assertSame('U', h5p_compiler::license_code('MIT'));

        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cmid = h5p_compiler::build($course, 1, 'Netzwerke', $terms, 'CC-BY-4.0', 'https://example.org');
        $this->assertNotNull($cmid);
        $context = \context_module::instance($cmid);
        $this->assertCount(1, get_file_storage()->get_area_files(
            $context->id,
            'mod_h5pactivity',
            'package',
            0,
            'id',
            false
        ));
        $this->assertNull(h5p_compiler::build($course, 1, 'Zu kurz', array_slice($terms, 0, 2), 'MIT', ''));
    }
}
