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

namespace local_oercourses\reportbuilder\local\systemreports;

use core_reportbuilder\local\report\action;
use core_reportbuilder\system_report;
use lang_string;
use local_oercourses\reportbuilder\local\entities\source;
use local_oercourses\source\license_gatekeeper;
use moodle_url;
use pix_icon;
use stdClass;

/**
 * System report listing the sources of the registry, with management actions.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sources extends system_report {
    /**
     * Sets up the report.
     */
    protected function initialise(): void {
        $entity = new source();
        $alias = $entity->get_table_alias('local_oercourses_sources');

        $this->set_main_table('local_oercourses_sources', $alias);
        $this->add_entity($entity);
        $this->add_base_fields("{$alias}.id, {$alias}.enabled, {$alias}.licensestatus, {$alias}.licensespdx");

        $this->add_columns_from_entities([
            'source:name',
            'source:repository',
            'source:branch',
            'source:licensespdx',
            'source:licensestatus',
            'source:licensecheckedat',
            'source:enabled',
        ]);
        $this->add_filters_from_entities([
            'source:name',
            'source:repository',
            'source:subjecttags',
            'source:licensespdx',
            'source:licensestatus',
            'source:isverified',
            'source:enabled',
            'source:licensecheckedat',
        ]);
        $this->set_initial_sort_column('source:name', SORT_ASC);
        $this->add_actions();
        $this->set_downloadable(true, get_string('registry', 'local_oercourses'));
    }

    /**
     * Only registry managers can see the report.
     *
     * @return bool
     */
    protected function can_view(): bool {
        return has_capability('local/oercourses:managesources', \context_system::instance());
    }

    /**
     * Greys out disabled sources.
     *
     * @param stdClass $row Row
     * @return string
     */
    public function get_row_class(stdClass $row): string {
        return empty($row->enabled) ? 'dimmed_text' : '';
    }

    /**
     * Adds the row actions.
     */
    protected function add_actions(): void {
        $url = fn(string $action): moodle_url => new moodle_url(
            '/local/oercourses/sources.php',
            ['action' => $action, 'id' => ':id', 'sesskey' => sesskey()]
        );

        $this->add_action(new action(
            new moodle_url('/local/oercourses/edit.php', ['id' => ':id']),
            new pix_icon('t/edit', ''),
            [],
            false,
            new lang_string('edit')
        ));

        $this->add_action(new action(
            $url('verify'),
            new pix_icon('i/reload', ''),
            [],
            false,
            new lang_string('verifynow', 'local_oercourses')
        ));

        $this->add_action((new action(
            $url('approve'),
            new pix_icon('t/approve', ''),
            [],
            false,
            new lang_string('approvelicense', 'local_oercourses')
        ))->add_callback(static fn(stdClass $row): bool => $row->licensestatus === license_gatekeeper::STATUS_REVIEW &&
            license_gatekeeper::can_be_approved($row->licensespdx)));

        $this->add_action((new action(
            $url('disable'),
            new pix_icon('t/hide', ''),
            [],
            false,
            new lang_string('disable')
        ))->add_callback(static fn(stdClass $row): bool => !empty($row->enabled)));

        $this->add_action((new action(
            $url('enable'),
            new pix_icon('t/show', ''),
            [],
            false,
            new lang_string('enable')
        ))->add_callback(static fn(stdClass $row): bool => empty($row->enabled)));

        $this->add_action(new action(
            new moodle_url('/local/oercourses/history.php', ['id' => ':id']),
            new pix_icon('i/log', ''),
            [],
            false,
            new lang_string('auditlog', 'local_oercourses')
        ));

        $this->add_action_divider();

        $this->add_action(new action(
            new moodle_url('/local/oercourses/sources.php', ['action' => 'delete', 'id' => ':id']),
            new pix_icon('t/delete', ''),
            ['class' => 'text-danger'],
            false,
            new lang_string('delete')
        ));
    }
}
