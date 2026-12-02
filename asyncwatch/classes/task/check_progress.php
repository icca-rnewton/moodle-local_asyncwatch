<?php
/**
 * Scheduled task: check learner progress and dispatch notifications.
 *
 * Optimised for large cohorts — bulk-loads group memberships, overrides,
 * and notification state before the per-user loop to minimise DB queries.
 *
 * @package    local_asyncwatch
 * @copyright 2026 Inns of Court College of Advocacy (Part of COIC)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_asyncwatch\task;

defined('MOODLE_INTERNAL') || die();

use local_asyncwatch\helper;
use core\task\scheduled_task;

class check_progress extends scheduled_task {

    public function get_name(): string {
        return get_string('pluginname', 'local_asyncwatch') . ': Check Progress';
    }

    public function execute(): void {
        global $DB, $CFG;
        $now = time();

        // Load site name once for the whole run.
        $site_rec   = $DB->get_record('course', ['id' => SITEID], 'fullname');
        $site_name  = $site_rec ? $site_rec->fullname : $CFG->wwwroot;

        $rules = $DB->get_records('asyncwatch_rules', ['enabled' => 1]);
        foreach ($rules as $rule) {
            try {
                $this->process_rule($rule, $now, $site_name);
            } catch (\Throwable $e) {
                // One malformed/broken rule shouldn't take the rest of the
                // run down with it — log it (visible in Site admin >
                // Server > Tasks > Task logs) and move on to the next rule.
                mtrace("  AsyncWatch: rule {$rule->id} ('{$rule->name}') failed and was skipped this run: " . $e->getMessage());
            }
        }

        $global_rules = $DB->get_records('asyncwatch_global_rules', ['enabled' => 1]);
        foreach ($global_rules as $rule) {
            try {
                $this->process_global_rule($rule, $now, $site_name);
            } catch (\Throwable $e) {
                mtrace("  AsyncWatch: global rule {$rule->id} ('{$rule->name}') failed and was skipped this run: " . $e->getMessage());
            }
        }
    }

    private function process_rule(\stdClass $rule, int $now, string $site_name): void {
        global $DB;

        $courseid = (int)$rule->courseid;
        $context  = \context_course::instance($courseid);
        $all_students = helper::get_active_learners($context);

        if (empty($all_students)) return;

        $course      = $DB->get_record('course', ['id' => $courseid], 'id,fullname', MUST_EXIST);
        $parts       = helper::get_parts($courseid);
        $total_parts = count($parts);

        // ── Bulk load: group memberships for all students in this course ──────
        // One query instead of one per user.
        $user_ids = array_keys($all_students);
        list($in_sql, $params) = $DB->get_in_or_equal($user_ids);
        $params[] = $courseid;
        $membership_rows = $DB->get_records_sql(
            "SELECT gm.id, gm.userid, gm.groupid
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
              WHERE gm.userid $in_sql AND g.courseid = ?",
            $params
        );
        // Build map: userid => [groupid, ...]
        $user_groups = [];
        foreach ($membership_rows as $row) {
            $user_groups[$row->userid][] = (int)$row->groupid;
        }

        // ── Bulk load: cohort memberships (site-wide, not course-scoped) ──────
        list($in_sql_c, $params_c) = $DB->get_in_or_equal($user_ids);
        $cohort_membership_rows = $DB->get_records_sql(
            "SELECT id, userid, cohortid FROM {cohort_members} WHERE userid $in_sql_c",
            $params_c
        );
        $user_cohorts = []; // userid => [cohortid, ...]
        foreach ($cohort_membership_rows as $row) {
            $user_cohorts[$row->userid][] = (int)$row->cohortid;
        }

        // ── Restriction filter (inline on the rule — empty = everyone) ─────────
        $restrict_groupids  = helper::get_rule_restrict_groupids((int)$rule->id);
        $restrict_cohortids = helper::get_rule_restrict_cohortids((int)$rule->id);
        $students = $all_students;

        if (!empty($restrict_groupids) || !empty($restrict_cohortids)) {
            // Filter students using the pre-loaded group/cohort maps — a
            // student in EITHER a restricted group OR a restricted cohort
            // is in scope.
            $students = [];
            foreach ($all_students as $user) {
                $ugroups  = $user_groups[(int)$user->id]  ?? [];
                $ucohorts = $user_cohorts[(int)$user->id] ?? [];
                if (array_intersect($ugroups, $restrict_groupids) || array_intersect($ucohorts, $restrict_cohortids)) {
                    $students[$user->id] = $user;
                }
            }
        }

        if (empty($students)) return;

        // ── Bulk load: all overrides for this rule ────────────────────────────
        // One query instead of one per user.
        $overrides_raw = $DB->get_records('asyncwatch_rule_overrides', ['ruleid' => $rule->id]);
        // Map: groupid => override record
        $overrides_by_group = [];
        foreach ($overrides_raw as $ov) {
            $overrides_by_group[(int)$ov->groupid] = $ov;
        }

        $cohort_overrides_raw = $DB->get_records('asyncwatch_rule_cohort_overrides', ['ruleid' => $rule->id]);
        $overrides_by_cohort = [];
        foreach ($cohort_overrides_raw as $ov) {
            $overrides_by_cohort[(int)$ov->cohortid] = $ov;
        }

        // ── Bulk load: existing notifications for this rule ───────────────────
        // One query instead of two per user.
        $student_ids = array_keys($students);
        list($in_sql2, $params2) = $DB->get_in_or_equal($student_ids);
        $params2[] = (int)$rule->id;
        $notif_rows = $DB->get_records_sql(
            "SELECT id, userid, type FROM {asyncwatch_notifications}
              WHERE userid $in_sql2 AND ruleid = ?",
            $params2
        );
        // Build set: "userid:type" => true
        $already_sent = [];
        foreach ($notif_rows as $row) {
            $already_sent[$row->userid . ':' . $row->type] = true;
        }

        // ── Load template once ────────────────────────────────────────────────
        $needs_tpl = $rule->notify_learner_breach  || $rule->notify_staff_breach
                  || $rule->notify_learner_warning  || $rule->notify_staff_warning;
        // A course that has never saved its Notifications page still sends,
        // using the default wording that page displays — see
        // helper::get_course_template().
        $tpl = $needs_tpl ? helper::get_course_template($courseid) : null;
        if ($tpl && empty($tpl->id)) {
            mtrace("  AsyncWatch: rule {$rule->id} — course {$courseid} has no saved Notifications page, using the default learner wording and no course-wide staff recipients.");
        }

        // ── Bulk load: all user progress at once (3 queries regardless of cohort size) ──
        $all_progress = helper::bulk_get_user_progress($courseid, array_keys($students));

        // ── Bulk load: profile field sync state, if this rule targets one ─────
        $profile_fieldid = null;
        $profile_data    = [];
        $status_block    = empty($rule->profilefield) ? null
            : helper::course_profile_field_block_reason($rule->profilefield);
        if ($status_block) {
            mtrace("  AsyncWatch: rule {$rule->id}'s profile field '{$rule->profilefield}' "
                . ($status_block === 'locked' ? 'is locked' : 'is no longer on the course field allowlist')
                . " — skipping sync.");
        } else if (!empty($rule->profilefield)) {
            $profile_fieldid = helper::get_profile_field_id($rule->profilefield);
            if (!$profile_fieldid) {
                mtrace("  AsyncWatch: rule {$rule->id} targets profile field '{$rule->profilefield}' which no longer exists — skipping sync.");
            } else {
                $field_meta = helper::get_profile_field_meta($profile_fieldid);
                if (!$field_meta || !helper::profile_field_menu_compatible($field_meta)) {
                    mtrace("  AsyncWatch: rule {$rule->id}'s profile field '{$rule->profilefield}' is a dropdown that doesn't have all four status options configured — skipping sync rather than writing a value outside its own option list.");
                    $profile_fieldid = null;
                } else {
                    $profile_data = helper::bulk_get_profile_field_data($profile_fieldid, array_keys($students));
                }
            }
        }

        // ── Bulk load: parts-done field sync state, if this rule targets one ──
        list($parts_fieldid, $parts_data) = $this->load_parts_field(
            $rule, "rule {$rule->id}", array_keys($students), true);

        // ── Staff digest state ──────────────────────────────────────────────────
        // Staff notifications are one "report" email per rule per PERIOD
        // (with a CSV of affected students attached) rather than one email
        // per student, and not one per cron run either — the period comes
        // from the site-wide schedule in admin settings (daily/weekly/
        // monthly, with a configurable time). Dedup uses userid=0 as a
        // sentinel in asyncwatch_notifications, keyed on type
        // 'breach_staff' / 'warning_staff', and counts as "already sent
        // this period" if a row exists at or after the period's start.
        $staff_digest_window = $now - helper::staff_digest_period_start($now);
        $want_breach_digest  = (bool)$rule->notify_staff_breach;
        $want_warning_digest = (bool)$rule->notify_staff_warning;
        $breach_digest_sent  = $want_breach_digest
            && helper::notification_already_sent((int)$rule->id, 0, 'breach_staff', $staff_digest_window, $now);
        $warning_digest_sent = $want_warning_digest
            && helper::notification_already_sent((int)$rule->id, 0, 'warning_staff', $staff_digest_window, $now);

        $breach_rows  = [];
        $warning_rows = [];

        // ── Per-user loop — all lookups are now memory operations ─────────────
        foreach ($students as $user) {
            $userid = (int)$user->id;

            // Compute effective deadline from pre-loaded data.
            $eff = helper::effective_deadline_from_cache(
                $rule, $userid,
                $user_groups[$userid] ?? [], $overrides_by_group,
                $user_cohorts[$userid] ?? [], $overrides_by_cohort
            );

            $progress = $all_progress[$userid] ?? ['completed' => 0, 'total' => 0, 'parts' => []];
            $done     = $progress['completed'];
            $deadline = $eff['deadline'] ?? $rule->deadline;

            // Profile field sync — write the status label only if it has
            // actually changed since last run.
            if ($profile_fieldid) {
                $status   = helper::status_for_progress($rule, $done, $now, $deadline, $eff['warn_hours'] ?? 0, $eff['warn_parts_gap'] ?? null);
                $label    = get_string('status_' . $status, 'local_asyncwatch');
                $existing = $profile_data[$userid] ?? null;
                if (!$existing || $existing->data !== $label) {
                    helper::write_profile_field_value($userid, $profile_fieldid, $label, $existing);
                    mtrace("  AsyncWatch: profile field '{$rule->profilefield}' → \"{$label}\" for user {$userid} (rule {$rule->id})");
                }
            }

            // Parts-done field sync — same write-only-on-change rule.
            if ($parts_fieldid) {
                $this->sync_parts_field($parts_fieldid, $parts_data, $userid, $done,
                    $rule->partsfield, "rule {$rule->id}");
            }

            // Learner emails stay individual and personalised.
            $this->maybe_send_learner_breach(
                $rule, $user, $course, $done, $total_parts, $now,
                $tpl, $eff, $already_sent, $site_name
            );
            $this->maybe_send_learner_warning(
                $rule, $user, $course, $done, $total_parts, $now,
                $tpl, $eff, $already_sent, $site_name
            );

            // Collect rows for the staff digest(s), if not already sent this rule.
            // Routed through the same shared status function everything
            // else uses — see status_for_progress()'s docblock for why.
            $row_status = helper::status_for_progress($rule, $done, $now, $deadline, $eff['warn_hours'] ?? 0, $eff['warn_parts_gap'] ?? null);

            if (!$breach_digest_sent && $want_breach_digest && $row_status === 'breach') {
                $breach_rows[] = $this->build_csv_row($rule, $user, $done, $total_parts, 'breach', $progress['parts'], $progress['part_times'] ?? []);
            }

            if (!$warning_digest_sent && $want_warning_digest && $row_status === 'warning') {
                $warning_rows[] = $this->build_csv_row($rule, $user, $done, $total_parts, 'warning', $progress['parts'], $progress['part_times'] ?? []);
            }
        }

        // ── Send staff digests (one email per rule per type, CSV attached) ────
        if (!$breach_digest_sent && !empty($breach_rows) && $tpl) {
            $this->send_staff_digest($tpl, 'breach', $rule, $course, $parts, $breach_rows, $site_name, $now);
        }
        if (!$warning_digest_sent && !empty($warning_rows) && $tpl) {
            $this->send_staff_digest($tpl, 'warning', $rule, $course, $parts, $warning_rows, $site_name, $now);
        }
    }

    /**
     * Build a report row for CSV export, matching the shape helper::csv_row() expects.
     */
    private function build_csv_row(
        \stdClass $rule, \stdClass $user, int $done, int $total, string $status, array $partsmap,
        array $parttimes = []
    ): \stdClass {
        return (object)[
            'rule'       => $rule,
            'user'       => $user,
            'done'       => $done,
            'total'      => $total,
            'status'     => $status,
            'parts'      => $partsmap,
            'part_times' => $parttimes,
            'lastaccess' => $user->lastaccess ?? 0,
        ];
    }

    /**
     * Resolve and bulk-load a rule's parts-done profile field, shared by
     * course and cross-course rules. Returns [fieldid|null, data map].
     * A missing field, or one that isn't a text field, is logged and
     * skipped — never written to.
     *
     * @param \stdClass $rule Course or cross-course rule record
     * @param string $label For log lines, e.g. "rule 12" / "global rule 3"
     * @param array $userids Learners to preload existing values for
     * @return array [?int $fieldid, array $data]
     */
    private function load_parts_field(
        \stdClass $rule, string $label, array $userids, bool $is_course_rule = false
    ): array {
        if (empty($rule->partsfield)) {
            return [null, []];
        }
        // Course rules: enforce the admin allowlist and field locking at
        // the moment of writing — see helper::course_profile_field_block_reason().
        if ($is_course_rule && ($block = helper::course_profile_field_block_reason($rule->partsfield))) {
            mtrace("  AsyncWatch: {$label}'s parts-done profile field '{$rule->partsfield}' "
                . ($block === 'locked' ? 'is locked' : 'is no longer on the course field allowlist')
                . " — skipping parts sync.");
            return [null, []];
        }
        $fieldid = helper::get_profile_field_id($rule->partsfield);
        if (!$fieldid) {
            mtrace("  AsyncWatch: {$label} targets parts-done profile field '{$rule->partsfield}' which no longer exists — skipping parts sync.");
            return [null, []];
        }
        $meta = helper::get_profile_field_meta($fieldid);
        if (!$meta || !helper::profile_field_takes_count($meta)) {
            mtrace("  AsyncWatch: {$label}'s parts-done profile field '{$rule->partsfield}' isn't a text input or text area field — skipping parts sync.");
            return [null, []];
        }
        return [$fieldid, helper::bulk_get_profile_field_data($fieldid, $userids)];
    }

    /**
     * Write one learner's completed-parts count to the parts-done field,
     * only if it differs from what's already there.
     */
    private function sync_parts_field(
        int $fieldid, array $data, int $userid, int $done, string $shortname, string $label
    ): void {
        $value    = (string)$done;
        $existing = $data[$userid] ?? null;
        if (!$existing || $existing->data !== $value) {
            helper::write_profile_field_value($userid, $fieldid, $value, $existing);
            mtrace("  AsyncWatch: parts-done field '{$shortname}' → {$value} for user {$userid} ({$label})");
        }
    }

    /**
     * Send a single staff "report" email for a rule, with a CSV of the
     * affected students attached, to every configured staff recipient.
     *
     * Subject/body wording is a site-wide admin setting (Site administration
     * → Plugins → Local plugins → AsyncWatch), not per-course — there is one
     * generic template each for Behind and At-risk. Recipients are still
     * configured per course (asyncwatch_ntpl.staff_recipients).
     */
    private function send_staff_digest(
        \stdClass $tpl, string $type, \stdClass $rule, \stdClass $course,
        array $parts, array $rows, string $site_name, int $now
    ): void {
        $config_prefix = $type === 'warning' ? 'staff_warning' : 'staff_breach';
        $default_subject_key = $type === 'warning' ? 'tpl_staff_warning_subject_default' : 'tpl_staff_subject_default';
        $default_body_key    = $type === 'warning' ? 'tpl_staff_warning_body_default'    : 'tpl_staff_body_default';

        $subject_tpl = get_config('local_asyncwatch', $config_prefix . '_subject');
        $body_tpl    = get_config('local_asyncwatch', $config_prefix . '_body');
        if (!$subject_tpl) $subject_tpl = get_string($default_subject_key, 'local_asyncwatch');
        if (!$body_tpl)    $body_tpl    = get_string($default_body_key,    'local_asyncwatch');

        $recipients = json_decode($tpl->staff_recipients ?? '{}', true) ?: [];
        $user_ids   = array_map('intval', $recipients['userids'] ?? []);
        // Additional recipients are additive on top of the course-wide
        // list, never a replacement for it — anyone on the Notifications
        // tab's list always gets every rule's digest regardless of what's
        // configured here.
        $extra_ids  = helper::get_rule_extra_recipient_ids((int)$rule->id);
        $user_ids   = array_values(array_unique(array_merge($user_ids, $extra_ids)));
        if (empty($user_ids)) {
            mtrace("  AsyncWatch: {$type} staff digest for rule {$rule->id} has " . count($rows)
                . " affected student(s) but no staff recipients — add them on the course's Notifications page or the rule's own edit form.");
            return;
        }

        // Content is generated once and sent to every recipient, so there's
        // no single "the" recipient locale to use — falling back to the
        // first configured recipient as a reference point is still more
        // correct than the server's default language/timezone, and keeps
        // this on the same helper as the learner-facing notifications.
        $reference_user = \core_user::get_user($user_ids[0]);
        $vars = [
            '{{coursename}}'     => $course->fullname,
            '{{rulename}}'       => $rule->name,
            '{{deadline}}'       => $reference_user ? helper::user_date($rule->deadline, $reference_user) : userdate($rule->deadline),
            '{{sitename}}'       => $site_name,
            '{{affected_count}}' => count($rows),
        ];
        $subject = self::render_template($subject_tpl, $vars);
        $body    = self::render_template($body_tpl, $vars, true);
        if (!$subject || !$body) return;

        $csv_path   = helper::write_csv_tempfile($rows, $parts, 'asyncwatch_' . $type . '_rule' . $rule->id);
        $attachname = 'asyncwatch_' . $type . '_report_rule' . $rule->id . '_' . date('Ymd', $now) . '.csv';

        $sent = false;
        foreach ($user_ids as $uid) {
            $staff_user = \core_user::get_user($uid);
            if ($staff_user && $staff_user->suspended == 0) {
                if (helper::send_email_with_attachment($staff_user, $subject, $body, $csv_path, $attachname)) {
                    $sent = true;
                }
            }
        }
        @unlink($csv_path);

        if ($sent) {
            helper::record_notification((int)$rule->id, 0, $type . '_staff', $now);
            mtrace("  AsyncWatch: {$type} staff digest → " . count($user_ids)
                . " recipient(s), " . count($rows) . " affected student(s), rule {$rule->id}");
        }
    }

    // =========================================================================
    // CROSS-COURSE (GLOBAL) RULES
    //
    // Email wording is a site-wide admin setting (not per-course, since a
    // global rule has no single course), and staff recipients are one
    // site-wide list shared by every global rule (see globalrules.php's
    // "Staff recipients" screen). Dedup uses asyncwatch_global_notifications
    // — a separate table from the per-course one, to avoid ruleid collisions
    // between the two rule tables.
    // =========================================================================

    private function process_global_rule(\stdClass $rule, int $now, string $site_name): void {
        global $DB;

        $ruleid    = (int)$rule->id;
        $courseids = helper::get_global_rule_courseids($ruleid);
        if (empty($courseids)) return;

        $users = helper::get_global_rule_users($ruleid);
        if (empty($users)) return;

        $userids  = array_keys($users);
        $progress = helper::bulk_get_global_rule_progress($ruleid, $userids);

        // ── Bulk load: cohort overrides + membership for this rule ────────────
        $overrides = helper::get_global_rule_overrides($ruleid);
        $overrides_by_cohort = [];
        foreach ($overrides as $ov) {
            $overrides_by_cohort[(int)$ov->cohortid] = $ov;
        }
        $user_cohortids = [];
        if (!empty($overrides_by_cohort)) {
            list($in_sql1, $params1) = $DB->get_in_or_equal(array_keys($overrides_by_cohort));
            list($in_sql2, $params2) = $DB->get_in_or_equal($userids);
            $rows = $DB->get_records_sql(
                "SELECT id, userid, cohortid FROM {cohort_members} WHERE cohortid $in_sql1 AND userid $in_sql2",
                array_merge($params1, $params2)
            );
            foreach ($rows as $r) {
                $user_cohortids[(int)$r->userid][] = (int)$r->cohortid;
            }
        }

        // ── Bulk load: existing notifications for this rule ────────────────────
        list($in_sql3, $params3) = $DB->get_in_or_equal($userids);
        $params3[] = $ruleid;
        $notif_rows = $DB->get_records_sql(
            "SELECT id, userid, type FROM {asyncwatch_global_notifications}
              WHERE userid $in_sql3 AND ruleid = ?",
            $params3
        );
        $already_sent = [];
        foreach ($notif_rows as $row) {
            $already_sent[$row->userid . ':' . $row->type] = true;
        }

        $coursenames = [];
        foreach ($courseids as $cid) {
            // Same reasoning as get_global_rule_users() — a deleted course
            // shouldn't take the whole rule down. get_course() has no
            // ignore-missing option, so fetch just what's needed directly.
            $crec = $DB->get_record('course', ['id' => $cid], 'fullname');
            if ($crec) {
                $coursenames[] = format_string($crec->fullname);
            }
        }
        $courses_str = implode(', ', $coursenames);

        // See send_staff_digest()'s comment on the course-level equivalent
        // — same site-wide schedule, same reasoning.
        $staff_digest_window = $now - helper::staff_digest_period_start($now);
        $want_breach_digest  = (bool)$rule->notify_staff_breach;
        $want_warning_digest = (bool)$rule->notify_staff_warning;
        $breach_digest_sent  = $want_breach_digest
            && helper::global_notification_already_sent($ruleid, 0, 'breach_staff', $staff_digest_window, $now);
        $warning_digest_sent = $want_warning_digest
            && helper::global_notification_already_sent($ruleid, 0, 'warning_staff', $staff_digest_window, $now);

        // ── Bulk load: profile field sync state, if this rule targets one ─────
        $profile_fieldid = null;
        $profile_data    = [];
        if (!empty($rule->profilefield)) {
            $profile_fieldid = helper::get_profile_field_id($rule->profilefield);
            if (!$profile_fieldid) {
                mtrace("  AsyncWatch: global rule {$ruleid} targets profile field '{$rule->profilefield}' which no longer exists — skipping sync.");
            } else {
                $field_meta = helper::get_profile_field_meta($profile_fieldid);
                if (!$field_meta || !helper::profile_field_menu_compatible($field_meta)) {
                    mtrace("  AsyncWatch: global rule {$ruleid}'s profile field '{$rule->profilefield}' is a dropdown that doesn't have all four status options configured — skipping sync rather than writing a value outside its own option list.");
                    $profile_fieldid = null;
                } else {
                    $profile_data = helper::bulk_get_profile_field_data($profile_fieldid, $userids);
                }
            }
        }

        list($parts_fieldid, $parts_data) = $this->load_parts_field(
            $rule, "global rule {$ruleid}", $userids);

        $breach_rows  = [];
        $warning_rows = [];

        foreach ($users as $uid => $user) {
            $prog  = $progress[$uid] ?? ['completed' => 0, 'total' => 0];
            $done  = $prog['completed'];
            $total = $prog['total'];

            // Effective deadline/warning from the best cohort override this
            // user is in — shared resolver, same as the cross-course report.
            $eff        = helper::global_effective_from_cache($rule, $user_cohortids[$uid] ?? [], $overrides_by_cohort);
            $deadline   = $eff['deadline'];
            $warn_hours = $eff['warn_hours'];
            $parts_gap  = $eff['warn_parts_gap'];

            // Profile field sync — write the status label only if it has
            // actually changed since last run.
            if ($profile_fieldid) {
                $status   = helper::status_for_progress($rule, $done, $now, $deadline, $warn_hours, $parts_gap);
                $label    = get_string('status_' . $status, 'local_asyncwatch');
                $existing = $profile_data[$uid] ?? null;
                if (!$existing || $existing->data !== $label) {
                    helper::write_profile_field_value((int)$uid, $profile_fieldid, $label, $existing);
                    mtrace("  AsyncWatch: profile field '{$rule->profilefield}' → \"{$label}\" for user {$uid} (global rule {$ruleid})");
                }
            }

            if ($parts_fieldid) {
                $this->sync_parts_field($parts_fieldid, $parts_data, (int)$uid, $done,
                    $rule->partsfield, "global rule {$ruleid}");
            }

            $this->maybe_send_global_learner_breach(
                $rule, $user, $done, $total, $now, $deadline, $warn_hours, $parts_gap, $already_sent, $site_name, $courses_str
            );
            $this->maybe_send_global_learner_warning(
                $rule, $user, $done, $total, $now, $deadline, $warn_hours, $parts_gap, $already_sent, $site_name, $courses_str
            );

            // Same shared status function as the profile-field-sync block
            // just above, and everywhere else in this file — see
            // status_for_progress()'s docblock for why this used to be
            // hand-rolled separately here.
            $row_status = helper::status_for_progress($rule, $done, $now, $deadline, $warn_hours, $parts_gap);

            if (!$breach_digest_sent && $want_breach_digest && $row_status === 'breach') {
                $breach_rows[] = $this->build_global_csv_row($rule, $user, $done, $total, 'breach', $coursenames, $prog['parts'] ?? [], $prog['part_times'] ?? []);
            }
            if (!$warning_digest_sent && $want_warning_digest && $row_status === 'warning') {
                $warning_rows[] = $this->build_global_csv_row($rule, $user, $done, $total, 'warning', $coursenames, $prog['parts'] ?? [], $prog['part_times'] ?? []);
            }
        }

        if (!$breach_digest_sent && !empty($breach_rows)) {
            $this->send_global_staff_digest('breach', $rule, $breach_rows, $courses_str, $site_name, $now);
        }
        if (!$warning_digest_sent && !empty($warning_rows)) {
            $this->send_global_staff_digest('warning', $rule, $warning_rows, $courses_str, $site_name, $now);
        }
    }

    private function build_global_csv_row(
        \stdClass $rule, \stdClass $user, int $done, int $total, string $status, array $coursenames,
        array $partsmap = [], array $parttimes = []
    ): \stdClass {
        return (object)[
            'rule'        => $rule,
            'user'        => $user,
            'done'        => $done,
            'total'       => $total,
            'status'      => $status,
            'parts'       => $partsmap,
            'part_times'  => $parttimes,
            'lastaccess'  => $user->lastaccess ?? 0,
            'coursenames' => $coursenames,
        ];
    }

    private function build_global_vars(
        \stdClass $user, \stdClass $rule, int $done, int $total,
        int $deadline, string $site_name, string $courses_str
    ): array {
        return [
            '{{firstname}}'      => $user->firstname,
            '{{lastname}}'       => $user->lastname,
            '{{fullname}}'       => fullname($user),
            '{{email}}'          => $user->email,
            '{{courses}}'        => $courses_str,
            '{{parts_done}}'     => $done,
            '{{parts_required}}' => $rule->parts_required,
            '{{deadline}}'       => helper::user_date($deadline, $user),
            '{{rulename}}'       => $rule->name,
            '{{sitename}}'       => $site_name,
        ];
    }

    private function maybe_send_global_learner_breach(
        \stdClass $rule, \stdClass $user, int $done, int $total, int $now, int $deadline,
        int $warn_hours, ?int $parts_gap,
        array &$already_sent, string $site_name, string $courses_str
    ): void {
        if (!$rule->notify_learner_breach) return;
        // Full effective settings, not 0: in parts mode the band decides
        // At risk vs Behind at the deadline, so passing "no warning" here
        // would wrongly treat At risk learners as Behind.
        if (helper::status_for_progress($rule, $done, $now, $deadline, $warn_hours, $parts_gap) !== 'breach') return;

        $key = $user->id . ':breach';
        if (!empty($already_sent[$key])) return;

        $subject_tpl = get_config('local_asyncwatch', 'global_learner_breach_subject');
        $body_tpl    = get_config('local_asyncwatch', 'global_learner_breach_body');
        if (!$subject_tpl) $subject_tpl = get_string('tpl_global_learner_subject_default', 'local_asyncwatch');
        if (!$body_tpl)    $body_tpl    = get_string('tpl_global_learner_body_default',    'local_asyncwatch');

        $vars    = $this->build_global_vars($user, $rule, $done, $total, $deadline, $site_name, $courses_str);
        $subject = self::render_template($subject_tpl, $vars);
        $body    = self::render_template($body_tpl, $vars, true);
        if (!$subject || !$body) return;

        if (helper::send_message($user, $subject, $body)) {
            helper::record_global_notification((int)$rule->id, (int)$user->id, 'breach', $now);
            $already_sent[$key] = true;
            mtrace("  AsyncWatch: breach email → learner {$user->id} global rule {$rule->id}");
        }
    }

    private function maybe_send_global_learner_warning(
        \stdClass $rule, \stdClass $user, int $done, int $total, int $now, int $deadline, int $warn_hours,
        ?int $parts_gap, array &$already_sent, string $site_name, string $courses_str
    ): void {
        if (!$rule->notify_learner_warning) return;
        if (helper::status_for_progress($rule, $done, $now, $deadline, $warn_hours, $parts_gap) !== 'warning') return;

        $key = $user->id . ':warning';
        if (!empty($already_sent[$key])) return;

        $subject_tpl = get_config('local_asyncwatch', 'global_learner_warning_subject');
        $body_tpl    = get_config('local_asyncwatch', 'global_learner_warning_body');
        if (!$subject_tpl) $subject_tpl = get_string('tpl_global_learner_warning_subject_default', 'local_asyncwatch');
        if (!$body_tpl)    $body_tpl    = get_string('tpl_global_learner_warning_body_default',    'local_asyncwatch');

        $vars    = $this->build_global_vars($user, $rule, $done, $total, $deadline, $site_name, $courses_str);
        $subject = self::render_template($subject_tpl, $vars);
        $body    = self::render_template($body_tpl, $vars, true);
        if (!$subject || !$body) return;

        if (helper::send_message($user, $subject, $body)) {
            helper::record_global_notification((int)$rule->id, (int)$user->id, 'warning', $now);
            $already_sent[$key] = true;
            mtrace("  AsyncWatch: warning email → learner {$user->id} global rule {$rule->id}");
        }
    }

    private function send_global_staff_digest(
        string $type, \stdClass $rule, array $rows, string $courses_str, string $site_name, int $now
    ): void {
        $recipient_ids = helper::get_global_staff_recipient_ids();
        // Same additive reasoning as send_staff_digest() — see its comment.
        $extra_ids     = helper::get_global_rule_extra_recipient_ids((int)$rule->id);
        $recipient_ids = array_values(array_unique(array_merge($recipient_ids, $extra_ids)));
        if (empty($recipient_ids)) return;

        $config_prefix        = $type === 'warning' ? 'global_staff_warning' : 'global_staff_breach';
        $default_subject_key  = $type === 'warning' ? 'tpl_global_staff_warning_subject_default' : 'tpl_global_staff_subject_default';
        $default_body_key     = $type === 'warning' ? 'tpl_global_staff_warning_body_default'     : 'tpl_global_staff_body_default';

        $subject_tpl = get_config('local_asyncwatch', $config_prefix . '_subject');
        $body_tpl    = get_config('local_asyncwatch', $config_prefix . '_body');
        if (!$subject_tpl) $subject_tpl = get_string($default_subject_key, 'local_asyncwatch');
        if (!$body_tpl)    $body_tpl    = get_string($default_body_key,    'local_asyncwatch');

        // See send_staff_digest()'s comment — same reasoning, same reference-
        // recipient fallback.
        $reference_user = \core_user::get_user($recipient_ids[0]);
        $vars = [
            '{{courses}}'         => $courses_str,
            '{{rulename}}'        => $rule->name,
            '{{deadline}}'        => $reference_user ? helper::user_date($rule->deadline, $reference_user) : userdate($rule->deadline),
            '{{sitename}}'        => $site_name,
            '{{affected_count}}'  => count($rows),
        ];
        $subject = self::render_template($subject_tpl, $vars);
        $body    = self::render_template($body_tpl, $vars, true);
        if (!$subject || !$body) return;

        $partlabels = [];
        foreach (helper::get_global_rule_parts((int)$rule->id) as $gpart) {
            $partlabels[$gpart->id] = $gpart->label;
        }
        $csv_path   = helper::write_global_csv_tempfile($rows, 'asyncwatch_global_' . $type . '_rule' . $rule->id, $partlabels);
        $attachname = 'asyncwatch_global_' . $type . '_report_rule' . $rule->id . '_' . date('Ymd', $now) . '.csv';

        $sent = false;
        foreach ($recipient_ids as $uid) {
            $staff_user = \core_user::get_user($uid);
            if ($staff_user && $staff_user->suspended == 0) {
                if (helper::send_email_with_attachment($staff_user, $subject, $body, $csv_path, $attachname)) {
                    $sent = true;
                }
            }
        }
        @unlink($csv_path);

        if ($sent) {
            helper::record_global_notification((int)$rule->id, 0, $type . '_staff', $now);
            mtrace("  AsyncWatch: {$type} staff digest → " . count($recipient_ids)
                . " recipient(s), " . count($rows) . " affected student(s), global rule {$rule->id}");
        }
    }

    /**
     * Send the learner's personal "behind" email, if enabled and not already sent.
     * Staff are handled separately via send_staff_digest() — see process_rule().
     */
    private function maybe_send_learner_breach(
        \stdClass $rule, \stdClass $user, \stdClass $course,
        int $done, int $total, int $now, ?\stdClass $tpl,
        array $eff, array &$already_sent, string $site_name
    ): void {
        if (!$rule->notify_learner_breach || !$tpl || empty($tpl->learner_subject)) return;

        $deadline = $eff['deadline'] ?? $rule->deadline;
        if (helper::status_for_progress($rule, $done, $now, $deadline, $eff['warn_hours'] ?? 0, $eff['warn_parts_gap'] ?? null) !== 'breach') return;

        $key = $user->id . ':breach';
        if (!empty($already_sent[$key])) return;

        $vars    = $this->build_vars($user, $course, $rule, $done, $total, $deadline, $site_name);
        $subject = self::render_template($tpl->learner_subject, $vars);
        $body    = self::render_template($tpl->learner_body ?? '', $vars, true);
        if (!$subject || !$body) return;

        if (helper::send_message($user, $subject, $body, (int)$course->id)) {
            helper::record_notification((int)$rule->id, (int)$user->id, 'breach', $now);
            $already_sent[$key] = true;
            mtrace("  AsyncWatch: breach email → learner {$user->id} rule {$rule->id}");
        }
    }

    /**
     * Send the learner's personal "at risk" email, if enabled and not already sent.
     * Staff are handled separately via send_staff_digest() — see process_rule().
     */
    private function maybe_send_learner_warning(
        \stdClass $rule, \stdClass $user, \stdClass $course,
        int $done, int $total, int $now, ?\stdClass $tpl,
        array $eff, array &$already_sent, string $site_name
    ): void {
        if (!$rule->notify_learner_warning || !$tpl || empty($tpl->learner_warning_subject)) return;

        $deadline = $eff['deadline'] ?? $rule->deadline;
        if (helper::status_for_progress($rule, $done, $now, $deadline, $eff['warn_hours'] ?? 0, $eff['warn_parts_gap'] ?? null) !== 'warning') return;

        $key = $user->id . ':warning';
        if (!empty($already_sent[$key])) return;

        $vars    = $this->build_vars($user, $course, $rule, $done, $total, $deadline, $site_name);
        $subject = self::render_template($tpl->learner_warning_subject, $vars);
        $body    = self::render_template($tpl->learner_warning_body ?? '', $vars, true);
        if (!$subject || !$body) return;

        if (helper::send_message($user, $subject, $body, (int)$course->id)) {
            helper::record_notification((int)$rule->id, (int)$user->id, 'warning', $now);
            $already_sent[$key] = true;
            mtrace("  AsyncWatch: warning email → learner {$user->id} rule {$rule->id}");
        }
    }

    private function build_vars(
        \stdClass $user, \stdClass $course, \stdClass $rule,
        int $done, int $total, int $effective_deadline,
        string $site_name
    ): array {
        $deadline = $effective_deadline > 0 ? $effective_deadline : $rule->deadline;
        return [
            '{{firstname}}'      => $user->firstname,
            '{{lastname}}'       => $user->lastname,
            '{{fullname}}'       => fullname($user),
            '{{email}}'          => $user->email,
            '{{coursename}}'     => $course->fullname,
            '{{parts_done}}'     => $done,
            '{{parts_required}}' => $rule->parts_required,
            '{{deadline}}'       => helper::user_date($deadline, $user),
            '{{rulename}}'       => $rule->name,
            '{{sitename}}'       => $site_name,
        ];
    }

    /**
     * Substitute {{placeholder}} vars into a template.
     *
     * @param bool $escape_html Escape each substituted value with s()
     *             before inserting it. Used for HTML body templates,
     *             where an unescaped value (a learner's own profile name,
     *             a course full name — both user-editable) could break the
     *             HTML structure or inject markup into a stored, later-
     *             rendered notification. Left false for subjects and plain
     *             text, where HTML-escaping would incorrectly show literal
     *             "&amp;" etc.
     */
    public static function render_template(string $template, array $vars, bool $escape_html = false): string {
        if ($escape_html) {
            $vars = array_map(function($v) {
                return is_scalar($v) ? s((string)$v) : $v;
            }, $vars);
        }
        return str_replace(array_keys($vars), array_values($vars), $template);
    }
}