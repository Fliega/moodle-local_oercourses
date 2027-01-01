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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Behat steps and page resolvers for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_oercourses extends behat_base {
    /**
     * Resolves pages with an identifier: "Updates" takes a course short name.
     *
     * @param string $type Page type
     * @param string $identifier Identifier
     * @return moodle_url
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        switch (strtolower($type)) {
            case 'updates':
                return new moodle_url('/local/oercourses/updates.php', ['id' => $this->get_course_id($identifier)]);
            default:
                throw new Exception('Unrecognised local_oercourses page type "' . $type . '."');
        }
    }

    /**
     * Points the Python runner to a stand-in for Pyodide that reports what code in its frame can reach.
     *
     * @Given /^the OER Python runner uses the test interpreter$/
     */
    public function the_oer_python_runner_uses_the_test_interpreter(): void {
        global $CFG;
        set_config('enablerunner', 1, 'local_oercourses');
        set_config('pyodideurl', $CFG->wwwroot . '/local/oercourses/tests/fixtures/pyodide/', 'local_oercourses');
    }

    /**
     * Ends all sessions of a person, as after a long break.
     *
     * @Given /^the session of "(?P<username>[^"]+)" ends for the OER course builder$/
     * @param string $username User name
     */
    public function the_session_of_ends_for_the_oer_course_builder(string $username): void {
        global $DB;
        \core\session\manager::destroy_user_sessions($DB->get_field('user', 'id', ['username' => $username], MUST_EXIST));
    }

    /**
     * Asks for a page in the background, because a page with an error message ends a scenario.
     *
     * @Then /^the page "(?P<path>[^"]+)" of the OER course generator is refused$/
     * @param string $path Path below the plugin
     */
    public function the_page_of_the_oer_course_generator_is_refused(string $path): void {
        $url = json_encode((new moodle_url('/local/oercourses/' . $path))->out(false));
        $content = (string)$this->evaluate_script("(() => {
            const request = new XMLHttpRequest();
            request.open('GET', {$url}, false);
            request.send();
            return request.responseText;
        })()");
        $refusals = [get_string('accessdenied', 'admin'), 'nopermissions', 'do not currently have permissions', 'not enrolled',
            'Log in to the site'];
        foreach ($refusals as $text) {
            if (str_contains($content, $text)) {
                return;
            }
        }
        throw new \Behat\Mink\Exception\ExpectationException("The page {$path} is open.", $this->getSession());
    }

    /**
     * Opens the current page once more, as people do who work with several tabs.
     *
     * @When /^I open the same OER page in a second tab$/
     */
    public function i_open_the_same_oer_page_in_a_second_tab(): void {
        $this->execute_script("window.open(window.location.href, 'oersecond');");
        $this->execute('behat_general::switch_to_window', ['oersecond']);
    }

    /**
     * Presses Run and then Stop in one step, because Behat waits after each step until no code runs any more.
     *
     * @When /^I run the Python code and stop it after two seconds$/
     */
    public function i_run_the_python_code_and_stop_it_after_two_seconds(): void {
        $this->execute_script("
            document.querySelector('[data-action=\"run\"]').click();
            window.setTimeout(() => document.querySelector('[data-action=\"stop\"]').click(), 2000);
        ");
    }
}
