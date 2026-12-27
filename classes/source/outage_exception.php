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

namespace local_oercourses\source;

/**
 * GitHub did not answer or answered with a server error: the same request may work later.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class outage_exception extends \moodle_exception {
    /**
     * Constructor.
     *
     * @param string $reason What went wrong, or an empty text while no requests are sent after repeated failures
     * @param bool $slow The server was sending, but did not finish in time, as with a large file on a slow line
     */
    public function __construct(
        string $reason = '',
        /** @var bool The server was sending, but did not finish in time. */
        public readonly bool $slow = false
    ) {
        $reason === ''
            ? parent::__construct('erroroutage', 'local_oercourses')
            : parent::__construct('errorupstream', 'local_oercourses', '', $reason);
    }
}
