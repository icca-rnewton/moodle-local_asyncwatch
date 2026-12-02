<?php
/**
 * Event observers for local_asyncwatch.
 *
 * @package    local_asyncwatch
 * @copyright 2026 Inns of Court College of Advocacy (Part of COIC)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_asyncwatch;

defined('MOODLE_INTERNAL') || die();

class observer {

    /**
     * When an activity is deleted, remove it from any part that includes it.
     *
     * Deletion is permanent: an activity restored from the recycle bin comes
     * back with a new id, so the old entry could never match anything again
     * and would only make the part impossible to complete (external review,
     * Nov 2026). Course module ids are unique site-wide, so matching on the
     * id alone is safe.
     *
     * Activities that only have completion turned OFF are deliberately left
     * in their parts: that change is reversible and often temporary. They
     * are ignored by the progress calculation and highlighted on the report
     * instead (see helper::get_trackable_cmids() and
     * helper::render_untracked_notice()), so staff decide what to do.
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event): void {
        global $DB;
        $DB->delete_records('asyncwatch_part_activities', ['cmid' => (int)$event->objectid]);
    }

    /**
     * When a course is deleted, remove everything AsyncWatch holds for it.
     *
     * Deleting a course removes its activities without triggering
     * course_module_deleted, so the observer above never runs for them.
     * Without this, the course's parts were left behind with no
     * activities, and cross-course rules spanning the course went wrong
     * (external review, Dec 2026). Course rules on the course are removed
     * too, so the scheduled task no longer fails on them every run.
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        helper::delete_course_data((int)$event->objectid);
    }
}