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

namespace local_oercourses;

/**
 * Small shared helpers.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class helper {
    /**
     * Whether the plugin is switched on in the site settings.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return (bool)get_config('local_oercourses', 'enabled');
    }

    /** @var string[] Governance switches shown on the registry page, in display order. */
    public const POLICY_SETTINGS = ['allowcustomrepos', 'requiredisclaimer'];

    /**
     * Returns the governance policy.
     *
     * @return array<string, bool> Setting name => value
     */
    public static function policy(): array {
        $policy = [];
        foreach (self::POLICY_SETTINGS as $name) {
            $policy[$name] = (bool)get_config('local_oercourses', $name);
        }
        return $policy;
    }

    /**
     * Saves the governance policy from the registry page.
     *
     * Each change is written to the config changes report like a change on the settings page, and one event is
     * fired for the whole save.
     *
     * @param array $values Setting name => new value; unknown names are ignored
     * @return string[] Names of the settings that changed
     */
    public static function save_policy(array $values): array {
        $changed = [];
        foreach (self::policy() as $name => $current) {
            if (!array_key_exists($name, $values) || (bool)$values[$name] === $current) {
                continue;
            }
            $new = $values[$name] ? '1' : '0';
            add_to_config_log($name, $current ? '1' : '0', $new, 'local_oercourses');
            set_config($name, $new, 'local_oercourses');
            $changed[] = $name;
        }
        if ($changed) {
            $actor = self::actor();
            \local_oercourses\event\policy_updated::create([
                'context' => \context_system::instance(),
                'userid' => $actor,
                'other' => ['changed' => $changed, 'automatic' => $actor === 0],
            ])->trigger();
        }
        return $changed;
    }

    /**
     * Returns the user to record as the author of a change.
     *
     * Cron, ad hoc tasks and CLI scripts run as the admin account, so using $USER there would attribute automatic
     * changes to a person. Those changes are recorded with user id 0. PHPUnit also runs as CLI, but its tests need
     * real user ids, so it is excluded from the CLI rule.
     *
     * @return int
     */
    public static function actor(): int {
        global $USER;

        $cli = CLI_SCRIPT && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST);
        if ($cli || !isloggedin() || isguestuser()) {
            return 0;
        }
        return (int)$USER->id;
    }

    /**
     * Cleans a name typed by a person, such as the name of a course, as Moodle does it for names.
     *
     * Moodle cuts a name off at a "<" that has no space behind it, so "p<0.05" gets one. Complete tags are left to Moodle.
     *
     * @param string $name Name
     * @return string
     */
    public static function name(string $name): string {
        return trim(clean_param(preg_replace('~<(?!\s|/?[a-z][^<>]*>)~i', '< ', $name), PARAM_TEXT));
    }

    /**
     * Plain text of a value that was escaped for HTML, for templates and messages that need it unescaped.
     *
     * @param string $html Escaped text, such as the result of format_string()
     * @return string
     */
    public static function plain(string $html): string {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
