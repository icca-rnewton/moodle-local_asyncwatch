<?php
/**
 * AsyncWatch progress report.
 *
 * Uses Moodle's flexible_table for sortable columns without page reload.
 *
 * @package    local_asyncwatch
 * @copyright 2026 Inns of Court College of Advocacy (Part of COIC)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../config.php');
require_once($CFG->libdir . '/tablelib.php');

use local_asyncwatch\helper;

// ── Parameters ────────────────────────────────────────────────────────────────
$courseid         = required_param('courseid', PARAM_INT);
$filter_ruleid    = optional_param('ruleid',         0,  PARAM_INT);
$filter_userid    = optional_param('userid',         0,  PARAM_INT);
$filter_status    = optional_param('filterstatus',   '', PARAM_ALPHA);
$filter_groupid   = optional_param('filtergroupid',  0,  PARAM_INT);
$filter_cohortid  = optional_param('filtercohortid', 0,  PARAM_INT);
$filter_override  = optional_param('filteroverride', '', PARAM_ALPHA);
$download         = optional_param('download',       '', PARAM_ALPHA);

// ── Auth / context ────────────────────────────────────────────────────────────
$course  = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
$context = context_course::instance($courseid);

require_login($course);
require_capability('local/asyncwatch:viewreport', $context);

// ── Data ──────────────────────────────────────────────────────────────────────
$parts     = helper::get_parts($courseid);
$now       = time();
$all_rules = helper::get_rules($courseid);
$students  = helper::get_active_learners($context);

// ── Respect Separate Groups mode ────────────────────────────────────────────
// Without this, a teacher restricted to their own groups by Moodle's
// groups mode could still see (and CSV-export) every learner in the
// course through this report, bypassing the groups mode entirely.
if (groups_get_course_groupmode($course) == SEPARATEGROUPS
        && !has_capability('moodle/site:accessallgroups', $context)) {
    $viewer_groupids = array_keys(groups_get_all_groups($courseid, $USER->id));
    if (empty($viewer_groupids)) {
        $students = [];
    } else {
        list($in_sql, $in_params) = $DB->get_in_or_equal($viewer_groupids);
        $shared_userids = array_flip($DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {groups_members} WHERE groupid $in_sql",
            $in_params
        ));
        $students = array_intersect_key($students, $shared_userids);
    }
}

// Bulk-loaded in one pass (3 queries total) rather than one call per
// learner — on a 460-user course the per-user version was issuing
// hundreds of extra queries for a single page load.
$user_progress = helper::bulk_get_user_progress($courseid, array_map('intval', array_column($students, 'id')));

// ── Pre-load rule restriction + group/cohort memberships for filtering ─────────
// Mirrors the cron task's logic so the report only shows users against rules
// that actually apply to them (restricted rules → group/cohort members
// only; unrestricted rules → all enrolled users).
$rule_to_restrict_groupids  = []; // [ruleid => [groupid, ...]]
$rule_to_restrict_cohortids = []; // [ruleid => [cohortid, ...]]

// Also track every group/cohort actually referenced by ANY rule in this
// course — via a Restriction or an Override — so the filter dropdowns
// below only offer options that are actually relevant here, rather than
// every course group / every site cohort that happens to overlap with
// enrolment.
$relevant_groupids  = [];
$relevant_cohortids = [];

// Per-rule override maps, keyed the same way check_progress.php keys them
// (groupid/cohortid => override record) — built here once per rule so the
// per-user loop below can resolve each learner's effective deadline from
// memory instead of running fresh override queries for every (user, rule)
// pair, which is what made this page slow on larger courses.
$rule_to_overrides_by_group  = []; // [ruleid => [groupid => override]]
$rule_to_overrides_by_cohort = []; // [ruleid => [cohortid => override]]

foreach ($all_rules as $rule) {
    $rid = (int)$rule->id;

    $rule_to_restrict_groupids[$rid]  = helper::get_rule_restrict_groupids($rid);
    $rule_to_restrict_cohortids[$rid] = helper::get_rule_restrict_cohortids($rid);
    foreach ($rule_to_restrict_groupids[$rid]  as $gid) $relevant_groupids[$gid]  = true;
    foreach ($rule_to_restrict_cohortids[$rid] as $cid) $relevant_cohortids[$cid] = true;

    $rule_to_overrides_by_group[$rid]  = [];
    foreach (helper::get_rule_overrides($rid) as $ov) {
        $relevant_groupids[(int)$ov->groupid] = true;
        $rule_to_overrides_by_group[$rid][(int)$ov->groupid] = $ov;
    }
    $rule_to_overrides_by_cohort[$rid] = [];
    foreach (helper::get_rule_cohort_overrides($rid) as $ov) {
        $relevant_cohortids[(int)$ov->cohortid] = true;
        $rule_to_overrides_by_cohort[$rid][(int)$ov->cohortid] = $ov;
    }
}

// Pre-load all user group memberships in one query.
$all_user_ids = array_keys($students);
$user_groupids = [];
if (!empty($all_user_ids)) {
    list($in_sql, $in_params) = $DB->get_in_or_equal($all_user_ids);
    $in_params[] = $courseid;
    $gm_rows = $DB->get_records_sql(
        "SELECT gm.id, gm.userid, gm.groupid
           FROM {groups_members} gm
           JOIN {groups} g ON g.id = gm.groupid
          WHERE gm.userid $in_sql AND g.courseid = ?",
        $in_params
    );
    foreach ($gm_rows as $gm) {
        $user_groupids[(int)$gm->userid][] = (int)$gm->groupid;
    }
}

// Pre-load all user cohort memberships in one query (site-wide, no course filter).
$user_cohortids_map = [];
if (!empty($all_user_ids)) {
    list($in_sql_c, $in_params_c) = $DB->get_in_or_equal($all_user_ids);
    $cm_rows = $DB->get_records_sql(
        "SELECT id, userid, cohortid FROM {cohort_members} WHERE userid $in_sql_c",
        $in_params_c
    );
    foreach ($cm_rows as $cm) {
        $user_cohortids_map[(int)$cm->userid][] = (int)$cm->cohortid;
    }
}

$all_rows = [];
foreach ($all_rules as $rule) {
    $restrict_groupids  = $rule_to_restrict_groupids[$rule->id]  ?? [];
    $restrict_cohortids = $rule_to_restrict_cohortids[$rule->id] ?? [];

    foreach ($students as $user) {
        $uid        = (int)$user->id;
        $ugroups    = $user_groupids[$uid] ?? [];
        $ucohorts   = $user_cohortids_map[$uid] ?? [];

        // Apply the same filtering the cron uses: restricted rules only
        // apply to users in the rule's restricted groups OR cohorts.
        if ((!empty($restrict_groupids) || !empty($restrict_cohortids))
                && !array_intersect($ugroups, $restrict_groupids)
                && !array_intersect($ucohorts, $restrict_cohortids)) {
            continue;
        }

        $prog   = $user_progress[$uid];
        $done   = $prog['completed'];
        $eff    = helper::effective_deadline_from_cache(
            $rule, $uid,
            $ugroups, $rule_to_overrides_by_group[$rule->id]  ?? [],
            $ucohorts, $rule_to_overrides_by_cohort[$rule->id] ?? []
        );
        $status = helper::status_for_progress($rule, $done, $now, $eff['deadline'], $eff['warn_hours'], $eff['warn_parts_gap']);

        $all_rows[] = (object)[
            'rule'          => $rule,
            'user'          => $user,
            'done'          => $done,
            'total'         => $prog['total'],
            'status'        => $status,
            'parts'         => $prog['parts'],
            'part_times'    => $prog['part_times'] ?? [],
            'met'           => helper::rule_met_time($prog['parts'], $prog['part_times'] ?? [], (int)$rule->parts_required),
            'lastaccess'    => $user->lastaccess,
            'eff_deadline'  => $eff['deadline'],
            'has_override'  => $eff['override'] !== null,
            'override_warn' => $eff['override'] ? (int)$eff['override']->warn_hours : null,
            'groupids'      => $ugroups,
            'cohortids'     => $ucohorts,
        ];
    }
}

// ── Filter ────────────────────────────────────────────────────────────────────
$rows = array_filter($all_rows, function($r) use (
    $filter_ruleid, $filter_userid, $filter_status,
    $filter_override, $filter_groupid, $filter_cohortid
) {
    if ($filter_ruleid    && (int)$r->rule->id !== $filter_ruleid) return false;
    if ($filter_userid    && (int)$r->user->id !== $filter_userid) return false;
    if ($filter_status    && $r->status        !== $filter_status) return false;
    if ($filter_override === 'override' && !$r->has_override) return false;
    if ($filter_override === 'default'  &&  $r->has_override) return false;
    if ($filter_groupid  && !in_array((string)$filter_groupid,  array_map('strval', $r->groupids  ?? []))) return false;
    if ($filter_cohortid && !in_array((string)$filter_cohortid, array_map('strval', $r->cohortids ?? []))) return false;
    return true;
});

// ── CSV export ────────────────────────────────────────────────────────────────
// Shared with the automated staff digest emails sent from check_progress — see
// helper::csv_header() / helper::csv_row() / helper::rows_to_csv().
// Email is only included if the CURRENT viewer actually has permission to
// see identity fields in this context — this export was previously
// including learner email addresses regardless of that permission.
$can_view_email = has_capability('moodle/site:viewuseridentity', $context)
    && in_array('email', array_filter(explode(',', $CFG->showuseridentity ?? '')), true);

if ($download === 'csv') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="asyncwatch_report_' . $courseid . '_' . date('Ymd') . '.csv"');
    echo helper::rows_to_csv($rows, $parts, $can_view_email);
    exit;
}

// ── Page setup ────────────────────────────────────────────────────────────────
$pageurl = new moodle_url('/local/asyncwatch/report.php', ['courseid' => $courseid]);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_course($course);
$PAGE->set_title(get_string('report', 'local_asyncwatch'));
$PAGE->set_heading($course->fullname);
$PAGE->set_pagelayout('incourse');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('report', 'local_asyncwatch'));

// Tab bar.
$manage_url = new moodle_url('/local/asyncwatch/manage.php', ['courseid' => $courseid]);
$tabs = [
    new tabobject('parts',         new moodle_url($manage_url, ['tab' => 'parts']),  get_string('tab_parts',         'local_asyncwatch')),
    new tabobject('rules',         new moodle_url($manage_url, ['tab' => 'rules']),  get_string('tab_rules',         'local_asyncwatch')),
    new tabobject('report',        $pageurl,                                                                          get_string('tab_report',        'local_asyncwatch')),
    new tabobject('notifications', new moodle_url('/local/asyncwatch/notifications.php', ['courseid' => $courseid]), get_string('tab_notifications', 'local_asyncwatch')),
];
echo $OUTPUT->tabtree($tabs, 'report');

// Activities in parts that have been deleted or had completion turned off
// since the part was set up: ignored by the progress calculation, listed
// here so staff can decide whether to change the part or rule.
echo helper::render_untracked_notice($courseid);

if (empty($students)) {
    echo $OUTPUT->notification(get_string('noenrolments', 'local_asyncwatch'), 'info');
    echo $OUTPUT->footer();
    exit;
}

if (empty($all_rules)) {
    echo $OUTPUT->notification(get_string('norules', 'local_asyncwatch'), 'info');
    echo $OUTPUT->footer();
    exit;
}

// ── Filter bar ────────────────────────────────────────────────────────────────
$filter_url = new moodle_url($pageurl, ['courseid' => $courseid]);
echo '<form method="get" action="' . $filter_url->out(false) . '" class="mb-4">';
echo '<input type="hidden" name="courseid" value="' . (int)$courseid . '">';
echo '<div class="d-flex flex-wrap align-items-end mb-2">';

// Rule filter.
echo '<div class="mr-2 mb-2"><label class="d-block small font-weight-bold mb-1" for="filter_ruleid">' . get_string('filter_rule', 'local_asyncwatch') . '</label>';
echo '<select name="ruleid" id="filter_ruleid" class="custom-select me-2 mb-2">';
echo '<option value="0">' . get_string('all_rules', 'local_asyncwatch') . '</option>';
foreach ($all_rules as $rule) {
    $sel = ($filter_ruleid === (int)$rule->id) ? ' selected' : '';
    echo '<option value="' . (int)$rule->id . '"' . $sel . '>' . s(format_string($rule->name)) . '</option>';
}
echo '</select></div>';

// User filter.
echo '<div class="mr-2 mb-2"><label class="d-block small font-weight-bold mb-1" for="filter_userid">' . get_string('filter_user', 'local_asyncwatch') . '</label>';
echo '<select name="userid" id="filter_userid" class="custom-select me-2 mb-2">';
echo '<option value="0">' . get_string('all_users', 'local_asyncwatch') . '</option>';
foreach ($students as $user) {
    $sel = ($filter_userid === (int)$user->id) ? ' selected' : '';
    echo '<option value="' . (int)$user->id . '"' . $sel . '>' . s(fullname($user)) . '</option>';
}
echo '</select></div>';

// Override filter.
echo '<div class="mr-2 mb-2"><label class="d-block small font-weight-bold mb-1" for="filter_override">' . get_string('filter_override', 'local_asyncwatch') . '</label>';
echo '<select name="filteroverride" id="filter_override" class="custom-select me-2 mb-2">';
foreach ([
    ''         => get_string('filter_override_all',     'local_asyncwatch'),
    'override' => get_string('filter_override_active',  'local_asyncwatch'),
    'default'  => get_string('filter_override_default', 'local_asyncwatch'),
] as $val => $label) {
    $sel = ($filter_override === $val) ? ' selected' : '';
    echo '<option value="' . s($val) . '"' . $sel . '>' . s($label) . '</option>';
}
echo '</select></div>';

// Group filter — only offer groups actually referenced by a Restriction or
// Override on one of this course's rules (not every course group).
$all_groups_for_filter = array_filter(
    groups_get_all_groups($courseid),
    fn($g) => isset($relevant_groupids[(int)$g->id])
);
if (!empty($all_groups_for_filter)) {
    echo '<div class="mr-2 mb-2"><label class="d-block small font-weight-bold mb-1" for="filter_groupid">' . get_string('filter_group', 'local_asyncwatch') . '</label>';
    echo '<select name="filtergroupid" id="filter_groupid" class="custom-select me-2 mb-2">';
    echo '<option value="0">' . get_string('filter_group_all', 'local_asyncwatch') . '</option>';
    foreach ($all_groups_for_filter as $g) {
        $sel = ($filter_groupid === (int)$g->id) ? ' selected' : '';
        echo '<option value="' . (int)$g->id . '"' . $sel . '>' . s(format_string($g->name)) . '</option>';
    }
    echo '</select></div>';
}

// Cohort filter — only offer cohorts that are both (a) actually referenced
// by a Restriction or Override on one of this course's rules, and (b) have
// at least one enrolled student in them, so the list never fills up with
// irrelevant site cohorts.
$cohorts_present = [];
foreach ($user_cohortids_map as $cids) {
    foreach ($cids as $cid) {
        $cohorts_present[$cid] = true;
    }
}
$cohorts_present = array_intersect_key($cohorts_present, $relevant_cohortids);
if (!empty($cohorts_present)) {
    $all_cohorts_for_filter = helper::get_all_cohorts();
    echo '<div class="mr-2 mb-2"><label class="d-block small font-weight-bold mb-1" for="filter_cohortid">' . get_string('filter_cohort', 'local_asyncwatch') . '</label>';
    echo '<select name="filtercohortid" id="filter_cohortid" class="custom-select me-2 mb-2">';
    echo '<option value="0">' . get_string('filter_cohort_all', 'local_asyncwatch') . '</option>';
    foreach ($all_cohorts_for_filter as $ch) {
        if (!isset($cohorts_present[(int)$ch->id])) continue;
        $sel = ($filter_cohortid === (int)$ch->id) ? ' selected' : '';
        echo '<option value="' . (int)$ch->id . '"' . $sel . '>' . s(format_string($ch->name)) . '</option>';
    }
    echo '</select></div>';
}

// Status filter.
echo '<div class="mr-2 mb-2"><label class="d-block small font-weight-bold mb-1" for="filter_status">' . get_string('filter_status', 'local_asyncwatch') . '</label>';
echo '<select name="filterstatus" id="filter_status" class="custom-select me-2 mb-2">';
foreach ([
    ''          => get_string('filter_status_all',       'local_asyncwatch'),
    'completed' => get_string('filter_status_completed', 'local_asyncwatch'),
    'ok'        => get_string('filter_status_ok',        'local_asyncwatch'),
    'warning'   => get_string('filter_status_warning',   'local_asyncwatch'),
    'breach'    => get_string('filter_status_breach',    'local_asyncwatch'),
] as $val => $label) {
    $sel = ($filter_status === $val) ? ' selected' : '';
    echo '<option value="' . s($val) . '"' . $sel . '>' . s($label) . '</option>';
}
echo '</select></div>';

// Build the CSV export URL from the current filters — shared with the
// button below and with the staff digest emails (helper::rows_to_csv()).
$csv_params = ['courseid' => $courseid, 'download' => 'csv'];
if ($filter_ruleid)    $csv_params['ruleid']        = $filter_ruleid;
if ($filter_userid)    $csv_params['userid']        = $filter_userid;
if ($filter_status)    $csv_params['filterstatus']  = $filter_status;
if ($filter_groupid)   $csv_params['filtergroupid'] = $filter_groupid;
if ($filter_cohortid)  $csv_params['filtercohortid']= $filter_cohortid;
if ($filter_override)  $csv_params['filteroverride']= $filter_override;
$csv_url = new moodle_url('/local/asyncwatch/report.php', $csv_params);

echo '<div class="mb-2">';
echo '<button type="submit" class="btn btn-primary me-2 mb-2">' . get_string('applyfilter', 'local_asyncwatch') . '</button>';
echo html_writer::link($csv_url, get_string('exportcsv', 'local_asyncwatch'), ['class' => 'btn btn-secondary me-2 mb-2']);
if ($filter_ruleid || $filter_userid || $filter_status || $filter_override || $filter_groupid || $filter_cohortid) {
    echo ' <a href="' . $pageurl->out(false) . '" class="btn btn-link btn-sm">' . get_string('clearfilter', 'local_asyncwatch') . '</a>';
}
echo '</div>';
echo '</div></form>';

// ── Summary dashboard ────────────────────────────────────────────────────────
// Card counts should reflect every active filter EXCEPT the status pills
// themselves — otherwise clicking "Behind" makes every other pill show 0,
// since the underlying rows would already be filtered down to breach-only.
$rows_for_summary = array_filter($all_rows, function($r) use (
    $filter_ruleid, $filter_userid, $filter_override,
    $filter_groupid, $filter_cohortid
) {
    if ($filter_ruleid    && (int)$r->rule->id !== $filter_ruleid) return false;
    if ($filter_userid    && (int)$r->user->id !== $filter_userid) return false;
    if ($filter_override === 'override' && !$r->has_override) return false;
    if ($filter_override === 'default'  &&  $r->has_override) return false;
    if ($filter_groupid  && !in_array((string)$filter_groupid,  array_map('strval', $r->groupids  ?? []))) return false;
    if ($filter_cohortid && !in_array((string)$filter_cohortid, array_map('strval', $r->cohortids ?? []))) return false;
    return true;
});

if (!empty($rows_for_summary)) {
    // Aggregate counts per rule.
    $rule_stats = []; // [ruleid => ['rule'=>, 'completed'=>, 'ok'=>, 'warning'=>, 'breach'=>, 'total'=>]]
    foreach ($rows_for_summary as $row) {
        $rid = (int)$row->rule->id;
        if (!isset($rule_stats[$rid])) {
            $rule_stats[$rid] = [
                'rule'      => $row->rule,
                'completed' => 0,
                'ok'        => 0,
                'warning'   => 0,
                'breach'    => 0,
                'total'     => 0,
                'overrides' => 0,
            ];
        }
        $rule_stats[$rid][$row->status]++;
        $rule_stats[$rid]['total']++;
        if ($row->has_override) $rule_stats[$rid]['overrides']++;
    }

    $status_colors = [
        'completed' => '#28a745',
        'ok'        => '#17a2b8',
        'warning'   => '#ffc107',
        'breach'    => '#dc3545',
    ];
    $status_labels = [
        'completed' => get_string('status_completed', 'local_asyncwatch'),
        'ok'        => get_string('status_ok',        'local_asyncwatch'),
        'warning'   => get_string('status_warning',   'local_asyncwatch'),
        'breach'    => get_string('status_breach',    'local_asyncwatch'),
    ];

    echo '<div class="aw-summary-dashboard mb-4">';
    echo '<style>
.aw-rule-card { transition: box-shadow 0.15s ease, border-color 0.15s ease; cursor: pointer; }
.aw-rule-card:hover { border-color: #0D3C6F; box-shadow: 0 2px 8px rgba(0,0,0,0.15); }
.aw-pill-badge { transition: filter 0.15s ease; }
.aw-pill-link:hover .aw-pill-badge { filter: brightness(0.85); }
</style>';
    echo '<div class="d-flex align-items-center justify-content-between mb-2">';
    echo '<span class="font-weight-bold text-muted small" style="text-transform:uppercase;letter-spacing:0.05em;">Rule Summary</span>';
    echo '<button type="button" id="aw-summary-toggle" class="btn btn-sm btn-link p-0" style="font-size:0.85em;">Hide summary</button>';
    echo '</div>';
    echo '<div id="aw-summary-cards">';
    echo '<div class="d-flex flex-wrap" style="gap:1rem;">';

    foreach ($rule_stats as $rid => $st) {
        $rule   = $st['rule'];
        $total  = $st['total'];
        $base_url = new moodle_url($pageurl, ['courseid' => $courseid, 'ruleid' => $rid]);

        // If we're already scoped to exactly this rule with no other filters
        // active, the card has nowhere further to take you — so instead of a
        // no-op self-link, clicking it again clears the rule filter and goes
        // back to the full "all rules" dashboard. Otherwise it scopes down
        // to just this rule (dropping status/group/override/etc.), which is
        // the "go up a level" behaviour for a status-pill or override click.
        $already_just_this_rule = ($filter_ruleid === $rid)
            && $filter_status === '' && $filter_userid === 0
            && $filter_override === ''
            && $filter_groupid === 0 && $filter_cohortid === 0;
        $card_target = $already_just_this_rule
            ? new moodle_url($pageurl, ['courseid' => $courseid])
            : $base_url;
        $card_label = $already_just_this_rule
            ? get_string('card_show_all_rules', 'local_asyncwatch')
            : format_string($rule->name);

        echo '<div class="card aw-rule-card" style="min-width:220px;flex:1 1 220px;max-width:340px;position:relative;">';
        // Whole-card click target — sits behind everything else so the pills,
        // override badge, and progress-bar segments (which link to a more
        // specific filter) remain independently clickable on top of it.
        echo '<a href="' . s($card_target->out(false)) . '" aria-label="' . s($card_label) . '"'
           . ' title="' . s($card_label) . '"'
           . ' style="position:absolute;top:0;left:0;right:0;bottom:0;z-index:1;"></a>';
        echo '<div class="card-header py-2 px-3" style="background:#f8f9fa;">';
        echo '<div class="font-weight-bold" style="font-size:0.9em;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="' . s(format_string($rule->name)) . '">';
        echo s(format_string($rule->name));
        if (!$rule->enabled) {
            echo ' <span class="badge badge-secondary bg-secondary" style="font-size:0.75em;">' . get_string('rule_disabled_badge', 'local_asyncwatch') . '</span>';
        }
        echo '</div>';
        echo '<div class="d-flex align-items-center mt-1" style="gap:0.4rem;">';
        echo '<span class="text-muted" style="font-size:0.78em;">' . $total . ' ' . ($total === 1 ? get_string('learner', 'local_asyncwatch') : get_string('learners', 'local_asyncwatch')) . '</span>';
        if ($st['overrides'] > 0) {
            $ov_link = (new moodle_url($base_url, ['filteroverride' => 'override']))->out(false);
            echo '<a href="' . s($ov_link) . '" style="text-decoration:none;position:relative;z-index:2;">';
            echo '<span class="badge badge-warning bg-warning" style="font-size:0.72em;font-weight:600;">' . $st['overrides'] . ' override' . ($st['overrides'] === 1 ? '' : 's') . ' active</span>';
            echo '</a>';
        }
        echo '</div>';
        echo '</div>';

        echo '<div class="card-body p-2">';

        // Stacked progress bar.
        echo '<div style="display:flex;height:10px;border-radius:4px;overflow:hidden;margin-bottom:0.5rem;">';
        foreach ($status_colors as $skey => $color) {
            $count = $st[$skey];
            if ($count === 0 || $total === 0) continue;
            $pct   = round(100 * $count / $total, 2);
            $link  = (new moodle_url($base_url, ['filterstatus' => $skey]))->out(false);
            echo '<a href="' . s($link) . '" title="' . s($status_labels[$skey] . ': ' . $count) . '"'
               . ' style="display:block;width:' . $pct . '%;background:' . $color . ';height:100%;position:relative;z-index:2;"></a>';
        }
        echo '</div>';

        // Count pills.
        echo '<div class="d-flex flex-wrap" style="gap:0.3rem;">';
        foreach ($status_colors as $skey => $color) {
            $count = $st[$skey];
            $link  = (new moodle_url($base_url, ['filterstatus' => $skey]))->out(false);
            // Fade a pill only when some status filter is active and this
            // isn't the selected one — never fade based on a zero count, so
            // the unfiltered view always shows every pill at full strength.
            $opacity = ($filter_status !== '' && $filter_status !== $skey) ? 'opacity:0.35;' : '';
            echo '<a href="' . s($link) . '" class="aw-pill-link" style="text-decoration:none;position:relative;z-index:2;' . $opacity . '">';
            echo '<span class="aw-pill-badge" style="display:inline-flex;align-items:center;background:' . $color . ';color:' . ($skey === 'warning' ? '#333' : '#fff') . ';border-radius:3px;padding:1px 6px;font-size:0.75em;font-weight:600;white-space:nowrap;">';
            echo s($count) . ' ' . s($status_labels[$skey]);
            echo '</span></a>';
        }
        echo '</div>';

        echo '</div></div>'; // card-body / card
    }

    echo '</div></div></div>'; // d-flex / aw-summary-cards / aw-summary-dashboard
    echo '<script>
(function() {
    var btn   = document.getElementById("aw-summary-toggle");
    var cards = document.getElementById("aw-summary-cards");
    if (!btn || !cards) return;
    btn.addEventListener("click", function() {
        if (cards.style.display === "none") {
            cards.style.display = "";
            btn.textContent = "Hide summary";
        } else {
            cards.style.display = "none";
            btn.textContent = "Show summary";
        }
    });
})();
</script>';
}

// ── Flexible table ────────────────────────────────────────────────────────────
if (empty($rows)) {
    echo $OUTPUT->notification(get_string('noresults', 'local_asyncwatch'), 'info');
} else {
    // Preserve filter params in table sort URLs.
    $filter_params = array_filter([
        'courseid'       => $courseid,
        'ruleid'         => $filter_ruleid,
        'userid'         => $filter_userid,
        'filterstatus'   => $filter_status,
        'filtergroupid'  => $filter_groupid,
        'filtercohortid' => $filter_cohortid,
        'filteroverride' => $filter_override,
    ]);

    $table = new flexible_table('asyncwatch-report-' . $courseid);
    $table->define_baseurl(new moodle_url($pageurl, $filter_params));

    // Column keys and headers.
    $cols = [
        'rulename',
        'deadline',
        'default_warn',
        'learner',
        'parts_required',
        'part_progress',
        'status',
        'met_on',
        'lastaccess',
        'override_deadline',
        'override_warn',
    ];
    $headers = [
        get_string('rulename',         'local_asyncwatch'),
        get_string('default_deadline', 'local_asyncwatch'),
        get_string('default_warn',     'local_asyncwatch'),
        get_string('learner',          'local_asyncwatch'),
        get_string('parts_required',   'local_asyncwatch'),
        get_string('part_progress',    'local_asyncwatch'),  // merged: shows fraction + bar
        get_string('status',           'local_asyncwatch'),
        get_string('rule_met_on',      'local_asyncwatch'),
        get_string('last_activity',    'local_asyncwatch'),
        get_string('override_deadline','local_asyncwatch'),
        get_string('override_warn',    'local_asyncwatch'),
    ];

    $table->define_columns($cols);
    $table->define_headers($headers);

    // Sortable columns.
    $table->sortable(true, 'rulename', SORT_ASC);
    $table->no_sorting('default_warn');
    $table->no_sorting('parts_required');
    $table->no_sorting('part_progress');
    $table->no_sorting('override_deadline');
    $table->no_sorting('override_warn');

    $table->set_attribute('class', 'generaltable asyncwatch-report');
    $table->collapsible(false);
    $table->initialbars(true);
    $table->pagesize(25, count($rows));
    $table->setup();

    // Determine sort order from flexible_table's own state.
    $sort_col = $table->get_sort_columns(); // [col => SORT_ASC/SORT_DESC]
    $sort_key = array_key_first($sort_col) ?? 'rulename';
    $sort_asc = ($sort_col[$sort_key] ?? SORT_ASC) === SORT_ASC;

    $sort_map = [
        'rulename'   => fn($r) => strtolower(format_string($r->rule->name)),
        'deadline'   => fn($r) => $r->rule->deadline,
        'learner'    => fn($r) => strtolower(fullname($r->user)),
        'parts_done' => fn($r) => $r->done,
        'status'     => fn($r) => $r->status,
        // Unmet rules sort after every met one; "met, date unknown" first.
        'met_on'     => fn($r) => $r->met['met'] ? (int)($r->met['time'] ?? 0) : PHP_INT_MAX,
        'lastaccess' => fn($r) => $r->lastaccess,
    ];

    if (isset($sort_map[$sort_key])) {
        $fn = $sort_map[$sort_key];
        usort($rows, function($a, $b) use ($fn, $sort_asc) {
            $va = $fn($a); $vb = $fn($b);
            $cmp = is_string($va) ? strcmp($va, $vb) : ($va <=> $vb);
            return $sort_asc ? $cmp : -$cmp;
        });
    }

    // $table->pagesize() above only sets the pager's total-row count and
    // per-page size for rendering the pagination bar — it does not slice
    // the data. Since this table doesn't use query_db(), that's on us: the
    // pager showed 25 rows at a time while every filtered row was still
    // being built and echoed out below on every request. Slice to the
    // requested page here, after sorting the full set, before rendering.
    $aw_page    = optional_param('page', 0, PARAM_INT);
    $aw_perpage = 25;
    $rows_page  = array_slice($rows, $aw_page * $aw_perpage, $aw_perpage);

    // Helpers.
    $fmt_warn = function(?int $wm): string {
        if ($wm === null || $wm <= 0) return '—';
        if ($wm % (7*24*60) === 0) { $n = $wm/(7*24*60); return $n . ' week(s)'; }
        if ($wm % (24*60)   === 0) { $n = $wm/(24*60);   return $n . ' day(s)'; }
        if ($wm % 60        === 0) { $n = $wm/60;         return $n . ' hour(s)'; }
        return $wm . ' minute(s)';
    };

    $status_cfg = [
        'completed' => ['class' => 'badge badge-success bg-success text-white',  'style' => 'font-size:0.95em;'],
        'ok'        => ['class' => 'badge badge-info bg-info text-white',         'style' => 'font-size:0.95em;'],
        'warning'   => ['class' => 'badge badge-warning bg-warning',              'style' => 'font-size:0.95em;'],
        'breach'    => ['class' => 'badge badge-danger bg-danger text-white',     'style' => 'font-size:0.95em;'],
    ];

    $datefmt = get_string('aw_datetimefmt', 'local_asyncwatch');

    foreach ($rows_page as $row) {
        $sc    = $status_cfg[$row->status];
        $badge = html_writer::tag('span',
            get_string('status_' . $row->status, 'local_asyncwatch'),
            ['class' => $sc['class'], 'style' => $sc['style']]
        );

        $rule_cell = format_string($row->rule->name);
        if (!$row->rule->enabled) {
            $rule_cell .= ' ' . html_writer::tag('span',
                get_string('rule_disabled_badge', 'local_asyncwatch'),
                ['class' => 'badge badge-secondary bg-secondary text-white ml-1', 'style' => 'font-size:0.95em;']
            );
        }

        // Default warn cell.
        $def_warn_mins = (int)$row->rule->warn_hours;
        if ($def_warn_mins > 0) {
            $def_warn_start    = $row->rule->deadline - ($def_warn_mins * MINSECS);
            $default_warn_cell = $fmt_warn($def_warn_mins) . ' (' . userdate($def_warn_start, $datefmt) . ')';
        } else {
            $default_warn_cell = '—';
        }

        // Override deadline cell.
        $override_cell = $row->has_override
            ? html_writer::tag('span', userdate($row->eff_deadline, $datefmt),
                ['class' => 'badge badge-warning bg-warning', 'style' => 'font-size:0.95em;',
                 'title' => get_string('override_active', 'local_asyncwatch')])
            : html_writer::tag('em', get_string('override_none', 'local_asyncwatch'), ['class' => 'text-muted']);

        // Override warn cell.
        if ($row->has_override && $row->override_warn > 0) {
            $ov_warn_start      = $row->eff_deadline - ($row->override_warn * MINSECS);
            $override_warn_cell = html_writer::tag('span',
                $fmt_warn($row->override_warn) . ' (' . userdate($ov_warn_start, $datefmt) . ')',
                ['class' => 'badge badge-warning bg-warning', 'style' => 'font-size:0.95em;']);
        } else {
            $override_warn_cell = html_writer::tag('em', '—', ['class' => 'text-muted']);
        }

        // Merged progress bar — positional green segments with fraction overlaid.
        $tooltip_lines     = [];
        $total_parts_count = count($parts);
        $done_count        = 0;
        $bar_segments      = '';
        foreach ($parts as $part) {
            $done_part       = $row->parts[$part->id] ?? false;
            $pname           = format_string($part->name);
            $ptime           = $done_part ? ($row->part_times[$part->id] ?? null) : null;
            $tooltip_lines[] = ($done_part ? '✓' : '✗') . ' ' . $pname
                . ($ptime ? ' (' . userdate($ptime, $datefmt) . ')' : '');
            if ($done_part) $done_count++;
            $seg_color = $done_part ? '#28a745' : '#dee2e6';
            $seg_w     = round(100 / max(1, $total_parts_count), 4);
            $bar_segments .= '<span style="display:inline-block;width:' . $seg_w . '%;height:100%;background:' . $seg_color . ';border-right:1px solid #fff;"></span>';
        }
        $label   = $done_count . ' / ' . $total_parts_count;
        // Store tooltip data in a data attribute — rendered via JS popover.
        $parts_data = [];
        foreach ($tooltip_lines as $tl) {
            $parts_data[] = htmlspecialchars($tl, ENT_QUOTES);
        }
        $data_parts = implode('|', $parts_data);
        $progress_bar = '<div class="aw-progress-bar"'
            . ' data-parts="' . $data_parts . '"'
            . ' data-done="' . $done_count . '"'
            . ' style="position:relative;width:140px;height:22px;border-radius:4px;overflow:hidden;border:1px solid #ced4da;cursor:pointer;display:flex;">'
            . $bar_segments
            . '<span style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:0.78em;font-weight:600;color:#333;line-height:1;text-shadow:0 0 3px #fff,0 0 3px #fff;">'
            . s($label) . '</span>'
            . '</div>';

        $row_data = [
            $rule_cell,
            userdate($row->rule->deadline, $datefmt),
            $default_warn_cell,
            html_writer::link(
                new moodle_url('/user/view.php', ['id' => $row->user->id, 'course' => $courseid]),
                s(fullname($row->user))
            ),
            $row->rule->parts_required . ' / ' . $row->total,
            $progress_bar,
            $badge,
            $row->met['met']
                ? ($row->met['time'] ? userdate($row->met['time'], $datefmt)
                    : html_writer::tag('em', get_string('rule_met_unknown', 'local_asyncwatch'), ['class' => 'text-muted']))
                : html_writer::tag('em', '—', ['class' => 'text-muted']),
            $row->lastaccess ? userdate($row->lastaccess, $datefmt)
                             : html_writer::tag('em', get_string('never', 'moodle')),
            $override_cell,
            $override_warn_cell,
        ];

        // Apply opacity to disabled rule rows.
        if (!$row->rule->enabled) {
            $table->add_data($row_data, 'dimmed_text');
        } else {
            $table->add_data($row_data);
        }
    }

    $table->finish_output();
}

// Custom progress bar hover popup — fully controlled, no Bootstrap tooltip issues.
echo '<style>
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

echo $OUTPUT->footer();