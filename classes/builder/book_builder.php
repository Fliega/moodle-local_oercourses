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

use local_oercourses\parser\accessibility_fixer;
use local_oercourses\parser\document;
use local_oercourses\parser\markdown_renderer;
use local_oercourses\source\github_client;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/book/lib.php');
require_once($CFG->dirroot . '/mod/book/locallib.php');
require_once($CFG->libdir . '/completionlib.php');

/**
 * Creates a Book activity from a parsed document, one chapter per heading, with localised images and attribution.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class book_builder {
    /** @var github_client Client used for images. */
    private github_client $client;

    /** @var int Bytes of images stored by this builder, which serves one course request. */
    private int $assetbytes = 0;

    /**
     * Constructor.
     *
     * @param github_client|null $client Client, replaced in tests
     */
    public function __construct(?github_client $client = null) {
        $this->client = $client ?? new github_client();
    }

    /**
     * Adds a Book to a course section.
     *
     * @param \stdClass $course Course
     * @param int $section Section number
     * @param document $document Parsed document
     * @param \stdClass $source Source record
     * @param string $sha Commit the document was read at
     * @param string $path File path
     * @param array $modules Repository path => module URL for files already in the course
     * @return array{cmid: int, instance: int, contenthash: string, warnings: string[]}
     */
    public function build(
        \stdClass $course,
        int $section,
        document $document,
        \stdClass $source,
        string $sha,
        string $path,
        array $modules = []
    ): array {
        global $DB;

        $intro = attribution::footer($source, $sha, $path, !$document->assignment);
        $moduleinfo = (object)[
            'modulename' => 'book',
            'cmidnumber' => '',
            'course' => $course->id,
            'section' => $section,
            'visible' => 1,
            'name' => \core_text::substr($document->title, 0, 255),
            'introeditor' => ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => 0],
            'showdescription' => 0,
            'numbering' => BOOK_NUM_NUMBERS,
            'navstyle' => 1,
            'customtitles' => 0,
        ];
        if (!empty($course->enablecompletion)) {
            // Reading the Book completes it; the completion chain builds on that.
            $moduleinfo->completion = COMPLETION_TRACKING_AUTOMATIC;
            $moduleinfo->completionview = 1;
        }
        $moduleinfo = create_module($moduleinfo);
        $cmid = (int)$moduleinfo->coursemodule;
        $bookid = (int)$moduleinfo->instance;
        $book = $DB->get_record('book', ['id' => $bookid], '*', MUST_EXIST);
        $result = $this->write_chapters($book, \context_module::instance($cmid), $document, $source, $sha, $path, $modules);
        return ['cmid' => $cmid, 'instance' => $bookid] + $result;
    }

    /**
     * Replaces the chapters of a generated Book with a newer version of its file.
     *
     * Only for Books nobody edited: the caller compares {@see self::content_hash()} with the stored hash first.
     * A Book has no grades, so replacing its chapters never touches student records.
     * The old chapters go last: loading the images can take long, and an interrupted update must not leave an empty Book.
     *
     * @param int $cmid Book course module id
     * @param document $document Parsed document of the newer version
     * @param \stdClass $source Source record
     * @param string $sha Commit of the newer version
     * @param string $path File path
     * @param array $modules Repository path => module URL for files already in the course
     * @return array{cmid: int, instance: int, contenthash: string, warnings: string[]}
     */
    public function update(
        int $cmid,
        document $document,
        \stdClass $source,
        string $sha,
        string $path,
        array $modules = []
    ): array {
        global $DB;
        $cm = get_coursemodule_from_id('book', $cmid, 0, false, MUST_EXIST);
        $book = $DB->get_record('book', ['id' => $cm->instance], '*', MUST_EXIST);
        $context = \context_module::instance($cmid);

        $transaction = $DB->start_delegated_transaction();
        try {
            $old = $DB->get_records('book_chapters', ['bookid' => $book->id], 'pagenum');
            $result = $this->write_chapters($book, $context, $document, $source, $sha, $path, $modules);
            foreach ($old as $chapter) {
                $DB->delete_records('book_chapters', ['id' => $chapter->id]);
                get_file_storage()->delete_area_files($context->id, 'mod_book', 'chapter', $chapter->id);
                $event = \mod_book\event\chapter_deleted::create_from_chapter($book, $context, $chapter);
                $event->add_record_snapshot('book_chapters', $chapter);
                $event->trigger();
            }
            $DB->update_record('book', (object)[
                'id' => $book->id,
                'intro' => attribution::footer($source, $sha, $path, !$document->assignment),
                'timemodified' => time(),
            ]);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        rebuild_course_cache((int)$cm->course, true);
        return ['cmid' => $cmid, 'instance' => (int)$book->id] + $result;
    }

    /**
     * Adds one chapter per document part, with localised assets and attribution.
     *
     * @param \stdClass $book Book record
     * @param \context_module $context Book context
     * @param document $document Parsed document
     * @param \stdClass $source Source record
     * @param string $sha Commit
     * @param string $path File path
     * @param array $modules Repository path => module URL
     * @return array{contenthash: string, warnings: string[]}
     */
    private function write_chapters(
        \stdClass $book,
        \context_module $context,
        document $document,
        \stdClass $source,
        string $sha,
        string $path,
        array $modules
    ): array {
        global $DB;
        $bookid = (int)$book->id;
        $budget = max(0, asset_localizer::MAX_TOTAL_BYTES - $this->assetbytes);
        $localizer = new asset_localizer($this->client, $source, $sha, $path, $modules, $budget);
        $footer = attribution::footer($source, $sha, $path, !$document->assignment);
        $now = time();
        $hash = '';
        $pagenum = 0;
        $chapters = $document->chapters ?: [['title' => $document->title, 'subchapter' => false, 'html' => '']];
        foreach ($chapters as $index => $chapterdata) {
            $chapter = (object)[
                'bookid' => $bookid,
                'pagenum' => ++$pagenum,
                'subchapter' => (int)$chapterdata['subchapter'],
                'title' => $chapterdata['title'],
                'content' => '',
                'contentformat' => FORMAT_HTML,
                'hidden' => 0,
                'timecreated' => $now,
                'timemodified' => $now,
                'importsrc' => \core_text::substr($path, 0, 255),
            ];
            $chapter->id = $DB->insert_record('book_chapters', $chapter);

            $html = accessibility_fixer::fill_alt($chapterdata['html']);
            $html = $localizer->localise($html, $context, 'mod_book', 'chapter', (int)$chapter->id);
            $html = markdown_renderer::plain_attributes($html);
            // Book shows chapters without cleaning them. This has to stay the last change to the repository's HTML:
            // the steps before work on text and can alter the structure of the markup.
            $html = clean_text($html, FORMAT_HTML);
            if ($index === 0 && $document->kind === 'ipynb' && !$document->assignment) {
                // The upstream file of an assignment holds the solutions, so there it gets no buttons.
                $html = attribution::notebook_links($source, $sha, $path) . $html;
            }
            $chapter->content = $html . $footer;
            $DB->set_field('book_chapters', 'content', $chapter->content, ['id' => $chapter->id]);
            $hash .= sha1($chapter->content);

            \mod_book\event\chapter_created::create_from_chapter($book, $context, $chapter)->trigger();
        }
        $this->assetbytes += $localizer->bytes;
        $DB->set_field('book', 'revision', (int)$book->revision + 1, ['id' => $bookid]);

        return ['contenthash' => sha1($hash), 'warnings' => $localizer->warnings];
    }

    /**
     * Hash of a Book's chapters as stored now, to compare with the hash taken when it was generated.
     *
     * @param int $bookid Book id
     * @return string
     */
    public static function content_hash(int $bookid): string {
        global $DB;
        $contents = $DB->get_fieldset_sql('SELECT content FROM {book_chapters} WHERE bookid = ? ORDER BY pagenum', [$bookid]);
        return sha1(implode('', array_map('sha1', $contents)));
    }
}
