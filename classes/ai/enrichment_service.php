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

namespace local_oercourses\ai;

use local_oercourses\builder\attribution;
use local_oercourses\builder\question_bank_builder;
use local_oercourses\parser\markdown_renderer;

/**
 * Optional enrichment through the Moodle AI subsystem.
 *
 * Off by default and never needed: every course is complete without it. When an administrator turns it on and
 * an AI provider offers text generation, it adds short introductions to sections that combine material from
 * different sources, and draft conceptual questions in a separate category for teachers to review. All AI output
 * is marked as such and carries the attribution of the material it is based on.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class enrichment_service {
    /** @var int Longest excerpt of a module sent to the provider, in characters. */
    private const MAX_EXCERPT = 6000;

    /** @var int Longest wait for one answer, in seconds. The AI subsystem has no limit of its own. */
    private const MAX_SECONDS = 180;

    /** @var int Failed requests in a row after which this build no longer asks the provider. */
    private const MAX_FAILURES = 2;

    /** @var int Failed requests in a row. */
    private int $failures = 0;

    /** @var \context Context the actions run in. */
    private \context $context;

    /** @var int User the actions run for. */
    private int $userid;

    /**
     * Constructor.
     *
     * @param \context $context Context of the generated course
     * @param int $userid Requesting teacher
     */
    public function __construct(\context $context, int $userid) {
        $this->context = $context;
        $this->userid = $userid;
    }

    /**
     * Whether enrichment can run: turned on, text generation available and the AI policy accepted by the user.
     *
     * @param int $userid User
     * @return bool
     */
    public static function available(int $userid): bool {
        if (!get_config('local_oercourses', 'aienrichment') || !class_exists(\core_ai\manager::class)) {
            return false;
        }
        $manager = self::manager();
        return $manager->is_action_available(\core_ai\aiactions\generate_text::class)
            && \core_ai\manager::get_user_policy_status($userid);
    }

    /**
     * The AI manager: from the dependency container in Moodle 5.0 and later, constructed directly in 4.5.
     *
     * @return \core_ai\manager
     */
    private static function manager(): \core_ai\manager {
        return \core\di::get(\core_ai\manager::class);
    }

    /**
     * Whether the provider stopped answering during this build.
     *
     * @return bool
     */
    public function has_failed(): bool {
        return $this->failures >= self::MAX_FAILURES;
    }

    /**
     * Sends a prompt.
     *
     * @param string $prompt Prompt
     * @return string|null Generated text, or null when the provider failed
     */
    protected function generate(string $prompt): ?string {
        if ($this->has_failed()) {
            return null;
        }
        $action = new \core_ai\aiactions\generate_text($this->context->id, $this->userid, $prompt);
        // A server that accepts the request and never answers would otherwise hold the background task for ever.
        $client = \core\di::get(\core\http_client::class);
        \core\di::set(\core\http_client::class, new \core\http_client(['timeout' => self::MAX_SECONDS]));
        try {
            $response = self::manager()->process_action($action);
            $error = $response->get_success() ? null : $response->get_errormessage();
        } catch (\Exception $e) {
            $error = $e->getMessage();
        } finally {
            \core\di::set(\core\http_client::class, $client);
        }
        if ($error !== null) {
            $this->failures++;
            debugging('local_oercourses: AI action failed: ' . $error, DEBUG_DEVELOPER);
            return null;
        }
        $this->failures = 0;
        $text = trim((string)($response->get_response_data()['generatedcontent'] ?? ''));
        return $text === '' ? null : $text;
    }

    /**
     * Introduction for a section that combines modules from different sources.
     *
     * @param string $sectiontitle Section title
     * @param array $modules List of ['title' => string, 'source' => record, 'path' => string, 'sha' => string], and
     *                       'assignment' => true for files that hold solutions, which are not linked
     * @return string|null HTML for the section summary
     */
    public function bridge_summary(string $sectiontitle, array $modules): ?string {
        $list = implode("\n", array_map(fn($m) => '- ' . $m['title'] . ' (' . $m['source']->name . ')', $modules));
        $text = $this->generate(get_string('aipromptbridge', 'local_oercourses', (object)[
            'section' => $sectiontitle, 'modules' => $list]));
        if ($text === null) {
            return null;
        }
        $sources = [];
        foreach ($modules as $module) {
            $sources[] = \html_writer::link(
                empty($module['assignment']) ? attribution::blob_url($module['source'], $module['sha'], $module['path'])
                    : $module['source']->repourl,
                s($module['title'])
            ) . ' (' . s($module['source']->licensespdx) . ')';
        }
        return self::wrap(
            \html_writer::tag('p', s(\core_text::substr(markdown_renderer::strip_html($text), 0, 1500))),
            implode(', ', $sources)
        );
    }

    /**
     * Draft conceptual multiple-choice questions for one module, imported into their own category.
     *
     * @param \stdClass $course Course
     * @param string $title Module title
     * @param string $markdown Module text
     * @param string $footer Attribution of the module
     * @return int Number of questions imported
     */
    public function questions(\stdClass $course, string $title, string $markdown, string $footer): int {
        $text = $this->generate(get_string('aipromptquestions', 'local_oercourses', (object)[
            'title' => $title, 'text' => \core_text::substr($markdown, 0, self::MAX_EXCERPT)]));
        $items = $text === null ? [] : self::parse_questions($text);
        if (!$items) {
            return 0;
        }
        $xml = '';
        foreach ($items as $i => $item) {
            $answers = '';
            foreach ($item['options'] as $n => $option) {
                $answers .= '<answer fraction="' . ($n === $item['correct'] ? '100' : '0') . '" format="html"><text>' .
                    '<![CDATA[<p>' . s($option) . '</p>]]></text></answer>';
            }
            $xml .= '<question type="multichoice"><name><text>' . s(get_string('aiquestionname', 'local_oercourses', $i + 1)) .
                '</text></name><questiontext format="html"><text><![CDATA[<p>' . s($item['question']) . '</p>]]></text>' .
                '</questiontext><generalfeedback format="html"><text><![CDATA[' .
                str_replace(']]>', '', self::wrap('', $footer)) . ']]></text></generalfeedback>' .
                '<defaultgrade>1</defaultgrade><penalty>0.3333333</penalty><hidden>0</hidden><single>true</single>' .
                '<shuffleanswers>true</shuffleanswers><answernumbering>abc</answernumbering>' . $answers . '</question>';
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n<quiz>" . $xml . "</quiz>\n";
        $category = question_bank_builder::create_category(
            question_bank_builder::bank_context($course),
            get_string('aiquestionscategory', 'local_oercourses', $title)
        );
        return question_bank_builder::import($xml, $category, $course);
    }

    /**
     * Reads the questions from the provider's answer; anything that is not a well-formed item is dropped.
     *
     * @param string $text Generated text, expected to hold a JSON array
     * @return array<int, array{question: string, options: string[], correct: int}>
     */
    public static function parse_questions(string $text): array {
        if (!preg_match('/\[[\s\S]*\]/', $text, $m)) {
            return [];
        }
        $data = json_decode($m[0], true);
        if (!is_array($data)) {
            return [];
        }
        $items = [];
        foreach (array_slice($data, 0, 10) as $item) {
            $options = array_values(array_filter(array_map(
                fn($o) => is_scalar($o) ? trim((string)$o) : '',
                (array)($item['options'] ?? [])
            ), 'strlen'));
            $correct = $item['correct'] ?? null;
            $question = is_string($item['question'] ?? null) ? trim($item['question']) : '';
            if ($question === '' || count($options) !== 4 || !is_int($correct) || $correct < 0 || $correct > 3) {
                continue;
            }
            $items[] = ['question' => \core_text::substr($question, 0, 1000),
                'options' => array_map(fn($o) => \core_text::substr($o, 0, 255), $options), 'correct' => $correct];
        }
        return $items;
    }

    /**
     * Marks AI-assisted content and keeps the attribution of its material.
     *
     * @param string $html Content
     * @param string $sources Attribution HTML
     * @return string
     */
    public static function wrap(string $html, string $sources): string {
        return \html_writer::div(
            $html . \html_writer::tag('p', get_string('aigeneratednote', 'local_oercourses', $sources), ['class' => 'small']),
            'local-oercourses-ai'
        );
    }
}
