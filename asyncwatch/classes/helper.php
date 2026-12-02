<?php
/**
 * Core helper: data access and progress calculation.
 *
 * @package    local_asyncwatch
 * @copyright 2026 Inns of Court College of Advocacy (Part of COIC)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_asyncwatch;

defined('MOODLE_INTERNAL') || die();

/**
 * Central helper class for AsyncWatch operations.
 */
class helper {

    // -------------------------------------------------------------------------
    // PARTS
    // -------------------------------------------------------------------------

    /**
     * Return all parts for a course, ordered by sortorder.
     *
     * @param int $courseid
     * @return array of stdClass records
     */
    /**
     * The standard user field list used everywhere this plugin loads
     * enrolled users — includes phonetic/alternate name fields so
     * fullname() doesn't throw a debugging() notice on every call when
     * debug mode is on (see project conventions).
     */
    private const LEARNER_FIELDS =
        'u.id, u.firstname, u.lastname, u.email, u.lastaccess, u.lang, u.timezone, '
        . 'u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename';

    /**
     * Learners actually being tracked for deadline compliance in a course:
     * enrolled, active (not suspended), and excluding anyone who holds a
     * role that can manage AsyncWatch itself in this context (teachers,
     * managers — by default whoever has local/asyncwatch:manage here).
     * Using that capability rather than a hardcoded role shortname list
     * means this stays in sync automatically if the capability's default
     * role set is ever changed.
     *
     * @return array [userid => stdClass{id, firstname, lastname, email, lastaccess, ...}]
     */
    public static function get_active_learners(\context $context): array {
        global $CFG, $DB;
        $enrolled = get_enrolled_users($context, '', 0, self::LEARNER_FIELDS, 'u.lastname ASC, u.firstname ASC', 0, 0, true);
        $staff    = get_users_by_capability($context, 'local/asyncwatch:manage', 'u.id');
        $learners = array_diff_key($enrolled, $staff);

        // Only track people holding one of the site's gradebook roles
        // (Site administration > Grades > General settings — normally just
        // Student), in this course or a parent context. Excluding only the
        // manage capability left non-editing Teachers tracked as learners:
        // they got "Behind" emails and appeared in staff reports (external
        // review, Nov 2026). This is Moodle's own definition of who is
        // graded, so any staff role is left out without listing it here.
        $roleids = array_filter(array_map('intval', explode(',', (string)($CFG->gradebookroles ?? ''))));
        if (empty($roleids) || empty($learners)) {
            // No gradebook roles configured: nobody is graded, so nobody is
            // tracked, rather than falling back to tracking staff.
            return [];
        }
        list($rolesql, $roleparams) = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'gbr');
        list($ctxsql, $ctxparams)   = $DB->get_in_or_equal($context->get_parent_context_ids(true), SQL_PARAMS_NAMED, 'ctx');
        $graded = $DB->get_fieldset_sql(
            "SELECT DISTINCT ra.userid FROM {role_assignments} ra
              WHERE ra.roleid $rolesql AND ra.contextid $ctxsql",
            $roleparams + $ctxparams
        );
        return array_intersect_key($learners, array_flip(array_map('intval', $graded)));
    }

    public static function get_parts(int $courseid): array {
        global $DB;
        return $DB->get_records('asyncwatch_parts', ['courseid' => $courseid], 'sortorder ASC');
    }

    /**
     * Return a single part record.
     */
    public static function get_part(int $partid): \stdClass {
        global $DB;
        return $DB->get_record('asyncwatch_parts', ['id' => $partid], '*', MUST_EXIST);
    }

    // -------------------------------------------------------------------------
    // WHO CHANGED WHAT
    // -------------------------------------------------------------------------

    /**
     * Record who created / last changed a part or rule. Only for the tables
     * with createdby and usermodified columns (parts, course rules,
     * cross-course rules). 0 when nobody is logged in, e.g. a CLI script.
     */
    private static function stamp(\stdClass $data, bool $isnew): void {
        global $USER;
        $userid = (int)($USER->id ?? 0);
        $data->usermodified = $userid;
        if ($isnew) {
            $data->createdby = $userid;
        }
    }

    /**
     * Write an AsyncWatch change to Moodle's standard log (Site
     * administration > Reports > Logs), so there is a full history of who
     * created, changed or deleted each part, rule and override.
     *
     * @param string $action created | updated | deleted
     */
    private static function log_change(string $action, string $itemtype, int $itemid,
            string $name, \context $context): void {
        $class = '\\local_asyncwatch\\event\\item_' . $action;
        $class::for_item($itemtype, $itemid, $name, $context)->trigger();
    }

    /**
     * log_change() for an override, named after its rule and its group or
     * cohort, e.g. "Civil Unit 1: Rule 1, group Evening". Reads the override
     * itself, so for a delete call it before the row is removed.
     *
     * @param string $itemtype rule_override | rule_cohort_override | global_rule_override
     */
    private static function log_override_change(string $action, string $itemtype, int $overrideid): void {
        global $DB;
        $tables = [
            'rule_override'        => ['asyncwatch_rule_overrides', 'asyncwatch_rules', 'groupid'],
            'rule_cohort_override' => ['asyncwatch_rule_cohort_overrides', 'asyncwatch_rules', 'cohortid'],
            'global_rule_override' => ['asyncwatch_global_rule_overrides', 'asyncwatch_global_rules', 'cohortid'],
        ];
        list($table, $ruletable, $targetcol) = $tables[$itemtype];
        $override = $DB->get_record($table, ['id' => $overrideid]);
        if (!$override) {
            return;
        }
        $rule = $DB->get_record($ruletable, ['id' => $override->ruleid]);
        if (!$rule) {
            return;
        }
        $targetid = (int)$override->$targetcol;
        if ($targetcol === 'groupid') {
            $target = $DB->get_field('groups', 'name', ['id' => $targetid]);
            $a = (object)['rule' => $rule->name, 'target' => $target !== false ? $target : $targetid];
            $name = get_string('override_label_group', 'local_asyncwatch', $a);
        } else {
            $target = $DB->get_field('cohort', 'name', ['id' => $targetid]);
            $a = (object)['rule' => $rule->name, 'target' => $target !== false ? $target : $targetid];
            $name = get_string('override_label_cohort', 'local_asyncwatch', $a);
        }
        $context = isset($rule->courseid)
            ? self::course_or_system_context((int)$rule->courseid)
            : \context_system::instance();
        self::log_change($action, $itemtype, $overrideid, $name, $context);
    }

    /**
     * The course's context, or the system context if the course has gone.
     */
    private static function course_or_system_context(int $courseid): \context {
        return \context_course::instance($courseid, IGNORE_MISSING) ?: \context_system::instance();
    }

    /**
     * Full names of everyone who created or last changed these records,
     * loaded in one query. userid => name.
     *
     * @param \stdClass[] $records Parts or rules, with createdby / usermodified
     */
    public static function get_audit_names(array $records): array {
        global $DB;
        $ids = [];
        foreach ($records as $r) {
            foreach (['createdby', 'usermodified'] as $col) {
                if (!empty($r->$col)) {
                    $ids[(int)$r->$col] = true;
                }
            }
        }
        if (empty($ids)) {
            return [];
        }
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $names = [];
        foreach ($DB->get_records_list('user', 'id', array_keys($ids), '', $fields) as $u) {
            $names[(int)$u->id] = fullname($u);
        }
        return $names;
    }

    /**
     * The "Created / edited" cell for the Parts, Rules and cross-course
     * rules tables. Items made before this was recorded show the date only.
     *
     * @param array $names From get_audit_names()
     */
    public static function format_audit_cell(\stdClass $record, array $names): string {
        $fmt = get_string('strftimedatetimeshort', 'langconfig');
        $who = function(int $userid) use ($names): ?string {
            return $userid && isset($names[$userid]) ? $names[$userid] : null;
        };

        $created = (int)($record->timecreated ?? 0);
        $by      = $who((int)($record->createdby ?? 0));
        $line1   = $by !== null
            ? get_string('audit_created', 'local_asyncwatch', (object)['name' => $by, 'date' => userdate($created, $fmt)])
            : get_string('audit_created_unknown', 'local_asyncwatch', userdate($created, $fmt));
        $html = \html_writer::div(s($line1));

        $modified = (int)($record->timemodified ?? 0);
        if ($modified > $created) {
            $editor = $who((int)($record->usermodified ?? 0));
            $line2  = $editor !== null
                ? get_string('audit_edited', 'local_asyncwatch', (object)['name' => $editor, 'date' => userdate($modified, $fmt)])
                : get_string('audit_edited_unknown', 'local_asyncwatch', userdate($modified, $fmt));
            $html .= \html_writer::div(s($line2), 'text-muted');
        }
        return \html_writer::div($html, 'small');
    }

    /**
     * Save (insert or update) a part.
     *
     * @param stdClass $data  Must have courseid, name, sortorder. Optional id for update.
     * @return int  The part id.
     */
    public static function save_part(\stdClass $data): int {
        global $DB;
        $now   = time();
        $isnew = empty($data->id);
        self::stamp($data, $isnew);
        if (!$isnew) {
            $data->timemodified = $now;
            $DB->update_record('asyncwatch_parts', $data);
            $id = (int)$data->id;
        } else {
            $data->timecreated  = $now;
            $data->timemodified = $now;
            $id = (int)$DB->insert_record('asyncwatch_parts', $data);
        }
        $part = $DB->get_record('asyncwatch_parts', ['id' => $id], 'id, courseid, name');
        if ($part) {
            self::log_change($isnew ? 'created' : 'updated', 'part', $id,
                $part->name, self::course_or_system_context((int)$part->courseid));
        }
        return $id;
    }

    /**
     * Delete a part and all its activity assignments.
     */
    public static function delete_part(int $partid): void {
        global $DB;
        $part = $DB->get_record('asyncwatch_parts', ['id' => $partid], 'id, courseid, name');
        $DB->delete_records('asyncwatch_part_activities', ['partid' => $partid]);
        $DB->delete_records('asyncwatch_parts', ['id' => $partid]);
        if ($part) {
            self::log_change('deleted', 'part', $partid, $part->name,
                self::course_or_system_context((int)$part->courseid));
        }
    }

    // -------------------------------------------------------------------------
    // ACTIVITIES WITHIN PARTS
    // -------------------------------------------------------------------------

    /**
     * Return all cm ids assigned to a part.
     *
     * @param int $partid
     * @return int[]
     */
    public static function get_part_cmids(int $partid): array {
        global $DB;
        $rows = $DB->get_records('asyncwatch_part_activities', ['partid' => $partid], '', 'cmid');
        return array_map('intval', array_keys($rows));
    }

    /**
     * Replace all activity assignments for a part.
     *
     * @param int   $partid
     * @param int[] $cmids
     */
    public static function set_part_activities(int $partid, array $cmids): void {
        global $DB;
        $DB->delete_records('asyncwatch_part_activities', ['partid' => $partid]);
        foreach (array_unique($cmids) as $cmid) {
            $row = (object)['partid' => $partid, 'cmid' => (int)$cmid];
            $DB->insert_record('asyncwatch_part_activities', $row);
        }
    }

    // -------------------------------------------------------------------------
    // RULES
    // -------------------------------------------------------------------------

    /**
     * Return all rules for a course.
     */
    public static function get_rules(int $courseid): array {
        global $DB;
        return $DB->get_records('asyncwatch_rules', ['courseid' => $courseid], 'deadline ASC');
    }

    /**
     * Save (insert or update) a rule.
     */
    public static function save_rule(\stdClass $data): int {
        global $DB;
        $now   = time();
        $isnew = empty($data->id);
        self::stamp($data, $isnew);
        if (!$isnew) {
            $data->timemodified = $now;
            $DB->update_record('asyncwatch_rules', $data);
            $id = (int)$data->id;
        } else {
            $data->timecreated  = $now;
            $data->timemodified = $now;
            $id = (int)$DB->insert_record('asyncwatch_rules', $data);
        }
        $rule = $DB->get_record('asyncwatch_rules', ['id' => $id], 'id, courseid, name');
        if ($rule) {
            self::log_change($isnew ? 'created' : 'updated', 'rule', $id,
                $rule->name, self::course_or_system_context((int)$rule->courseid));
        }
        return $id;
    }

    /**
     * Delete a rule and its notification log.
     */
    public static function delete_rule(int $ruleid): void {
        global $DB;
        $rule = $DB->get_record('asyncwatch_rules', ['id' => $ruleid], 'id, courseid, name');
        if ($rule) {
            // Logged first, while the rule still exists to name. Its
            // overrides go with it and aren't logged one by one.
            self::log_change('deleted', 'rule', $ruleid, $rule->name,
                self::course_or_system_context((int)$rule->courseid));
        }
        $DB->delete_records('asyncwatch_notifications',         ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_rule_restrict_groups',  ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_rule_restrict_cohorts', ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_rule_overrides',        ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_rule_cohort_overrides', ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_rule_extra_recipients', ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_rules',                 ['id'     => $ruleid]);
    }

    // -------------------------------------------------------------------------
    // PROGRESS CALCULATION
    // -------------------------------------------------------------------------

    /**
     * Completion states that count as "done" for a part: Moodle's
     * COMPLETION_COMPLETE (1) and COMPLETION_COMPLETE_PASS (2). Literal
     * values so this works without completionlib loaded (e.g. in cron).
     *
     * COMPLETION_COMPLETE_FAIL (3) and COMPLETION_COMPLETE_FAIL_HIDDEN (4)
     * mean the activity's own completion conditions were NOT met (it
     * required a passing grade and the learner failed). Moodle's course
     * completion treats those as not done, so this plugin does too.
     * Previously ">= 1" counted them as done — fixed following external
     * review (Nov 2026).
     */
    public const DONE_COMPLETION_STATES = [1, 2];

    /**
     * True if a course_modules_completion.completionstate counts as done.
     */
    public static function is_completion_done(int $state): bool {
        return in_array($state, self::DONE_COMPLETION_STATES, true);
    }

    /**
     * Activities in this course that can count towards a part right now:
     * they still exist (not deleted or being deleted) and have completion
     * tracking turned on. Returns cmid => true.
     *
     * Parts are only ever built from tracked activities, but nothing stops
     * an activity being deleted or having completion switched off later.
     * Such an activity can never be completed, so a part containing it
     * could never be done and the whole course would go Behind at the
     * deadline (external review, Nov 2026). Progress calculations ignore
     * those activities instead, and the report highlights them (see
     * get_untracked_part_activities()) so staff can decide what to do.
     */
    public static function get_trackable_cmids(int $courseid): array {
        global $DB;
        $ids = $DB->get_fieldset_sql(
            "SELECT id FROM {course_modules}
              WHERE course = ? AND completion <> 0 AND deletioninprogress = 0",
            [$courseid]
        );
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Whether a part is done for one learner. Deleted / untracked
     * activities are ignored; a part left with nothing to track counts as
     * done for everyone, so it can never wrongly hold a learner back.
     *
     * @param int[] $cmids The part's activities
     * @param array $trackable cmid => true, from get_trackable_cmids()
     * @param array $user_done cmid => true for activities this learner has done
     */
    public static function part_is_done(array $cmids, array $trackable, array $user_done): bool {
        foreach ($cmids as $cmid) {
            if (!empty($trackable[$cmid]) && empty($user_done[$cmid])) {
                return false;
            }
        }
        return true;
    }

    /**
     * When a learner completed a part: the latest completion time among
     * its tracked activities, i.e. when they finished the last one. Only
     * meaningful for a part that is done (see part_is_done()).
     *
     * Taken from Moodle's course_modules_completion.timemodified, which
     * records the last change to an activity's completion: a regrade, a
     * teacher override or a reset moves it. Null when the part has no
     * tracked activities left, so there is no completion to date.
     *
     * @param int[] $cmids The part's activities
     * @param array $trackable cmid => true, from get_trackable_cmids()
     * @param array $user_times cmid => timestamp for activities this learner has done
     */
    public static function part_completed_time(array $cmids, array $trackable, array $user_times): ?int {
        $latest = null;
        foreach ($cmids as $cmid) {
            if (!empty($trackable[$cmid]) && isset($user_times[$cmid])) {
                $latest = max($latest ?? 0, (int)$user_times[$cmid]);
            }
        }
        return $latest;
    }

    /**
     * When a learner met a rule: the moment their completed parts first
     * reached $required, i.e. the completion time of the $required-th
     * part they finished. For tiebreaking learners who met the same rule.
     *
     * @param array $parts_done partid => bool
     * @param array $part_times partid => ?int, from part_completed_time()
     * @return array ['met' => bool, 'time' => ?int] — time is null when the
     *               rule isn't met, or when it was met by a part with no
     *               date (one left with no tracked activities)
     */
    public static function rule_met_time(array $parts_done, array $part_times, int $required): array {
        $times = [];
        foreach ($parts_done as $partid => $isdone) {
            if ($isdone) {
                // A part with no date counts from the start, so it sorts first.
                $times[] = $part_times[$partid] ?? -1;
            }
        }
        if ($required < 1 || count($times) < $required) {
            return ['met' => false, 'time' => null];
        }
        sort($times);
        $t = $times[$required - 1];
        return ['met' => true, 'time' => $t > 0 ? $t : null];
    }

    /**
     * A completion time for the reports and CSVs, sortable as text.
     */
    public static function format_completed_time(?int $time): string {
        return $time ? userdate($time, '%Y-%m-%d %H:%M') : '';
    }

    /**
     * The "Rule met on" cell: the date, "Unknown" when met by a part with
     * no date, or blank when not met.
     */
    public static function format_met_cell(array $met): string {
        if (!$met['met']) {
            return '';
        }
        return $met['time'] ? self::format_completed_time($met['time'])
            : get_string('rule_met_unknown', 'local_asyncwatch');
    }

    /**
     * Per-part "completed on" cells for a cross-course CSV row: the date,
     * "Done (date unknown)", or blank when not done or not in this rule.
     *
     * @param int[] $partids Column order
     */
    private static function part_date_cells(\stdClass $row, array $partids): array {
        $cells = [];
        foreach ($partids as $partid) {
            if (empty($row->parts[$partid])) {
                $cells[] = '';
                continue;
            }
            $time = $row->part_times[$partid] ?? null;
            $cells[] = $time ? self::format_completed_time($time)
                : get_string('part_done_no_date', 'local_asyncwatch');
        }
        return $cells;
    }

    /**
     * The segmented progress bar with a hover list of parts and the date
     * each was completed. Shared by the course and cross-course reports;
     * needs parts_popup_assets() once on the page.
     *
     * @param array $partlabels partid => plain-text label, in display order
     * @param array $partsdone partid => bool
     * @param array $parttimes partid => ?int
     */
    public static function render_parts_bar(array $partlabels, array $partsdone, array $parttimes): string {
        $datefmt  = get_string('aw_datetimefmt', 'local_asyncwatch');
        $total    = count($partlabels);
        $done     = 0;
        $lines    = [];
        $segments = '';
        $seg_w    = round(100 / max(1, $total), 4);
        foreach ($partlabels as $partid => $label) {
            $isdone = !empty($partsdone[$partid]);
            $time   = $isdone ? ($parttimes[$partid] ?? null) : null;
            $lines[] = ($isdone ? '✓' : '✗') . ' ' . $label . ($time ? ' (' . userdate($time, $datefmt) . ')' : '');
            if ($isdone) {
                $done++;
            }
            $segments .= '<span style="display:inline-block;width:' . $seg_w . '%;height:100%;background:'
                . ($isdone ? '#28a745' : '#dee2e6') . ';border-right:1px solid #fff;"></span>';
        }
        // Each line escaped once here; the popup script sets textContent.
        return '<div class="aw-progress-bar"'
            . ' data-parts="' . s(implode('|', $lines)) . '"'
            . ' data-done="' . $done . '"'
            . ' style="position:relative;width:140px;height:22px;border-radius:4px;overflow:hidden;border:1px solid #ced4da;cursor:pointer;display:flex;">'
            . $segments
            . '<span style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:0.78em;font-weight:600;color:#333;line-height:1;text-shadow:0 0 3px #fff,0 0 3px #fff;">'
            . s($done . ' / ' . $total) . '</span>'
            . '</div>';
    }

    /**
     * Styles, container and script for the progress bars' hover popup.
     * Echo once per page that uses render_parts_bar().
     */
    public static function parts_popup_assets(): string {
        return '<style>
#aw-popup {
    position: fixed;
    z-index: 9999;
    background: #333;
    color: #fff;
    border-radius: 6px;
    padding: 8px 10px;
    font-size: 0.8em;
    max-width: 1000px;
    pointer-events: none;
    display: none;
    flex-wrap: wrap;
    gap: 4px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.3);
}
#aw-popup .aw-chip {
    display: inline-block;
    padding: 2px 6px;
    border-radius: 3px;
    white-space: nowrap;
    font-size: 0.9em;
}
#aw-popup .aw-chip.done   { background: #28a745; }
#aw-popup .aw-chip.notdone { background: #6c757d; }
</style>
<div id="aw-popup"></div>
<script>
(function() {
    var popup = document.getElementById("aw-popup");
    if (!popup) return;

    document.addEventListener("mouseover", function(e) {
        var bar = e.target.closest(".aw-progress-bar");
        if (!bar) return;
        var parts = bar.dataset.parts ? bar.dataset.parts.split("|") : [];
        if (!parts.length) return;

        popup.innerHTML = "";
        parts.forEach(function(p) {
            var done = p.indexOf("\u2713") === 0;
            var chip = document.createElement("span");
            chip.className = "aw-chip " + (done ? "done" : "notdone");
            chip.textContent = p;
            popup.appendChild(chip);
        });
        popup.style.display = "flex";
        positionPopup(e);
    });

    document.addEventListener("mousemove", function(e) {
        if (popup.style.display === "flex") positionPopup(e);
    });

    document.addEventListener("mouseout", function(e) {
        if (!e.target.closest(".aw-progress-bar")) {
            popup.style.display = "none";
        }
    });

    function positionPopup(e) {
        var pw = popup.offsetWidth  || 400;
        var ph = popup.offsetHeight || 40;
        // Centre horizontally on cursor, above it.
        var x = e.clientX - (pw / 2);
        var y = e.clientY - ph - 14;
        // Keep within viewport edges.
        if (x < 10) x = 10;
        if (x + pw > window.innerWidth - 10) x = window.innerWidth - pw - 10;
        // If not enough room above, show below cursor.
        if (y < 10) y = e.clientY + 14;
        popup.style.left = x + "px";
        popup.style.top  = y + "px";
    }
})();
</script>';
    }

    /**
     * Every activity in this course's parts that is being ignored because
     * it has been deleted, isn't in this course, or has completion turned
     * off. For the warning on the report pages. Ordered as the parts are.
     *
     * @return array of stdClass{partname, cmid, reason ('missing'|'nocompletion'), activityname (only when it still exists)}
     */
    public static function get_untracked_part_activities(int $courseid): array {
        global $DB;
        // pa.id first: get_records_sql keys on the first column.
        $rows = $DB->get_records_sql(
            "SELECT pa.id, pa.cmid, p.name AS partname, cm.id AS cmexists,
                    cm.completion, cm.deletioninprogress
               FROM {asyncwatch_part_activities} pa
               JOIN {asyncwatch_parts} p ON p.id = pa.partid
          LEFT JOIN {course_modules} cm ON cm.id = pa.cmid AND cm.course = p.courseid
              WHERE p.courseid = ?
           ORDER BY p.sortorder, p.id, pa.id",
            [$courseid]
        );
        $modinfo = null;
        $out = [];
        foreach ($rows as $r) {
            if (empty($r->cmexists) || !empty($r->deletioninprogress)) {
                $reason = 'missing';
            } else if ((int)$r->completion === 0) {
                $reason = 'nocompletion';
            } else {
                continue;
            }
            $name = null;
            if ($reason === 'nocompletion') {
                try {
                    $modinfo = $modinfo ?? get_fast_modinfo($courseid);
                    $name = $modinfo->get_cm((int)$r->cmid)->get_formatted_name();
                } catch (\Throwable $e) {
                    $name = null;
                }
            }
            $out[] = (object)['partname' => format_string($r->partname), 'cmid' => (int)$r->cmid,
                'reason' => $reason, 'activityname' => $name];
        }
        return $out;
    }

    /**
     * The report pages' warning listing ignored activities, or '' if none.
     *
     * @param string|null $coursename Shown as a heading (cross-course report), already formatted
     */
    public static function render_untracked_notice(int $courseid, ?string $coursename = null): string {
        global $OUTPUT;
        $items = self::get_untracked_part_activities($courseid);
        if (empty($items)) {
            return '';
        }
        $lines = [];
        foreach ($items as $it) {
            $a = (object)['part' => $it->partname, 'activity' => $it->activityname, 'cmid' => $it->cmid];
            $lines[] = \html_writer::tag('li', s(get_string('untracked_' . $it->reason, 'local_asyncwatch', $a)));
        }
        $partsurl = new \moodle_url('/local/asyncwatch/manage.php', ['courseid' => $courseid, 'tab' => 'parts']);
        $html = \html_writer::tag('strong', $coursename !== null
                ? get_string('untracked_heading_course', 'local_asyncwatch', $coursename)
                : get_string('untracked_heading', 'local_asyncwatch'))
            . \html_writer::tag('ul', implode('', $lines), ['class' => 'mb-2'])
            . \html_writer::tag('p', get_string('untracked_explain', 'local_asyncwatch'), ['class' => 'mb-1'])
            . \html_writer::link($partsurl, get_string('untracked_review', 'local_asyncwatch'));
        return $OUTPUT->notification($html, 'warning', false);
    }

    /**
     * Calculate how many parts a user has fully completed.
     *
     * A part is "complete" when ALL activities assigned to it have their
     * completion state = COMPLETION_COMPLETE (1) or COMPLETION_COMPLETE_PASS (2).
     *
     * @param int $courseid
     * @param int $userid
     * @return array  ['completed' => int, 'total' => int, 'parts' => [partid => bool]]
     */
    public static function get_user_progress(int $courseid, int $userid): array {
        global $DB;

        $parts = self::get_parts($courseid);
        $result = ['completed' => 0, 'total' => count($parts), 'parts' => []];

        if (empty($parts)) {
            return $result;
        }

        // Load all completion records for this user/course in one query.
        $sql = "SELECT cmc.coursemoduleid, cmc.completionstate
                  FROM {course_modules_completion} cmc
                  JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                 WHERE cm.course = :courseid
                   AND cmc.userid = :userid";
        $completions = $DB->get_records_sql($sql, ['courseid' => $courseid, 'userid' => $userid]);
        $done_cmids  = [];
        foreach ($completions as $c) {
            if (self::is_completion_done((int)$c->completionstate)) {
                $done_cmids[(int)$c->coursemoduleid] = true;
            }
        }

        $trackable = self::get_trackable_cmids($courseid);
        foreach ($parts as $part) {
            $cmids    = self::get_part_cmids((int)$part->id);
            $all_done = self::part_is_done($cmids, $trackable, $done_cmids);
            $result['parts'][$part->id] = $all_done;
            if ($all_done) {
                $result['completed']++;
            }
        }

        return $result;
    }

    /**
     * Bulk version of get_user_progress — loads progress for ALL users at once.
     * Returns [userid => ['completed'=>int, 'total'=>int, 'parts'=>[partid=>bool]]]
     *
     * Uses 3 queries total regardless of number of users.
     */
    public static function bulk_get_user_progress(int $courseid, array $userids): array {
        global $DB;

        $parts = self::get_parts($courseid);
        $total = count($parts);

        // Initialise result for all users.
        $results = [];
        foreach ($userids as $uid) {
            $results[$uid] = ['completed' => 0, 'total' => $total, 'parts' => [], 'part_times' => []];
            foreach ($parts as $part) {
                $results[$uid]['parts'][$part->id]      = false;
                $results[$uid]['part_times'][$part->id] = null;
            }
        }

        if (empty($parts) || empty($userids)) return $results;

        // Load all part→cmid mappings in one query.
        $part_ids = array_keys($parts);
        list($in_sql, $params) = $DB->get_in_or_equal($part_ids);
        $part_cmids = []; // [partid => [cmid, ...]]
        $rows = $DB->get_records_sql(
            "SELECT pa.id, pa.partid, pa.cmid FROM {asyncwatch_part_activities} pa WHERE pa.partid $in_sql",
            $params
        );
        foreach ($rows as $row) {
            $part_cmids[(int)$row->partid][] = (int)$row->cmid;
        }

        // Load all completion records for all users in one query.
        list($in_sql2, $params2) = $DB->get_in_or_equal($userids);
        $params2[] = $courseid;
        $comp_rows = $DB->get_records_sql(
            "SELECT cmc.id, cmc.userid, cmc.coursemoduleid, cmc.completionstate, cmc.timemodified
               FROM {course_modules_completion} cmc
               JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
              WHERE cmc.userid $in_sql2 AND cm.course = ?",
            $params2
        );

        // Build completion maps: [userid][cmid] => true, and when.
        $done       = [];
        $done_times = [];
        foreach ($comp_rows as $row) {
            if (self::is_completion_done((int)$row->completionstate)) {
                $done[(int)$row->userid][(int)$row->coursemoduleid]       = true;
                $done_times[(int)$row->userid][(int)$row->coursemoduleid] = (int)$row->timemodified;
            }
        }

        // Compute per-user per-part progress from memory. Deleted or
        // untracked activities are ignored — see get_trackable_cmids().
        $trackable = self::get_trackable_cmids($courseid);
        foreach ($userids as $uid) {
            $user_done = $done[$uid] ?? [];
            foreach ($parts as $part) {
                $cmids    = $part_cmids[$part->id] ?? [];
                $all_done = self::part_is_done($cmids, $trackable, $user_done);
                $results[$uid]['parts'][$part->id] = $all_done;
                if ($all_done) {
                    $results[$uid]['completed']++;
                    $results[$uid]['part_times'][$part->id] =
                        self::part_completed_time($cmids, $trackable, $done_times[$uid] ?? []);
                }
            }
        }

        return $results;
    }

    // -------------------------------------------------------------------------
    // ACTIVITY SELECTOR DATA
    // -------------------------------------------------------------------------

    /**
     * Return all course modules for a course, grouped by section, with
     * tracking-on/off flag and module type.
     *
     * @param int $courseid
     * @return array  Keyed by section number, each value an array of cm objects.
     */
    public static function get_course_activities_by_section(int $courseid): array {
        global $DB;
        $modinfo  = get_fast_modinfo($courseid);
        $all_secs = $modinfo->get_section_info_all();

        // Build instance → child section map for subsections.
        $inst_to_sec = [];
        $subsec_ids  = [];
        foreach ($all_secs as $sec) {
            if (($sec->component ?? '') === 'mod_subsection' && !empty($sec->itemid)) {
                $inst_to_sec[(int)$sec->itemid] = $sec;
                $subsec_ids[$sec->id] = true;
            }
        }

        // Get subsection cm instances keyed by cm id.
        $subsec_cms = [];
        if (!empty($subsec_ids)) {
            $rows = $DB->get_records_sql(
                "SELECT cm.id, cm.instance, cm.section as parent_sec_id, sub.name as subname
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'subsection'
                   JOIN {subsection} sub ON sub.id = cm.instance
                  WHERE cm.course = :courseid AND cm.deletioninprogress = 0",
                ['courseid' => $courseid]
            );
            foreach ($rows as $row) {
                $subsec_cms[$row->id] = $row;
            }
        }

        // Build sections_by_id for parent lookup.
        $sections_by_id = [];
        foreach ($all_secs as $sec) {
            $sections_by_id[$sec->id] = $sec;
        }

        // Build structured result:
        // [section_id => ['name'=>, 'section_num'=>, 'is_subsection'=>false,
        //                 'parent_id'=>null, 'activities'=>[],
        //                 'subsections'=> [sub_sec_id => ['name'=>,'activities'=>[]]]]]
        $sections = [];

        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->modname === 'subsection') continue; // container, not an activity
            if ($cm->modname === 'label')      continue;
            if (!$cm->uservisible && !$cm->is_visible_on_course_page()) continue;

            $sec_info = $sections_by_id[$cm->section] ?? null;
            if (!$sec_info || $sec_info->section == 0) continue;

            $activity = (object)[
                'cmid'             => (int)$cm->id,
                'name'             => $cm->name,
                'modname'          => $cm->modname,
                'tracking_enabled' => ($cm->completion != 0),
                'icon_url'         => $cm->get_icon_url()->out(false),
            ];

            if (isset($subsec_ids[$sec_info->id])) {
                // Activity is inside a subsection — find parent section.
                // Match via inst_to_sec: find the subsection cm whose child section = sec_info.
                $parent_sec_id = null;
                $subsec_name   = $sec_info->name ?: get_section_name($courseid, $sec_info->section);
                foreach ($subsec_cms as $scm) {
                    $child = $inst_to_sec[(int)$scm->instance] ?? null;
                    if ($child && $child->id === $sec_info->id) {
                        $parent_sec = $sections_by_id[$scm->parent_sec_id] ?? null;
                        if ($parent_sec) {
                            $parent_sec_id = $parent_sec->id;
                            $subsec_name   = $scm->subname ?: $subsec_name;
                        }
                        break;
                    }
                }

                if ($parent_sec_id) {
                    if (!isset($sections[$parent_sec_id])) {
                        $psec = $sections_by_id[$parent_sec_id];
                        $sections[$parent_sec_id] = [
                            'name'        => get_section_name($courseid, $psec->section),
                            'section_num' => $psec->section,
                            'activities'  => [],
                            'subsections' => [],
                        ];
                    }
                    if (!isset($sections[$parent_sec_id]['subsections'][$sec_info->id])) {
                        $sections[$parent_sec_id]['subsections'][$sec_info->id] = [
                            'name'       => $subsec_name,
                            'activities' => [],
                        ];
                    }
                    $sections[$parent_sec_id]['subsections'][$sec_info->id]['activities'][] = $activity;
                    continue;
                }
            }

            // Regular top-level section activity.
            if (!isset($sections[$sec_info->id])) {
                $sections[$sec_info->id] = [
                    'name'        => get_section_name($courseid, $sec_info->section),
                    'section_num' => $sec_info->section,
                    'activities'  => [],
                    'subsections' => [],
                ];
            }
            $sections[$sec_info->id]['activities'][] = $activity;
        }

        // Sort by section number.
        uasort($sections, fn($a, $b) => $a['section_num'] <=> $b['section_num']);

        return $sections;
    }

    // -------------------------------------------------------------------------
    // AUTO PARTS
    // -------------------------------------------------------------------------

    /**
     * Detect whether a course has any formal subsections (Moodle 4.4+).
     * Subsections are course modules with modname = 'subsection'.
     *
     * @param int $courseid
     * @return bool
     */
    public static function course_has_subsections(int $courseid): bool {
        global $DB;
        return $DB->record_exists_sql(
            "SELECT 1 FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :courseid AND m.name = 'subsection'",
            ['courseid' => $courseid]
        );
    }

    /**
     * Get all unique module types (modnames) used in a course,
     * only for activities that have completion tracking enabled.
     *
     * @param int $courseid
     * @return string[]  e.g. ['quiz', 'scorm', 'assign']
     */
    public static function get_tracked_modtypes(int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT m.name
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :courseid
                AND cm.completion != 0
                AND cm.deletioninprogress = 0
              ORDER BY m.name ASC",
            ['courseid' => $courseid]
        );
        return array_keys($rows);
    }

    /**
     * Build the candidate part list for auto-generation without saving anything.
     *
     * Returns an array of candidate parts, each with:
     *   - name         string   Proposed part name
     *   - cmids         int[]    Activity cm IDs to include
     *   - skipped_cmids int[]    Activity cm IDs excluded (tracking off)
     *   - section_id    int      Moodle section ID
     *   - type          string   'section' | 'subsection' | 'remainder'
     *   - skipped_count int      Activities excluded (tracking off / wrong type)
     *   - activities    array    [['cmid'=>, 'name'=>, 'modname'=>]] for included
     *   - skipped_acts  array    [['cmid'=>, 'name'=>, 'modname'=>]] for excluded
     *
     * @param int    $courseid
     * @param string $mode         'section' | 'subsection' | 'both'
     * @param int[]  $section_ids  Which section IDs to include (empty = all)
     * @param string[] $modtypes   Which mod types to include (empty = all tracked)
     * @return array
     */
    public static function build_auto_parts(
        int $courseid,
        string $mode,
        array $section_ids,
        array $subsection_ids,
        array $modtypes,
        bool $include_subsection_activities = true
    ): array {
        $modinfo  = get_fast_modinfo($courseid);
        $sections = $modinfo->get_section_info_all();
        $results  = [];

        // Build a map of subsection cmid → section_info for subsection mode.
        $subsection_modname = null;
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->modname === 'subsection') {
                $subsection_modname = 'subsection';
                break;
            }
        }

        foreach ($sections as $section) {
            // Skip section 0 (general/hidden area).
            if ($section->section == 0) continue;

            // Filter by selected sections if specified.
            if (!empty($section_ids) && !in_array((int)$section->id, $section_ids)) continue;

            $section_name = get_section_name($courseid, $section->section);

            if ($mode === 'section') {
                // Collect activities from this section.
                // If include_subsection_activities is true, also collect from child subsections.
                $candidate = self::collect_section_activities(
                    $modinfo, $section, $modtypes, false
                );
                if ($include_subsection_activities) {
                    // Also gather activities from subsections within this section.
                    $sub_cms = self::get_subsections_in_section($modinfo, $section);
                    // Build instance lookup map.
                    $inst_map = [];
                    foreach ($modinfo->get_section_info_all() as $s) {
                        if (($s->component ?? '') === 'mod_subsection' && !empty($s->itemid)) {
                            $inst_map[(int)$s->itemid] = $s;
                        }
                    }
                    foreach ($sub_cms as $sub_cm) {
                        $sub_s = $inst_map[(int)$sub_cm->instance] ?? null;
                        if (!$sub_s) continue;
                        $sub_candidate = self::collect_section_activities($modinfo, $sub_s, $modtypes, true);
                        $candidate['cmids']         = array_merge($candidate['cmids'], $sub_candidate['cmids']);
                        $candidate['skipped']      += $sub_candidate['skipped'];
                        $candidate['skipped_cmids'] = array_merge($candidate['skipped_cmids'] ?? [], $sub_candidate['skipped_cmids']);
                    }
                }
                if (!empty($candidate['cmids'])) {
                    $results[] = [
                        'name'          => '[Section] ' . $section_name,
                        'cmids'         => $candidate['cmids'],
                        'section_id'    => (int)$section->id,
                        'type'          => 'section',
                        'skipped_count' => $candidate['skipped'],
                        'skipped_cmids' => $candidate['skipped_cmids'] ?? [],
                    ];
                } else {
                    $results[] = [
                        'name'          => '[Section] ' . $section_name,
                        'cmids'         => [],
                        'section_id'    => (int)$section->id,
                        'type'          => 'section',
                        'skipped_count' => $candidate['skipped'],
                        'skipped_cmids' => $candidate['skipped_cmids'] ?? [],
                        'empty'         => true,
                    ];
                }

            } elseif ($mode === 'subsection') {
                // One part per subsection within this section.
                // Build sections_by_id map for this lookup.
                $sections_by_id_local = [];
                foreach ($modinfo->get_section_info_all() as $s) {
                    $sections_by_id_local[$s->id] = $s;
                    if (($s->component ?? '') === 'mod_subsection' && !empty($s->itemid)) {
                        $sections_by_id_local['inst_' . $s->itemid] = $s;
                    }
                }
                $subsections = self::get_subsections_in_section($modinfo, $section);
                foreach ($subsections as $sub_cm) {
                    // Find child section via instance key.
                    $sub_section = $sections_by_id_local['inst_' . $sub_cm->instance] ?? null;
                    $sub_section_candidate = $sub_section;
                    if (!empty($subsection_ids) && $sub_section_candidate
                            && !in_array((int)$sub_section_candidate->id, $subsection_ids)) {
                        continue;
                    }
                    if (!$sub_section) continue;
                    $sub_name = $sub_cm->subname ?: get_section_name($courseid, $sub_section->section);
                    $candidate = self::collect_section_activities($modinfo, $sub_section, $modtypes, true);
                    if (!empty($candidate['cmids'])) {
                        $results[] = [
                            'name'          => '[Subsection] ' . $sub_name,
                            'cmids'         => $candidate['cmids'],
                            'section_id'    => (int)($sub_section->id ?? 0),
                            'type'          => 'subsection',
                            'skipped_count' => $candidate['skipped'],
                        'skipped_cmids' => $candidate['skipped_cmids'] ?? [],
                        ];
                    } else {
                        $results[] = [
                            'name'          => '[Subsection] ' . $sub_name,
                            'cmids'         => [],
                            'section_id'    => (int)($sub_section->id ?? 0),
                            'type'          => 'subsection',
                            'skipped_count' => $candidate['skipped'],
                        'skipped_cmids' => $candidate['skipped_cmids'] ?? [],
                            'empty'         => true,
                        ];
                    }
                }

            } elseif ($mode === 'both') {
                // Subsections become their own parts.
                // Build instance lookup map.
                $inst_map_both = [];
                foreach ($modinfo->get_section_info_all() as $s) {
                    if (($s->component ?? '') === 'mod_subsection' && !empty($s->itemid)) {
                        $inst_map_both[(int)$s->itemid] = $s;
                    }
                }
                $subsections = self::get_subsections_in_section($modinfo, $section);
                $sub_cmids   = [];
                foreach ($subsections as $sub_cm) {
                    $sub_section_candidate = $inst_map_both[(int)$sub_cm->instance] ?? null;
                    if (!empty($subsection_ids) && $sub_section_candidate
                            && !in_array((int)$sub_section_candidate->id, $subsection_ids)) {
                        // Still track cmids so remainder excludes them.
                        if ($sub_section_candidate) {
                            $tmp = self::collect_section_activities($modinfo, $sub_section_candidate, $modtypes, true);
                            $sub_cmids = array_merge($sub_cmids, $tmp['cmids'], $tmp['skipped_cmids']);
                        }
                        continue;
                    }
                    $sub_section = $modinfo->get_section_info_by_id($sub_cm->section ?? 0);
                    if (!$sub_section) continue;
                    $sub_name  = $sub_cm->subname ?: get_section_name($courseid, $sub_section->section);
                    $candidate = self::collect_section_activities($modinfo, $sub_section, $modtypes, true);
                    // Track subsection cm IDs so we can exclude from remainder.
                    $sub_cmids = array_merge($sub_cmids, $candidate['cmids'], $candidate['skipped_cmids']);
                    if (!empty($candidate['cmids'])) {
                        $results[] = [
                            'name'          => '[Subsection] ' . $sub_name,
                            'cmids'         => $candidate['cmids'],
                            'section_id'    => (int)($sub_section->id ?? 0),
                            'type'          => 'subsection',
                            'skipped_count' => $candidate['skipped'],
                        'skipped_cmids' => $candidate['skipped_cmids'] ?? [],
                        ];
                    } else {
                        $results[] = [
                            'name'          => '[Subsection] ' . $sub_name,
                            'cmids'         => [],
                            'section_id'    => (int)($sub_section->id ?? 0),
                            'type'          => 'subsection',
                            'skipped_count' => $candidate['skipped'],
                        'skipped_cmids' => $candidate['skipped_cmids'] ?? [],
                            'empty'         => true,
                        ];
                    }
                }

                // Remainder = activities directly in section, not in subsections.
                $remainder = self::collect_section_activities(
                    $modinfo, $section, $modtypes, false, $sub_cmids
                );
                if (!empty($remainder['cmids'])) {
                    $results[] = [
                        'name'          => '[Section] ' . $section_name . ' — General',
                        'cmids'         => $remainder['cmids'],
                        'section_id'    => (int)$section->id,
                        'type'          => 'remainder',
                        'skipped_count' => $remainder['skipped'],
                    ];
                }
            }
        }

        return $results;
    }

    /**
     * Enrich auto-part candidates with activity names for the preview UI.
     * Adds 'activities' (included) and 'skipped_acts' (excluded) arrays to each candidate.
     */
    public static function enrich_candidates(array $candidates, int $courseid): array {
        $modinfo = get_fast_modinfo($courseid);
        $cms     = $modinfo->get_cms();

        foreach ($candidates as &$c) {
            $c['activities']   = [];
            $c['skipped_acts'] = [];
            foreach ($c['cmids'] ?? [] as $cmid) {
                if (isset($cms[$cmid])) {
                    $cm = $cms[$cmid];
                    $c['activities'][] = [
                        'cmid'    => $cmid,
                        'name'    => $cm->name,
                        'modname' => $cm->modname,
                    ];
                }
            }
            foreach ($c['skipped_cmids'] ?? [] as $cmid) {
                if (isset($cms[$cmid])) {
                    $cm = $cms[$cmid];
                    $c['skipped_acts'][] = [
                        'cmid'    => $cmid,
                        'name'    => $cm->name,
                        'modname' => $cm->modname,
                    ];
                }
            }
        }
        unset($c);
        return $candidates;
    }

    /**
     * Collect tracked activities from a section.
     *
     * @param \cm_info[] $modinfo
     * @param \section_info $section
     * @param string[] $modtypes    Empty = all tracked types.
     * @param bool $is_subsection   If true, skip the 'subsection' module itself.
     * @param int[] $exclude_cmids  cmids to exclude (already in subsections).
     * @return array ['cmids' => int[], 'skipped' => int, 'skipped_cmids' => int[]]
     */
    private static function collect_section_activities(
        \course_modinfo $modinfo,
        \section_info $section,
        array $modtypes,
        bool $is_subsection = false,
        array $exclude_cmids = []
    ): array {
        $cmids         = [];
        $skipped       = 0;
        $skipped_cmids = [];

        foreach ($modinfo->get_cms() as $cm) {
            if ((int)$cm->section !== (int)$section->id) continue;
            if ($cm->modname === 'subsection') continue; // Never include subsection containers.
            if ($cm->modname === 'label')      continue; // Skip text/media.
            if (in_array((int)$cm->id, $exclude_cmids)) continue;
            if ($cm->deletioninprogress)       continue;

            // Type filter.
            if (!empty($modtypes) && !in_array($cm->modname, $modtypes)) continue;

            // Tracking check.
            if ($cm->completion == 0) {
                $skipped++;
                $skipped_cmids[] = (int)$cm->id;
                continue;
            }

            $cmids[] = (int)$cm->id;
        }

        return ['cmids' => $cmids, 'skipped' => $skipped, 'skipped_cmids' => $skipped_cmids];
    }

    /**
     * Get the subsection course modules within a section.
     * Returns cm_info objects for each subsection container.
     *
     * @param \course_modinfo $modinfo
     * @param \section_info   $section
     * @return \cm_info[]
     */
    private static function get_subsections_in_section(
        \course_modinfo $modinfo,
        \section_info $section
    ): array {
        global $DB;
        // Use DB query to get instance ID — cm_info->instance may be protected.
        $rows = $DB->get_records_sql(
            "SELECT cm.id, cm.instance, cm.section, sub.name as subname
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'subsection'
               JOIN {subsection} sub ON sub.id = cm.instance
              WHERE cm.section = :sectionid AND cm.deletioninprogress = 0",
            ['sectionid' => $section->id]
        );
        return array_values($rows);
    }

    /**
     * Save auto-generated parts to the database.
     * Handles duplicate name resolution per the chosen strategy.
     *
     * @param int    $courseid
     * @param array  $candidates   From build_auto_parts().
     * @param string $dupe_action  'skip' | 'overwrite' | 'rename'
     * @return array  ['created' => int, 'skipped' => int, 'overwritten' => int, 'renamed' => int]
     */
    public static function save_auto_parts(
        int $courseid,
        array $candidates,
        string $dupe_action
    ): array {
        global $DB;

        $stats = ['created' => 0, 'skipped' => 0, 'overwritten' => 0, 'renamed' => 0];

        foreach ($candidates as $candidate) {
            if (!empty($candidate['empty']) || empty($candidate['cmids'])) {
                continue;
            }

            $name    = $candidate['name'];
            $existing = $DB->get_record('asyncwatch_parts', ['courseid' => $courseid, 'name' => $name]);

            if ($existing) {
                if ($dupe_action === 'skip') {
                    $stats['skipped']++;
                    continue;
                } elseif ($dupe_action === 'overwrite') {
                    // Replace activities on existing part.
                    self::set_part_activities((int)$existing->id, $candidate['cmids']);
                    $update = (object)['id' => $existing->id, 'is_auto' => 1, 'timemodified' => time()];
                    self::stamp($update, false);
                    $DB->update_record('asyncwatch_parts', $update);
                    self::log_change('updated', 'part', (int)$existing->id, $existing->name,
                        self::course_or_system_context($courseid));
                    $stats['overwritten']++;
                    continue;
                } elseif ($dupe_action === 'rename') {
                    // Append number until unique.
                    $i = 2;
                    while ($DB->record_exists('asyncwatch_parts', ['courseid' => $courseid, 'name' => $name . ' (' . $i . ')'])) {
                        $i++;
                    }
                    $name = $name . ' (' . $i . ')';
                    $stats['renamed']++;
                }
            }

            $record = (object)[
                'courseid'     => $courseid,
                'name'         => $name,
                'sortorder'    => 0,
                'is_auto'      => 1,
                'timecreated'  => time(),
                'timemodified' => time(),
            ];
            self::stamp($record, true);
            $partid = (int)$DB->insert_record('asyncwatch_parts', $record);
            self::set_part_activities($partid, $candidate['cmids']);
            self::log_change('created', 'part', $partid, $name, self::course_or_system_context($courseid));
            $stats['created']++;
        }

        return $stats;
    }

    // -------------------------------------------------------------------------
    // RULE OVERRIDES
    // -------------------------------------------------------------------------

    /**
     * Get all overrides for a rule, keyed by id.
     */
    public static function get_rule_overrides(int $ruleid): array {
        global $DB;
        return $DB->get_records('asyncwatch_rule_overrides', ['ruleid' => $ruleid], 'deadline ASC');
    }

    /**
     * Save (insert or update) a rule override.
     */
    public static function save_rule_override(\stdClass $data): int {
        global $DB;
        $now   = time();
        $isnew = empty($data->id);
        if (!$isnew) {
            $data->timemodified = $now;
            $DB->update_record('asyncwatch_rule_overrides', $data);
            $id = (int)$data->id;
        } else {
            $data->timecreated  = $now;
            $data->timemodified = $now;
            $id = (int)$DB->insert_record('asyncwatch_rule_overrides', $data);
        }
        self::log_override_change($isnew ? 'created' : 'updated', 'rule_override', $id);
        return $id;
    }

    /**
     * Delete a single override.
     */
    public static function delete_rule_override(int $overrideid): void {
        global $DB;
        // Logged first, while the override still exists to describe.
        self::log_override_change('deleted', 'rule_override', $overrideid);
        $DB->delete_records('asyncwatch_rule_overrides', ['id' => $overrideid]);
    }

    /**
     * Delete all overrides for a rule (called when rule is deleted).
     */
    public static function delete_rule_overrides(int $ruleid): void {
        global $DB;
        $DB->delete_records('asyncwatch_rule_overrides', ['ruleid' => $ruleid]);
    }

    /**
     * Cohort overrides for a course-level rule — parallel to
     * get_rule_overrides()/save_rule_override()/delete_rule_override().
     */
    public static function get_rule_cohort_overrides(int $ruleid): array {
        global $DB;
        return $DB->get_records('asyncwatch_rule_cohort_overrides', ['ruleid' => $ruleid]);
    }

    public static function save_rule_cohort_override(\stdClass $data): int {
        global $DB;
        $now   = time();
        $isnew = empty($data->id);
        if (!$isnew) {
            $data->timemodified = $now;
            $DB->update_record('asyncwatch_rule_cohort_overrides', $data);
            $id = (int)$data->id;
        } else {
            $data->timecreated  = $now;
            $data->timemodified = $now;
            $id = (int)$DB->insert_record('asyncwatch_rule_cohort_overrides', $data);
        }
        self::log_override_change($isnew ? 'created' : 'updated', 'rule_cohort_override', $id);
        return $id;
    }

    public static function delete_rule_cohort_override(int $overrideid): void {
        global $DB;
        // Logged first, while the override still exists to describe.
        self::log_override_change('deleted', 'rule_cohort_override', $overrideid);
        $DB->delete_records('asyncwatch_rule_cohort_overrides', ['id' => $overrideid]);
    }

    public static function delete_rule_cohort_overrides(int $ruleid): void {
        global $DB;
        $DB->delete_records('asyncwatch_rule_cohort_overrides', ['ruleid' => $ruleid]);
    }

    /**
     * Get the effective deadline and warn_hours for a user against a rule.
     *
     * If the user's group(s) or cohort(s) have overrides, returns the one
     * with the latest deadline (most lenient) across both. Falls back to
     * the rule defaults.
     *
     * @return array See effective_result().
     */
    public static function get_effective_deadline(
        \stdClass $rule, int $userid, int $courseid
    ): array {
        global $DB;

        $candidates = [];

        // Query group membership directly from DB to avoid stale Moodle cache.
        $groupids = $DB->get_fieldset_sql(
            "SELECT gm.groupid
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
              WHERE gm.userid = :userid AND g.courseid = :courseid",
            ['userid' => $userid, 'courseid' => $courseid]
        );
        if (!empty($groupids)) {
            list($in_sql, $params) = $DB->get_in_or_equal($groupids);
            $params[] = $rule->id;
            $group_overrides = $DB->get_records_sql(
                "SELECT * FROM {asyncwatch_rule_overrides}
                  WHERE groupid $in_sql AND ruleid = ?",
                $params
            );
            $candidates = array_merge($candidates, array_values($group_overrides));
        }

        // Cohort membership is site-wide, so no course filter needed here.
        $cohortids = $DB->get_fieldset_sql(
            "SELECT cohortid FROM {cohort_members} WHERE userid = :userid",
            ['userid' => $userid]
        );
        if (!empty($cohortids)) {
            list($in_sql, $params) = $DB->get_in_or_equal($cohortids);
            $params[] = $rule->id;
            $cohort_overrides = $DB->get_records_sql(
                "SELECT * FROM {asyncwatch_rule_cohort_overrides}
                  WHERE cohortid $in_sql AND ruleid = ?",
                $params
            );
            $candidates = array_merge($candidates, array_values($cohort_overrides));
        }

        $best_override = null;
        foreach ($candidates as $ov) {
            if ($best_override === null || (int)$ov->deadline > (int)$best_override->deadline) {
                $best_override = $ov;
            }
        }

        return self::effective_result($rule, $best_override);
    }

    /**
     * The one place an override resolution result is built, so every
     * resolver (course cached/uncached, cross-course cached/uncached)
     * returns exactly the same shape. The winning override — latest
     * deadline, most lenient — brings its own warning settings with it;
     * a rule's settings are never mixed with an override's.
     *
     * 'warn_parts_gap' is null when there's no override, or the override
     * doesn't set its own band — callers pass it straight to
     * status_for_progress(), which then uses the rule's own band.
     *
     * @return array ['deadline' => int, 'warn_hours' => int,
     *                'warn_parts_gap' => int|null, 'override' => stdClass|null]
     */
    private static function effective_result(\stdClass $rule, ?\stdClass $best): array {
        if ($best) {
            $gap = $best->warn_parts_gap ?? null;
            return [
                'deadline'       => (int)$best->deadline,
                'warn_hours'     => (int)$best->warn_hours,
                'warn_parts_gap' => ($gap === null || $gap === '') ? null : (int)$gap,
                'override'       => $best,
            ];
        }
        return [
            'deadline'       => (int)$rule->deadline,
            'warn_hours'     => (int)$rule->warn_hours,
            'warn_parts_gap' => null,
            'override'       => null,
        ];
    }

    /**
     * Cross-course equivalent of effective_deadline_from_cache(): pick the
     * best (latest-deadline) cohort override this user is in, from data
     * already loaded. Replaces two separate hand-rolled copies of this
     * loop (the scheduled task and the cross-course report).
     *
     * @param array $cohortids The user's cohort ids
     * @param array $overrides_by_cohort cohortid => override record
     */
    public static function global_effective_from_cache(
        \stdClass $rule, array $cohortids, array $overrides_by_cohort
    ): array {
        $best = null;
        foreach ($cohortids as $cid) {
            if (!isset($overrides_by_cohort[$cid])) continue;
            $ov = $overrides_by_cohort[$cid];
            if ($best === null || (int)$ov->deadline > (int)$best->deadline) {
                $best = $ov;
            }
        }
        return self::effective_result($rule, $best);
    }

    /**
     * Same result as get_effective_deadline(), but does zero DB queries —
     * it works entirely from pre-loaded group/cohort membership and
     * override maps, so a caller processing many users against one rule
     * can bulk-load those maps ONCE per rule rather than paying for fresh
     * group/cohort/override lookups on every single (user, rule) pair.
     *
     * Originally lived as a private method on the scheduled task; promoted
     * here so report.php can share it too, rather than either duplicating
     * the logic or falling back to the slow per-call version above.
     *
     * @param array $overrides_by_group  [groupid => override record]
     * @param array $overrides_by_cohort [cohortid => override record]
     */
    public static function effective_deadline_from_cache(
        \stdClass $rule,
        int $userid,
        array $groupids,
        array $overrides_by_group,
        array $cohortids = [],
        array $overrides_by_cohort = []
    ): array {
        $best = null;
        foreach ($groupids as $gid) {
            if (!isset($overrides_by_group[$gid])) continue;
            $ov = $overrides_by_group[$gid];
            if ($best === null || (int)$ov->deadline > (int)$best->deadline) {
                $best = $ov;
            }
        }
        foreach ($cohortids as $cid) {
            if (!isset($overrides_by_cohort[$cid])) continue;
            $ov = $overrides_by_cohort[$cid];
            if ($best === null || (int)$ov->deadline > (int)$best->deadline) {
                $best = $ov;
            }
        }

        return self::effective_result($rule, $best);
    }

    // -------------------------------------------------------------------------
    // RESTRICTIONS
    //
    // A rule can optionally be restricted to specific course groups and/or
    // cohorts — a learner in EITHER a restricted group OR a restricted
    // cohort is in scope. Empty (no restrictions at all) = applies to
    // everyone enrolled. This mirrors how cross-course rule cohort
    // targeting already works (see get_global_rule_cohortids()).
    // -------------------------------------------------------------------------

    public static function get_rule_restrict_groupids(int $ruleid): array {
        global $DB;
        $rows = $DB->get_records('asyncwatch_rule_restrict_groups', ['ruleid' => $ruleid], '', 'groupid');
        return array_map('intval', array_keys($rows));
    }

    public static function set_rule_restrict_groups(int $ruleid, array $groupids): void {
        global $DB;
        $DB->delete_records('asyncwatch_rule_restrict_groups', ['ruleid' => $ruleid]);
        foreach (array_unique(array_map('intval', $groupids)) as $gid) {
            $DB->insert_record('asyncwatch_rule_restrict_groups', (object)['ruleid' => $ruleid, 'groupid' => $gid]);
        }
    }

    public static function get_rule_restrict_cohortids(int $ruleid): array {
        global $DB;
        $rows = $DB->get_records('asyncwatch_rule_restrict_cohorts', ['ruleid' => $ruleid], '', 'cohortid');
        return array_map('intval', array_keys($rows));
    }

    public static function set_rule_restrict_cohorts(int $ruleid, array $cohortids): void {
        global $DB;
        $DB->delete_records('asyncwatch_rule_restrict_cohorts', ['ruleid' => $ruleid]);
        foreach (array_unique(array_map('intval', $cohortids)) as $cid) {
            $DB->insert_record('asyncwatch_rule_restrict_cohorts', (object)['ruleid' => $ruleid, 'cohortid' => $cid]);
        }
    }

    // -------------------------------------------------------------------------
    // NOTIFICATION HELPERS
    // -------------------------------------------------------------------------

    /**
     * Has a notification of this type already been sent for this rule + user?
     */
    /**
     * Has a notification of this type already been sent for this rule + user?
     *
     * @param int|null $within_seconds When null (the default — used for
     *        individual learner notifications), dedup is permanent: a
     *        learner should only ever get one breach/warning email per
     *        rule. When given, only counts as "already sent" if it
     *        happened within that many seconds of now — used for the
     *        staff digest, which is meant to go out once per CRON RUN
     *        (see send_staff_digest()'s docblock), not once ever. Without
     *        this, the very first successful digest permanently silences
     *        every later run — this is what actually happened before.
     */
    /**
     * A plugin setting, or $default only when it has never been saved.
     * Unlike `get_config(...) ?: $default`, a saved '0' is kept.
     */
    private static function config_or_default(string $name, $default) {
        $value = get_config('local_asyncwatch', $name);
        return ($value === false || $value === '' || $value === null) ? $default : $value;
    }

    /**
     * Site-wide staff digest schedule, from admin settings. One schedule
     * for every rule's staff digest, course-level and cross-course alike
     * — deliberately not per-rule, to keep this simple to reason about.
     *
     * @return array{frequency: string, hour: int, day_of_week: int, day_of_month: string}
     *         frequency is 'daily'|'weekly'|'monthly'; day_of_week is
     *         1 (Monday) through 7 (Sunday); day_of_month is '1'..'28' or
     *         'last'.
     */
    public static function get_staff_digest_schedule(): array {
        return [
            'frequency'    => get_config('local_asyncwatch', 'staff_digest_frequency') ?: 'daily',
            // Not `?: 8`: a saved hour of '0' (midnight) is falsy and would
            // fall back to 8am. Only a missing setting uses the default.
            'hour'         => max(0, min(23, (int)self::config_or_default('staff_digest_hour', 8))),
            'day_of_week'  => max(1, min(7, (int)(get_config('local_asyncwatch', 'staff_digest_day_of_week') ?: 1))),
            'day_of_month' => (string)(get_config('local_asyncwatch', 'staff_digest_day_of_month') ?: '1'),
        ];
    }

    /**
     * The start of the CURRENT staff-digest period, per the site-wide
     * schedule — i.e. the most recent scheduled send time at or before
     * $now. A staff digest counts as "already sent this period" if it
     * went out at or after this timestamp; see notification_already_sent()
     * and global_notification_already_sent(), which both take an
     * elapsed-seconds window rather than an absolute timestamp — callers
     * pass ($now - this value) as that window.
     *
     * Uses the site's server timezone, since this is a scheduling
     * decision (when does the digest go out) rather than content shown
     * to a specific recipient.
     */
    public static function staff_digest_period_start(int $now): int {
        $schedule = self::get_staff_digest_schedule();
        $tz = \core_date::get_server_timezone_object();

        switch ($schedule['frequency']) {
            case 'weekly':
                $date = new \DateTime('@' . $now);
                $date->setTimezone($tz);
                $current_dow = (int)$date->format('N'); // 1=Monday..7=Sunday
                $days_back = ($current_dow - $schedule['day_of_week'] + 7) % 7;
                $date->modify("-{$days_back} days");
                $date->setTime($schedule['hour'], 0, 0);
                if ($date->getTimestamp() > $now) {
                    $date->modify('-7 days');
                }
                return $date->getTimestamp();

            case 'monthly':
                $date = new \DateTime('@' . $now);
                $date->setTimezone($tz);
                $candidate = self::monthly_candidate($date, $schedule['day_of_month'], $schedule['hour']);
                if ($candidate->getTimestamp() > $now) {
                    $prev = clone $date;
                    $prev->modify('first day of last month');
                    $candidate = self::monthly_candidate($prev, $schedule['day_of_month'], $schedule['hour']);
                }
                return $candidate->getTimestamp();

            case 'daily':
            default:
                $date = new \DateTime('@' . $now);
                $date->setTimezone($tz);
                $date->setTime($schedule['hour'], 0, 0);
                if ($date->getTimestamp() > $now) {
                    $date->modify('-1 day');
                }
                return $date->getTimestamp();
        }
    }

    /**
     * The configured day-of-month send time within the same month as
     * $date — 'last' means the actual final calendar day of that month,
     * whatever its length; a numeric day is clamped to the month's last
     * day so "31" in February doesn't roll over into March.
     */
    private static function monthly_candidate(\DateTime $date, string $day_of_month, int $hour): \DateTime {
        $candidate = clone $date;
        if ($day_of_month === 'last') {
            $candidate->modify('last day of this month');
        } else {
            $last_day = (int)$candidate->format('t');
            $target_day = max(1, min($last_day, (int)$day_of_month));
            $candidate->setDate((int)$candidate->format('Y'), (int)$candidate->format('n'), $target_day);
        }
        $candidate->setTime($hour, 0, 0);
        return $candidate;
    }

    public static function notification_already_sent(
        int $ruleid, int $userid, string $type, ?int $within_seconds = null, ?int $now = null
    ): bool {
        global $DB;
        $params = ['ruleid' => $ruleid, 'userid' => $userid, 'type' => $type];
        $select = "ruleid = :ruleid AND userid = :userid AND type = :type";
        if ($within_seconds !== null) {
            $select .= " AND timesent >= :since";
            // Use the caller's own frozen "now" when given, rather than a
            // fresh time() call — on a slow run (e.g. sluggish SMTP that
            // morning), rules processed later can see time() drift
            // meaningfully past when the run actually started, shifting
            // this cutoff forward enough to make an already-sent digest
            // look unsent again. Falls back to time() only if a caller
            // genuinely has no frozen "now" to hand in.
            $params['since'] = ($now ?? time()) - $within_seconds;
        }
        return $DB->record_exists_select('asyncwatch_notifications', $select, $params);
    }

    /**
     * Record that a notification was sent.
     */
    public static function record_notification(int $ruleid, int $userid, string $type, ?int $now = null): void {
        global $DB;
        $DB->insert_record('asyncwatch_notifications', (object)[
            'ruleid'    => $ruleid,
            'userid'    => $userid,
            'type'      => $type,
            'timesent'  => $now ?? time(),
        ]);
    }

    /**
     * Format a timestamp for a SPECIFIC recipient's language and timezone
     * — not the current session's. During a cron run there is no "current
     * user" in any meaningful sense, so a plain userdate() call renders
     * using the server's default language/timezone rather than whichever
     * learner or staff member is actually about to read the notification.
     * force_current_language() affects userdate()'s date-format string
     * (pulled via get_string()); core_date::get_user_timezone() resolves
     * that specific user's timezone setting (including 'server'/99
     * fall-through), not $USER's.
     */
    public static function user_date(int $timestamp, \stdClass $user, string $format = ''): string {
        $previous_lang = force_current_language($user->lang ?? '');
        $formatted = userdate($timestamp, $format, \core_date::get_user_timezone($user));
        force_current_language($previous_lang);
        return $formatted;
    }

    /**
     * Send a learner notification via Moodle's Message API instead of a
     * raw email — this is the correct transport for individual, no-
     * attachment notifications: it respects the recipient's own message
     * processor preferences (email / mobile push / popup — not everyone
     * wants these as email), shows up in Moodle's own notification
     * centre, and honours quiet-hours/digest settings, none of which
     * email_to_user() does.
     *
     * NOT used for the staff digest emails (send_email_with_attachment())
     * — the Message API has no file-attachment mechanism, so a CSV-
     * attached report genuinely cannot go through it. That's kept on
     * email_to_user() deliberately, not by oversight.
     */
    public static function send_message(\stdClass $user, string $subject, string $body, ?int $courseid = null): bool {
        $plain = $body;
        $plain = preg_replace('/<\/p>\s*<p[^>]*>/i', "\n\n", $plain);
        $plain = preg_replace('/<p[^>]*>/i',  '',     $plain);
        $plain = preg_replace('/<\/p>/i',     "\n\n", $plain);
        $plain = preg_replace('/<br\s*\/?>/i',"\n",   $plain);
        $plain = strip_tags($plain);
        $plain = html_entity_decode($plain, ENT_QUOTES, 'UTF-8');
        $plain = preg_replace('/\n{3,}/', "\n\n", trim($plain));

        $message = new \core\message\message();
        $message->component         = 'local_asyncwatch';
        $message->name               = 'progressnotification';
        $message->userfrom           = \core_user::get_support_user();
        $message->userto             = $user;
        $message->subject            = $subject;
        $message->fullmessage        = $plain;
        $message->fullmessageformat  = FORMAT_HTML;
        $message->fullmessagehtml    = $body;
        $message->smallmessage       = $subject;
        $message->notification       = 1;
        // Learners can't open the AsyncWatch report (it needs viewreport),
        // so link to somewhere they can: the course for a course rule, their
        // Dashboard for a cross-course rule. Previously this pointed at
        // report.php with no course id, an error page (external review).
        if ($courseid) {
            $message->courseid       = $courseid;
            $message->contexturl     = (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false);
            $message->contexturlname = get_string('notification_link_course', 'local_asyncwatch');
        } else {
            $message->contexturl     = (new \moodle_url('/my/'))->out(false);
            $message->contexturlname = get_string('myhome');
        }

        return (bool)message_send($message);
    }

    /**
     * Send an email to a user with an optional file attachment.
     *
     * @param stdClass $user
     * @param string   $subject
     * @param string   $body           HTML body.
     * @param string   $attachment_path Full filesystem path to the attachment, or '' for none.
     * @param string   $attachname     Filename to show the recipient.
     */
    public static function send_email_with_attachment(
        \stdClass $user, string $subject, string $body,
        string $attachment_path = '', string $attachname = ''
    ): bool {
        global $CFG;
        $support = \core_user::get_support_user();

        $plain = $body;
        $plain = preg_replace('/<\/p>\s*<p[^>]*>/i', "\n\n", $plain);
        $plain = preg_replace('/<p[^>]*>/i',  '',     $plain);
        $plain = preg_replace('/<\/p>/i',     "\n\n", $plain);
        $plain = preg_replace('/<br\s*\/?>/i',"\n",   $plain);
        $plain = strip_tags($plain);
        $plain = html_entity_decode($plain, ENT_QUOTES, 'UTF-8');
        $plain = preg_replace('/\n{3,}/', "\n\n", trim($plain));

        if ($attachment_path === '') {
            return email_to_user($user, $support, $subject, $plain, $body);
        }

        // email_to_user() expects the attachment path relative to $CFG->dataroot.
        $dataroot  = rtrim($CFG->dataroot, '/');
        $real      = realpath($attachment_path);
        $copy_path = null;
        if ($real === false || strpos($real, $dataroot) !== 0) {
            // Attachment isn't inside dataroot (e.g. sys temp dir, or a
            // symlinked dataroot resolving differently through realpath()
            // — not unusual on shared hosting) — copy it into
            // dataroot/temp so email_to_user() can find it.
            $temp_dir = $CFG->dataroot . '/temp/asyncwatch';
            if (!is_dir($temp_dir)) {
                @mkdir($temp_dir, $CFG->directorypermissions ?? 02777, true);
            }
            $copy_path = $temp_dir . '/' . basename($attachment_path);
            @copy($attachment_path, $copy_path);
            $real = $copy_path;
        }
        $relative = ltrim(substr($real, strlen($dataroot)), '/');

        $result = email_to_user($user, $support, $subject, $plain, $body, $relative, $attachname);

        // Clean up the fallback copy — the original at $attachment_path is
        // still the caller's responsibility (see write_csv_tempfile()'s
        // docblock), but this copy only ever exists as an internal detail
        // of this method, so nothing else would ever delete it.
        if ($copy_path !== null && is_file($copy_path)) {
            @unlink($copy_path);
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // PROGRESS ROW STATUS + CSV EXPORT (shared by report.php and staff digest emails)
    // -------------------------------------------------------------------------

    /**
     * Column heading for an overrides table's warning column: "At risk
     * from" for a parts-mode rule, the usual warning label otherwise.
     * Values come from format_warn_display() below, which explains the
     * two formats:
     *
     * Parts mode: "7 / 10" — the fewest parts done that still counts as
     * At risk rather than Behind at the deadline, out of parts required.
     * An override with no band of its own shows "As rule".
     * Time mode: the warning window, e.g. "2 weeks", optionally followed by
     * the date it opens.
     */
    public static function warn_column_label(\stdClass $rule): string {
        return get_string(($rule->warn_mode ?? 'time') === 'parts' ? 'override_parts_col' : 'warn_window',
            'local_asyncwatch');
    }

    /**
     * Human-readable warning setting — see warn_column_label() for the
     * matching column heading on the overrides pages.
     *
     * @param \stdClass $rule Course or cross-course rule
     * @param \stdClass|null $override An override row, or null for the rule itself
     * @param bool $with_date Time mode only: append the date the window opens
     */
    public static function format_warn_display(
        \stdClass $rule, ?\stdClass $override = null, bool $with_date = false
    ): string {
        if (($rule->warn_mode ?? 'time') === 'parts') {
            if ($override) {
                $gap = $override->warn_parts_gap ?? null;
                if ($gap === null || $gap === '') {
                    return get_string('override_as_rule', 'local_asyncwatch');
                }
            } else {
                $gap = $rule->warn_parts_gap ?? 0;
            }
            $gap = (int)$gap;
            $required = (int)$rule->parts_required;
            if ($gap < 1 || $gap >= $required) {
                return '—';
            }
            return ($required - $gap) . ' / ' . $required;
        }

        $wm = (int)($override ? $override->warn_hours : $rule->warn_hours);
        if ($wm <= 0) {
            return '—';
        }
        if ($wm % (7 * 24 * 60) === 0) {
            $label = get_string('numweeks', 'moodle', $wm / (7 * 24 * 60));
        } else if ($wm % (24 * 60) === 0) {
            $label = get_string('numdays', 'moodle', $wm / (24 * 60));
        } else if ($wm % 60 === 0) {
            $label = get_string('numhours', 'moodle', $wm / 60);
        } else {
            $label = get_string('numminutes', 'moodle', $wm);
        }
        if ($with_date) {
            $deadline = (int)($override ? $override->deadline : $rule->deadline);
            $label .= ' (' . userdate($deadline - $wm * MINSECS,
                get_string('aw_datetimefmt', 'local_asyncwatch')) . ')';
        }
        return $label;
    }

    /**
     * The single source of truth for a rule+user's status: 'completed',
     * 'breach', 'warning', or 'ok'. Used by the report pages, the cron
     * task's notification triggers, staff digest row collection, and
     * profile field sync — every one of those used to compute this
     * independently (report.php had a byte-for-byte duplicate of this
     * function; check_progress.php hand-rolled the same time-window math
     * four separate times for the four learner notification triggers, plus
     * twice more for staff digest row collection). Consolidated so a
     * warning mode only ever needs implementing once.
     *
     * Two warning modes, mutually exclusive per rule (never both active):
     * - 'time' (default): 'warning' within $eff_warn minutes before the
     *   deadline, 'breach' once the deadline passes — the original
     *   behaviour, completely unchanged.
     * - 'parts': NOT an early warning. Everyone who hasn't finished is
     *   'ok' (On track) right up until the deadline. At the deadline,
     *   anyone still short is graded by how short: within
     *   $rule->warn_parts_gap parts of parts_required → 'warning' (At
     *   risk); further short than that → 'breach' (Behind). E.g. 10
     *   required, gap 2: 8-9 done = At risk, 0-7 done = Behind.
     *   A group/cohort override can carry its own band, passed in as
     *   $eff_parts_gap (from the effective_* resolvers' 'warn_parts_gap');
     *   null means no override band, so the rule's own is used.
     *
     * Parts mode was originally shipped with this the wrong way round
     * (warning BEFORE the deadline for learners within the gap of
     * finishing, i.e. the nearly-done learners, and Behind for everyone
     * after) — fixed in 2026072623 following external review; see the
     * matching upgrade step, which clears the incorrect warning records.
     */
    public static function status_for_progress(
        \stdClass $rule, int $done, int $now, int $eff_deadline, int $eff_warn,
        ?int $eff_parts_gap = null
    ): string {
        if ($done >= $rule->parts_required) return 'completed';

        if (($rule->warn_mode ?? 'time') === 'parts') {
            // Before the deadline: everyone unfinished is simply On track.
            if ($now < $eff_deadline) return 'ok';
            // At/after the deadline: grade how far short they fell.
            // An override's own band if it has one, else the rule's.
            $gap = $eff_parts_gap ?? (int)($rule->warn_parts_gap ?? 0);
            if ($gap > 0 && ($rule->parts_required - $done) <= $gap) return 'warning';
            return 'breach';
        }

        if ($now >= $eff_deadline) return 'breach';
        if ($eff_warn > 0 && $now >= ($eff_deadline - ($eff_warn * MINSECS))) return 'warning';
        return 'ok';
    }

    // -------------------------------------------------------------------------
    // PROFILE FIELD SYNC
    //
    // A rule (course-level or cross-course) can optionally write its
    // computed status into a user profile custom field. Only text/menu
    // fields are offered, since the value written is always a plain
    // status label (e.g. "On track"). Reads/writes are bulk-loaded per
    // rule in check_progress.php, not per user, to keep the cron task
    // fast on large cohorts.
    // -------------------------------------------------------------------------

    /**
     * Text/menu-type user profile custom fields, suitable for status sync.
     *
     * @param bool $restrict_to_course_safe When true (course-level rules,
     *        manage.php), only offers locked=0 fields that are also on the
     *        site-wide allowlist (Site administration → AsyncWatch) — see
     *        that setting's own description for why this restriction
     *        exists. When false (cross-course rules, globalrules.php —
     *        already gated by the site-wide manageglobal capability),
     *        every unlocked-or-locked text/menu field is offered, same as
     *        before.
     * @param string|null $currently_selected A rule's already-configured
     *        field shortname, if any — kept in the list even if it would
     *        otherwise be excluded, so editing an existing rule doesn't
     *        silently clear a working configuration out from under it.
     * @param array $datatypes Profile field types to list — the status
     *        field accepts text and dropdown, the parts-done field text
     *        input and text area.
     * @return array shortname => "Field name (shortname)"
     */
    public static function get_profile_field_options(
        bool $restrict_to_course_safe = false, ?string $currently_selected = null,
        array $datatypes = ['text', 'menu']
    ): array {
        global $DB;
        list($typesql, $params) = $DB->get_in_or_equal($datatypes);
        $where = "datatype $typesql";
        if ($restrict_to_course_safe) {
            $where .= " AND locked = 0";
        }
        $fields = $DB->get_records_select(
            'user_info_field',
            $where,
            $params,
            'categoryid ASC, sortorder ASC',
            'id, shortname, name'
        );

        $allowlist = $restrict_to_course_safe ? self::get_course_profile_field_allowlist() : null;

        $options = [];
        foreach ($fields as $f) {
            if ($allowlist !== null && !in_array($f->shortname, $allowlist, true)) {
                continue;
            }
            $options[$f->shortname] = format_string($f->name) . ' (' . $f->shortname . ')';
        }

        if ($currently_selected && !isset($options[$currently_selected])) {
            $existing = $DB->get_record('user_info_field', ['shortname' => $currently_selected], 'name');
            if ($existing) {
                $options[$currently_selected] = format_string($existing->name) . ' (' . $currently_selected . ')';
            }
        }

        return $options;
    }

    /**
     * Which rules already write to each profile field — for the "this
     * field is already used by…" notice on the rule edit forms. Sharing a
     * field between rules is allowed (it can be deliberate), so this only
     * informs, it never blocks.
     *
     * @param int|null $courseid Viewing from a course rule form: rules in
     *        this course are named, rules anywhere else (other courses,
     *        cross-course) are only counted — a course manager shouldn't
     *        see other courses' rule names. Null = cross-course form
     *        (site-wide capability): everything is named.
     * @param int $exclude_ruleid Course rule being edited, left out.
     * @param int $exclude_globalruleid Cross-course rule being edited, left out.
     * @return array shortname => string, HTML-safe (names go through
     *         format_string()), ready to insert as markup
     */
    public static function get_profile_field_usage(
        ?int $courseid, int $exclude_ruleid = 0, int $exclude_globalruleid = 0
    ): array {
        global $DB;
        $named = [];
        $other = [];
        $kinds = [
            'profilefield' => get_string('fieldusage_kind_status', 'local_asyncwatch'),
            'partsfield'   => get_string('fieldusage_kind_parts', 'local_asyncwatch'),
        ];

        $rules = $DB->get_records_select('asyncwatch_rules',
            "profilefield <> '' OR partsfield <> ''", null, 'name ASC',
            'id, courseid, name, profilefield, partsfield');
        $coursenames = [];
        if ($courseid === null && $rules) {
            $cids = array_unique(array_map(function($r) { return (int)$r->courseid; }, $rules));
            foreach ($DB->get_records_list('course', 'id', $cids, '', 'id, fullname') as $c) {
                $coursenames[(int)$c->id] = format_string($c->fullname);
            }
        }
        foreach ($rules as $r) {
            if ((int)$r->id === $exclude_ruleid) continue;
            foreach ($kinds as $col => $kind) {
                $sn = $r->$col;
                if ($sn === '' || $sn === null) continue;
                if ($courseid !== null && (int)$r->courseid !== $courseid) {
                    $other[$sn] = ($other[$sn] ?? 0) + 1;
                    continue;
                }
                $a = (object)['name' => format_string($r->name), 'kind' => $kind,
                    'course' => $coursenames[(int)$r->courseid] ?? ''];
                $named[$sn][] = get_string($courseid === null ? 'fieldusage_rule_incourse' : 'fieldusage_rule', 'local_asyncwatch', $a);
            }
        }

        $grules = $DB->get_records_select('asyncwatch_global_rules',
            "profilefield <> '' OR partsfield <> ''", null, 'name ASC',
            'id, name, profilefield, partsfield');
        foreach ($grules as $r) {
            if ((int)$r->id === $exclude_globalruleid) continue;
            foreach ($kinds as $col => $kind) {
                $sn = $r->$col;
                if ($sn === '' || $sn === null) continue;
                if ($courseid !== null) {
                    $other[$sn] = ($other[$sn] ?? 0) + 1;
                    continue;
                }
                $named[$sn][] = get_string('fieldusage_globalrule', 'local_asyncwatch',
                    (object)['name' => format_string($r->name), 'kind' => $kind]);
            }
        }

        $out = [];
        foreach (array_unique(array_merge(array_keys($named), array_keys($other))) as $sn) {
            $bits = $named[$sn] ?? [];
            if (!empty($other[$sn])) {
                $bits[] = get_string('fieldusage_elsewhere', 'local_asyncwatch', $other[$sn]);
            }
            $out[$sn] = get_string('fieldusage_notice', 'local_asyncwatch', implode('; ', $bits));
        }
        return $out;
    }

    /**
     * True if a profile field can receive a parts-done count — text input
     * or text area only, since a dropdown would need every possible number
     * as an option.
     */
    public static function profile_field_takes_count(\stdClass $meta): bool {
        return in_array($meta->datatype, ['text', 'textarea'], true);
    }

    /**
     * Why a COURSE rule may not write to this profile field right now, or
     * null if it may. The single check used by both the scheduled task
     * (at the moment of writing) and the course rule form (on save), so
     * the admin allowlist and field locking are enforced at runtime, not
     * only when the rule was first set up.
     *
     * Cross-course rules don't use this: they can only be set up by site
     * admins, who may deliberately choose any field, locked or not.
     *
     * @return string|null 'notallowed', 'locked', or null
     */
    public static function course_profile_field_block_reason(string $shortname): ?string {
        global $DB;
        if ($shortname === '') {
            return null;
        }
        if (!in_array($shortname, self::get_course_profile_field_allowlist(), true)) {
            return 'notallowed';
        }
        $locked = $DB->get_field('user_info_field', 'locked', ['shortname' => $shortname]);
        if ($locked !== false && (int)$locked === 1) {
            return 'locked';
        }
        return null;
    }

    /**
     * Shortnames of profile fields a site admin has explicitly allowed
     * course-level rules to write to. Empty by default — nothing is
     * allowed until an admin opts fields in.
     */
    public static function get_course_profile_field_allowlist(): array {
        $raw = get_config('local_asyncwatch', 'course_profile_field_allowlist');
        if (empty($raw)) return [];
        // admin_setting_configmulticheckbox stores checked keys as a
        // comma-separated string.
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /**
     * Resolve a profile field shortname to its user_info_field id.
     */
    public static function get_profile_field_id(string $shortname): ?int {
        global $DB;
        if ($shortname === '') return null;
        $field = $DB->get_record('user_info_field', ['shortname' => $shortname], 'id');
        return $field ? (int)$field->id : null;
    }

    /**
     * Datatype + configured menu options for a profile field, so a caller
     * can check a value actually belongs to that field's own option set
     * before writing to it.
     */
    public static function get_profile_field_meta(int $fieldid): ?\stdClass {
        global $DB;
        return $DB->get_record('user_info_field', ['id' => $fieldid], 'id, datatype, param1') ?: null;
    }

    /**
     * Every status label this plugin could ever write via profile field
     * sync — used to validate a menu-type field actually has all four
     * options configured before syncing to it at all (see
     * get_profile_field_meta()'s caller in check_progress.php).
     */
    public static function all_status_labels(): array {
        return [
            get_string('status_ok',        'local_asyncwatch'),
            get_string('status_warning',   'local_asyncwatch'),
            get_string('status_breach',    'local_asyncwatch'),
            get_string('status_completed', 'local_asyncwatch'),
        ];
    }

    /**
     * True if a profile field can safely receive every status label this
     * plugin might write to it — always true for text fields, and true
     * for a menu field only if ALL FOUR status labels are among its own
     * configured options. A menu field missing even one status option
     * should never be synced to at all, rather than silently accepting
     * some statuses and not others.
     */
    public static function profile_field_menu_compatible(\stdClass $meta): bool {
        if ($meta->datatype !== 'menu') return true;
        $menu_options = array_map('trim', explode("\n", $meta->param1 ?? ''));
        return empty(array_diff(self::all_status_labels(), $menu_options));
    }

    /**
     * Bulk-load existing user_info_data rows for a set of users under one
     * field, keyed by userid. One query regardless of cohort size.
     *
     * @return array userid => stdClass{id, userid, data}
     */
    public static function bulk_get_profile_field_data(int $fieldid, array $userids): array {
        global $DB;
        if (empty($userids)) return [];
        list($insql, $params) = $DB->get_in_or_equal($userids);
        $params[] = $fieldid;
        $rows = $DB->get_records_sql(
            "SELECT id, userid, data FROM {user_info_data} WHERE userid $insql AND fieldid = ?",
            $params
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r->userid] = $r;
        }
        return $map;
    }

    /**
     * Write (insert or update) a single user's profile field value.
     * Callers should already have checked the value actually changed —
     * this does not compare, just writes.
     */
    public static function write_profile_field_value(
        int $userid, int $fieldid, string $value, ?\stdClass $existing
    ): void {
        global $DB;
        if ($existing) {
            $existing->data = $value;
            $DB->update_record('user_info_data', $existing);
            return;
        }
        $DB->insert_record('user_info_data', (object)[
            'userid'     => $userid,
            'fieldid'    => $fieldid,
            'data'       => $value,
            'dataformat' => 0,
        ]);
    }

    /**
     * CSV header row for a progress report, given the parts in play.
     *
     * @param bool $include_email Whether to include the Email column — see
     *             csv_row() for why this is optional.
     */
    public static function csv_header(array $parts, bool $include_email = true): array {
        $header = [
            get_string('rulename',       'local_asyncwatch'),
            get_string('learner',        'local_asyncwatch'),
        ];
        if ($include_email) {
            $header[] = 'Email';
        }
        $header = array_merge($header, [
            get_string('parts_complete', 'local_asyncwatch'),
            get_string('status',         'local_asyncwatch'),
            get_string('rule_met_on',    'local_asyncwatch'),
            get_string('last_activity',  'local_asyncwatch'),
        ]);
        foreach ($parts as $part) {
            $header[] = format_string($part->name);
        }
        // Completion dates after the 1/0 columns, so existing spreadsheets
        // that read those columns by position keep working.
        foreach ($parts as $part) {
            $header[] = get_string('part_completed_on', 'local_asyncwatch', format_string($part->name));
        }
        return $header;
    }

    /**
     * Guard against CSV/spreadsheet formula injection: if a cell's value
     * starts with =, +, -, or @, prefix it with a leading apostrophe so
     * Excel/Sheets treats it as literal text rather than evaluating it as
     * a formula when the exported file is opened. Applied to every cell
     * rather than cherry-picking "risky" fields — rule names, learner
     * names, and course names in this plugin all ultimately come from
     * user-editable input somewhere upstream.
     */
    private static function csv_safe_row(array $line): array {
        return array_map(function($value) {
            $value = (string)$value;
            if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
                return "'" . $value;
            }
            return $value;
        }, $line);
    }

    /**
     * CSV data row for a single progress-report row object.
     * $row must have: rule, user, done, total, status, parts, lastaccess;
     * part_times is optional (partid => ?int) and fills the date columns.
     *
     * @param bool $include_email Whether to include the learner's email
     *             address. Defaults true so the automated staff digest
     *             (which isn't tied to any one interactive viewer) is
     *             unaffected — but the on-demand, viewer-initiated export
     *             in report.php passes this based on whether the CURRENT
     *             viewer actually has moodle/site:viewuseridentity for
     *             email in this context, since it was previously exporting
     *             email addresses regardless of that permission.
     */
    public static function csv_row(\stdClass $row, array $parts, bool $include_email = true): array {
        $line = [
            format_string($row->rule->name),
            fullname($row->user),
        ];
        if ($include_email) {
            $line[] = $row->user->email;
        }
        $met  = self::rule_met_time($row->parts ?? [], $row->part_times ?? [], (int)$row->rule->parts_required);
        $line = array_merge($line, [
            $row->done . ' of ' . $row->total,
            get_string('status_' . $row->status, 'local_asyncwatch'),
            self::format_met_cell($met),
            $row->lastaccess ? userdate($row->lastaccess) : '—',
        ]);
        foreach ($parts as $part) {
            $line[] = ($row->parts[$part->id] ?? false) ? '1' : '0';
        }
        foreach ($parts as $part) {
            $line[] = ($row->parts[$part->id] ?? false)
                ? self::format_completed_time($row->part_times[$part->id] ?? null) : '';
        }
        return self::csv_safe_row($line);
    }

    /**
     * Render a set of progress-report rows as CSV text.
     */
    public static function rows_to_csv(array $rows, array $parts, bool $include_email = true): string {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, self::csv_header($parts, $include_email));
        foreach ($rows as $row) {
            fputcsv($stream, self::csv_row($row, $parts, $include_email));
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    /**
     * Write a set of progress-report rows to a temporary CSV file and
     * return its full path. Caller is responsible for deleting it once sent.
     */
    public static function write_csv_tempfile(array $rows, array $parts, string $filename_hint = 'report'): string {
        global $CFG;
        $csv      = self::rows_to_csv($rows, $parts);
        $temp_dir = $CFG->dataroot . '/temp/asyncwatch';
        if (!is_dir($temp_dir)) {
            @mkdir($temp_dir, $CFG->directorypermissions ?? 02777, true);
        }
        $path = $temp_dir . '/' . $filename_hint . '_' . time() . '_' . random_string(6) . '.csv';
        file_put_contents($path, $csv);
        return $path;
    }

    // -------------------------------------------------------------------------
    // CROSS-COURSE (GLOBAL) RULES
    // -------------------------------------------------------------------------

    /**
     * Courses that have at least one Part defined, with a part count each.
     * Used to populate the course picker on the cross-course rule form —
     * courses with no Parts would contribute nothing to any rule.
     *
     * @return array  Keyed by courseid: [id, coursename, partcount]
     */
    public static function get_courses_with_parts(): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT p.courseid AS id, c.fullname AS coursename, COUNT(p.id) AS partcount
               FROM {asyncwatch_parts} p
               JOIN {course} c ON c.id = p.courseid
              GROUP BY p.courseid, c.fullname
              ORDER BY c.fullname ASC"
        );
    }

    /**
     * Return all cross-course rules, deadline soonest first.
     */
    public static function get_global_rules(): array {
        global $DB;
        return $DB->get_records('asyncwatch_global_rules', [], 'deadline ASC');
    }

    /**
     * Return a single cross-course rule record.
     */
    public static function get_global_rule(int $ruleid): \stdClass {
        global $DB;
        return $DB->get_record('asyncwatch_global_rules', ['id' => $ruleid], '*', MUST_EXIST);
    }

    /**
     * Save (insert or update) a cross-course rule.
     */
    public static function save_global_rule(\stdClass $data): int {
        global $DB;
        $now   = time();
        $isnew = empty($data->id);
        self::stamp($data, $isnew);
        if (!$isnew) {
            $data->timemodified = $now;
            $DB->update_record('asyncwatch_global_rules', $data);
            $id = (int)$data->id;
        } else {
            $data->timecreated  = $now;
            $data->timemodified = $now;
            $id = (int)$DB->insert_record('asyncwatch_global_rules', $data);
        }
        $name = $DB->get_field('asyncwatch_global_rules', 'name', ['id' => $id]);
        if ($name !== false) {
            self::log_change($isnew ? 'created' : 'updated', 'global_rule', $id, $name,
                \context_system::instance());
        }
        return $id;
    }

    /**
     * Delete a cross-course rule and everything that hangs off it.
     */
    public static function delete_global_rule(int $ruleid): void {
        global $DB;
        $name = $DB->get_field('asyncwatch_global_rules', 'name', ['id' => $ruleid]);
        if ($name !== false) {
            self::log_change('deleted', 'global_rule', $ruleid, $name, \context_system::instance());
        }
        $DB->delete_records('asyncwatch_global_notifications',       ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_global_rule_overrides',      ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_global_rule_cohorts',        ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_global_rule_courses',        ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_global_rule_extra_recipients', ['ruleid' => $ruleid]);
        $DB->delete_records('asyncwatch_global_rules',                ['id'     => $ruleid]);
    }

    /**
     * Course ids a cross-course rule draws parts from.
     */
    public static function get_global_rule_courseids(int $ruleid): array {
        global $DB;
        $rows = $DB->get_records('asyncwatch_global_rule_courses', ['ruleid' => $ruleid], '', 'courseid');
        return array_map('intval', array_keys($rows));
    }

    /**
     * Replace all course assignments for a cross-course rule.
     */
    public static function set_global_rule_courses(int $ruleid, array $courseids): void {
        global $DB;
        $DB->delete_records('asyncwatch_global_rule_courses', ['ruleid' => $ruleid]);
        foreach (array_unique(array_map('intval', $courseids)) as $cid) {
            $DB->insert_record('asyncwatch_global_rule_courses', (object)['ruleid' => $ruleid, 'courseid' => $cid]);
        }
    }

    /**
     * Cohort ids a cross-course rule is targeted at. Empty = anyone
     * enrolled in the rule's courses (the v1 default).
     */
    public static function get_global_rule_cohortids(int $ruleid): array {
        global $DB;
        $rows = $DB->get_records('asyncwatch_global_rule_cohorts', ['ruleid' => $ruleid], '', 'cohortid');
        return array_map('intval', array_keys($rows));
    }

    /**
     * Replace all cohort targeting for a cross-course rule.
     */
    public static function set_global_rule_cohorts(int $ruleid, array $cohortids): void {
        global $DB;
        $DB->delete_records('asyncwatch_global_rule_cohorts', ['ruleid' => $ruleid]);
        foreach (array_unique(array_map('intval', $cohortids)) as $cid) {
            $DB->insert_record('asyncwatch_global_rule_cohorts', (object)['ruleid' => $ruleid, 'cohortid' => $cid]);
        }
    }

    /**
     * All site cohorts, id => name. Direct query rather than the cohort
     * API — this plugin doesn't need anything beyond id/name and avoids
     * depending on an exact core function signature.
     */
    public static function get_all_cohorts(): array {
        global $DB;
        return $DB->get_records('cohort', [], 'name ASC', 'id, name, idnumber');
    }

    /**
     * Cohorts visible to the current user for a specific course — for
     * course-scoped features (course-level rule Restrictions, group/cohort
     * Overrides). Unlike get_all_cohorts(), this respects Moodle's own
     * cohort visibility rules (category-level cohorts, the cohort
     * "visible" flag), rather than exposing every cohort on the entire
     * site to anyone who happens to have local/asyncwatch:manage in a
     * single course.
     *
     * Deliberately reimplemented directly against context/capability
     * primitives rather than calling cohort_get_visible_list() — that
     * function does not exist on Moodle 4.5 (removed/renamed at some
     * point after this was first written and tested against an earlier
     * version), and core\context's get_parent_context_ids()/
     * instance_by_id() plus has_capability() are far more stable,
     * long-standing APIs to depend on instead. The visibility rule
     * mirrors what that function used to do: a cohort is reachable from
     * a course if its own context is the course's category, an ancestor
     * category, or the system context; and if it's not marked visible,
     * it's only included when the current user holds
     * moodle/cohort:view in that cohort's own context.
     *
     * get_all_cohorts() is still the right call for the two genuinely
     * site-wide admin pages (globalrules.php, globaloverrides.php), which
     * are gated by local/asyncwatch:manageglobal — a real site-wide
     * capability with no course boundary to respect.
     *
     * @return array cohortid => stdClass{id, name}
     */
    public static function get_visible_cohorts_for_course(int $courseid): array {
        global $DB;

        $context     = \context_course::instance($courseid);
        $context_ids = $context->get_parent_context_ids(true); // Includes the course context itself.

        list($insql, $params) = $DB->get_in_or_equal($context_ids);
        $rows = $DB->get_records_sql(
            "SELECT id, name, contextid, visible FROM {cohort} WHERE contextid $insql",
            $params
        );

        $cohorts = [];
        foreach ($rows as $c) {
            if (!$c->visible) {
                $cohort_context = \context::instance_by_id($c->contextid);
                if (!has_capability('moodle/cohort:view', $cohort_context)) {
                    continue; // Hidden cohort, and this user has no override capability for it.
                }
            }
            $cohorts[(int)$c->id] = (object)['id' => (int)$c->id, 'name' => $c->name];
        }
        return $cohorts;
    }

    /**
     * Sum of Parts across a set of courses — the maximum a cross-course
     * rule's parts_required could sensibly be.
     */
    public static function total_parts_for_courses(array $courseids): int {
        if (empty($courseids)) return 0;
        $courses = self::get_courses_with_parts();
        $total = 0;
        foreach ($courseids as $cid) {
            $total += isset($courses[$cid]) ? (int)$courses[$cid]->partcount : 0;
        }
        return $total;
    }

    /**
     * Users in scope for a cross-course rule: union of enrolment across
     * the rule's courses, intersected with cohort membership if the rule
     * targets one or more cohorts (no cohorts = no restriction, v1 default).
     *
     * @return array [userid => stdClass{id, firstname, lastname, email, lastaccess}]
     */
    public static function get_global_rule_users(int $ruleid): array {
        global $DB;
        $courseids = self::get_global_rule_courseids($ruleid);
        if (empty($courseids)) return [];

        $users = [];
        foreach ($courseids as $cid) {
            // Ignore courses that no longer exist — a global rule can span
            // several courses, and one deleted course shouldn't stop the
            // rest of the rule's courses from being monitored. Without
            // IGNORE_MISSING this throws and, since that propagates past
            // this loop, would otherwise abort the whole rule.
            $context = \context_course::instance($cid, IGNORE_MISSING);
            if (!$context) continue;
            $enrolled = self::get_active_learners($context);
            foreach ($enrolled as $u) {
                $users[(int)$u->id] = $u; // union — de-duplicated by userid.
            }
        }

        $cohortids = self::get_global_rule_cohortids($ruleid);
        if (!empty($cohortids) && !empty($users)) {
            list($in_sql, $params) = $DB->get_in_or_equal($cohortids);
            $rows = $DB->get_records_sql(
                "SELECT DISTINCT userid AS id FROM {cohort_members} WHERE cohortid $in_sql",
                $params
            );
            $cohort_userids = array_map('intval', array_keys($rows));
            $users = array_intersect_key($users, array_flip($cohort_userids));
        }

        return $users;
    }

    /**
     * Bulk progress for a cross-course rule across all its courses, for a
     * given set of users — sums completed Parts per user across courses.
     *
     * @return array [userid => ['completed'=>int, 'total'=>int, 'parts'=>[partid=>bool]]]
     */
    public static function bulk_get_global_rule_progress(int $ruleid, array $userids): array {
        $courseids = self::get_global_rule_courseids($ruleid);
        $total     = self::total_parts_for_courses($courseids);

        $results = [];
        foreach ($userids as $uid) {
            $results[$uid] = ['completed' => 0, 'total' => $total, 'parts' => [], 'part_times' => []];
        }
        if (empty($userids) || empty($courseids)) return $results;

        foreach ($courseids as $cid) {
            $progress = self::bulk_get_user_progress($cid, $userids);
            foreach ($progress as $uid => $p) {
                $results[$uid]['completed'] += $p['completed'];
                // Merge this course's parts map into the combined one —
                // partids are unique across the whole plugin, so no clashes.
                $results[$uid]['parts'] = $results[$uid]['parts'] + $p['parts'];
                $results[$uid]['part_times'] = $results[$uid]['part_times'] + ($p['part_times'] ?? []);
            }
        }
        return $results;
    }

    /**
     * All Parts belonging to a rule's courses, each labelled with its
     * course so identically-named parts from different courses stay
     * distinguishable in a combined report/CSV.
     *
     * @return array  Keyed by partid: stdClass{id, name, courseid, coursename,
     *                label ("Course: Part", plain text)}
     */
    public static function get_global_rule_parts(int $ruleid): array {
        global $DB;
        $courseids = self::get_global_rule_courseids($ruleid);
        $parts = [];
        foreach ($courseids as $cid) {
            // A deleted course is skipped, not fatal (get_course() threw).
            $course = $DB->get_record('course', ['id' => $cid], 'id, fullname');
            if (!$course) {
                continue;
            }
            foreach (self::get_parts($cid) as $part) {
                $part->coursename = $course->fullname;
                $part->label      = format_string($course->fullname, true, ['escape' => false])
                    . ': ' . format_string($part->name, true, ['escape' => false]);
                $parts[$part->id]  = $part;
            }
        }
        return $parts;
    }

    /**
     * Cohort deadline overrides for a cross-course rule.
     */
    public static function get_global_rule_overrides(int $ruleid): array {
        global $DB;
        return $DB->get_records('asyncwatch_global_rule_overrides', ['ruleid' => $ruleid]);
    }

    /**
     * Save (insert or update) a cohort override for a cross-course rule.
     */
    public static function save_global_rule_override(\stdClass $data): int {
        global $DB;
        $now   = time();
        $isnew = empty($data->id);
        if (!$isnew) {
            $data->timemodified = $now;
            $DB->update_record('asyncwatch_global_rule_overrides', $data);
            $id = (int)$data->id;
        } else {
            $data->timecreated  = $now;
            $data->timemodified = $now;
            $id = (int)$DB->insert_record('asyncwatch_global_rule_overrides', $data);
        }
        self::log_override_change($isnew ? 'created' : 'updated', 'global_rule_override', $id);
        return $id;
    }

    /**
     * Delete a cohort override for a cross-course rule.
     */
    public static function delete_global_rule_override(int $overrideid): void {
        global $DB;
        self::log_override_change('deleted', 'global_rule_override', $overrideid);
        $DB->delete_records('asyncwatch_global_rule_overrides', ['id' => $overrideid]);
    }

    /**
     * Effective deadline/warn window for a user under a cross-course rule,
     * applying the best (latest-deadline) cohort override the user
     * belongs to, if any. Mirrors get_effective_deadline() for per-course
     * rules, keyed on cohort membership instead of course-group membership.
     */
    public static function get_global_effective_deadline(\stdClass $rule, int $userid): array {
        global $DB;
        $overrides = self::get_global_rule_overrides((int)$rule->id);
        if (empty($overrides)) {
            return self::effective_result($rule, null);
        }

        $cohortids = array_map(function($o) { return (int)$o->cohortid; }, $overrides);
        list($in_sql, $params) = $DB->get_in_or_equal($cohortids);
        $params[] = $userid;
        $member_rows = $DB->get_records_sql(
            "SELECT id, cohortid FROM {cohort_members} WHERE cohortid $in_sql AND userid = ?",
            $params
        );
        $member_cohortids = array_map(function($r) { return (int)$r->cohortid; }, $member_rows);

        $best = null;
        foreach ($overrides as $ov) {
            if (!in_array((int)$ov->cohortid, $member_cohortids)) continue;
            if ($best === null || (int)$ov->deadline > (int)$best->deadline) $best = $ov;
        }
        return self::effective_result($rule, $best);
    }

    /**
     * CSV header for the cross-course report. No per-part columns here —
     * unlike a per-course report, a rule's Parts can come from several
     * courses at once, so a wide per-part breakdown stops being readable.
     *
     * @param bool $include_email See csv_header()'s docblock.
     */
    public static function global_csv_header(bool $include_email = true, array $partlabels = []): array {
        $header = [
            get_string('rulename',              'local_asyncwatch'),
            get_string('learner',                'local_asyncwatch'),
        ];
        if ($include_email) {
            $header[] = 'Email';
        }
        return array_merge($header, [
            get_string('globalrule_col_courses', 'local_asyncwatch'),
            get_string('parts_complete',         'local_asyncwatch'),
            get_string('status',                 'local_asyncwatch'),
            get_string('rule_met_on',            'local_asyncwatch'),
            get_string('last_activity',          'local_asyncwatch'),
        ], array_map(function($label) {
            return get_string('part_completed_on', 'local_asyncwatch', $label);
        }, array_values($partlabels)));
    }

    /**
     * CSV data row for the cross-course report.
     * $row must have: rule, user, done, total, status, lastaccess, coursenames.
     *
     * @param bool $include_email See csv_row()'s docblock.
     */
    public static function global_csv_row(\stdClass $row, bool $include_email = true, array $partlabels = []): array {
        $line = [
            format_string($row->rule->name),
            fullname($row->user),
        ];
        if ($include_email) {
            $line[] = $row->user->email;
        }
        return self::csv_safe_row(array_merge($line, [
            implode(', ', $row->coursenames),
            $row->done . ' of ' . $row->total,
            get_string('status_' . $row->status, 'local_asyncwatch'),
            self::format_met_cell(self::rule_met_time($row->parts ?? [], $row->part_times ?? [],
                (int)$row->rule->parts_required)),
            $row->lastaccess ? userdate($row->lastaccess) : '—',
        ], self::part_date_cells($row, array_keys($partlabels))));
    }

    /**
     * Render cross-course report rows as CSV text.
     */
    public static function global_rows_to_csv(array $rows, bool $include_email = true, array $partlabels = []): string {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, self::global_csv_header($include_email, $partlabels));
        foreach ($rows as $row) {
            fputcsv($stream, self::global_csv_row($row, $include_email, $partlabels));
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    /**
     * Has a notification of this type already been sent for a cross-course
     * rule? Mirrors notification_already_sent() but against the separate
     * asyncwatch_global_notifications table.
     */
    /**
     * Cross-course counterpart to notification_already_sent() — same
     * $within_seconds behaviour, same reasoning.
     */
    public static function global_notification_already_sent(
        int $ruleid, int $userid, string $type, ?int $within_seconds = null, ?int $now = null
    ): bool {
        global $DB;
        $params = ['ruleid' => $ruleid, 'userid' => $userid, 'type' => $type];
        $select = "ruleid = :ruleid AND userid = :userid AND type = :type";
        if ($within_seconds !== null) {
            $select .= " AND timesent >= :since";
            // See notification_already_sent()'s comment — same reasoning.
            $params['since'] = ($now ?? time()) - $within_seconds;
        }
        return $DB->record_exists_select('asyncwatch_global_notifications', $select, $params);
    }

    /**
     * Record that a cross-course notification was sent.
     */
    public static function record_global_notification(int $ruleid, int $userid, string $type, ?int $now = null): void {
        global $DB;
        $DB->insert_record('asyncwatch_global_notifications', (object)[
            'ruleid'   => $ruleid,
            'userid'   => $userid,
            'type'     => $type,
            'timesent' => $now ?? time(),
        ]);
    }

    /**
     * Staff who receive cross-course rule report emails — one site-wide
     * list shared by every cross-course rule, same idea as the site-wide
     * email wording. Stored as JSON in plugin config rather than a new
     * table, since it's just a list of user ids.
     *
     * @return int[]
     */
    public static function get_global_staff_recipient_ids(): array {
        $raw = get_config('local_asyncwatch', 'global_staff_recipients');
        if (empty($raw)) return [];
        $ids = json_decode($raw, true);
        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * Replace the site-wide cross-course staff recipient list.
     */
    public static function set_global_staff_recipient_ids(array $userids): void {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        set_config('global_staff_recipients', json_encode($ids), 'local_asyncwatch');
    }

    /**
     * Additional staff recipients for one course-level rule's digest — on
     * top of the course-wide list (Notifications tab), never a
     * replacement for it. See set_rule_extra_recipients().
     */
    public static function get_rule_extra_recipient_ids(int $ruleid): array {
        global $DB;
        $rows = $DB->get_records('asyncwatch_rule_extra_recipients', ['ruleid' => $ruleid], '', 'userid');
        return array_map('intval', array_keys($rows));
    }

    public static function set_rule_extra_recipients(int $ruleid, array $userids): void {
        global $DB;
        $DB->delete_records('asyncwatch_rule_extra_recipients', ['ruleid' => $ruleid]);
        foreach (array_unique(array_map('intval', $userids)) as $uid) {
            $DB->insert_record('asyncwatch_rule_extra_recipients', (object)['ruleid' => $ruleid, 'userid' => $uid]);
        }
    }

    /**
     * A course's effective notification template — exactly what the
     * course's Notifications page displays, and what the scheduled task
     * sends. Used by both, so the two can't drift apart again.
     *
     * If the course has a saved template, that's returned with any empty
     * learner wording filled in from the built-in defaults. If it has
     * never been saved, an unsaved object (no id) holding the built-in
     * default wording and an empty staff recipient list is returned —
     * previously the task treated "never saved" as "send nothing at all",
     * even though the page showed this same default wording.
     *
     * Staff digest wording is NOT part of this — that's a site-wide admin
     * setting (see check_progress::send_staff_digest()).
     */
    public static function get_course_template(int $courseid): \stdClass {
        global $DB;
        $tpl = $DB->get_record('asyncwatch_ntpl', ['courseid' => $courseid]);
        if (!$tpl) {
            $tpl = (object)[
                'courseid'         => $courseid,
                'staff_recipients' => json_encode(['userids' => []]),
            ];
        }
        $defaults = [
            'learner_subject'         => 'tpl_learner_subject_default',
            'learner_body'            => 'tpl_learner_body_default',
            'learner_warning_subject' => 'tpl_learner_warning_subject_default',
            'learner_warning_body'    => 'tpl_learner_warning_body_default',
        ];
        foreach ($defaults as $field => $stringid) {
            if (empty($tpl->$field)) {
                $tpl->$field = get_string($stringid, 'local_asyncwatch');
            }
        }
        return $tpl;
    }

    /**
     * Userids on a course's Notifications-tab staff recipient list — the
     * "overseers" who see every rule in the course regardless of any
     * rule-specific additional recipients.
     */
    public static function get_course_staff_recipient_ids(int $courseid): array {
        global $DB;
        $tpl = $DB->get_record('asyncwatch_ntpl', ['courseid' => $courseid], 'staff_recipients');
        if (!$tpl) return [];
        $recipients = json_decode($tpl->staff_recipients ?? '{}', true) ?: [];
        return array_values(array_unique(array_map('intval', $recipients['userids'] ?? [])));
    }

    /**
     * Additional staff recipients for one cross-course rule's digest — on
     * top of the site-wide list, never a replacement for it.
     */
    public static function get_global_rule_extra_recipient_ids(int $ruleid): array {
        global $DB;
        $rows = $DB->get_records('asyncwatch_global_rule_extra_recipients', ['ruleid' => $ruleid], '', 'userid');
        return array_map('intval', array_keys($rows));
    }

    public static function set_global_rule_extra_recipients(int $ruleid, array $userids): void {
        global $DB;
        $DB->delete_records('asyncwatch_global_rule_extra_recipients', ['ruleid' => $ruleid]);
        foreach (array_unique(array_map('intval', $userids)) as $uid) {
            $DB->insert_record('asyncwatch_global_rule_extra_recipients', (object)['ruleid' => $ruleid, 'userid' => $uid]);
        }
    }

    /**
     * Write cross-course report rows to a temporary CSV file and return its
     * path. Mirrors write_csv_tempfile() but for the simpler global-rule
     * CSV shape (global_rows_to_csv()).
     *
     * @param array $partlabels partid => "Course: Part", for the per-part
     *        completion columns; empty for none
     */
    public static function write_global_csv_tempfile(array $rows, string $filename_hint = 'globalreport',
            array $partlabels = []): string {
        global $CFG;
        $csv      = self::global_rows_to_csv($rows, true, $partlabels);
        $temp_dir = $CFG->dataroot . '/temp/asyncwatch';
        if (!is_dir($temp_dir)) {
            @mkdir($temp_dir, $CFG->directorypermissions ?? 02777, true);
        }
        $path = $temp_dir . '/' . $filename_hint . '_' . time() . '_' . random_string(6) . '.csv';
        file_put_contents($path, $csv);
        return $path;
    }
}