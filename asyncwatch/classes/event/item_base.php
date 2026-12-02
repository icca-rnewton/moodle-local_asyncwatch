<?php
/**
 * Base for the AsyncWatch "item changed" events.
 *
 * One event per action (created / updated / deleted), shared by every kind
 * of AsyncWatch item — parts, rules, group and cohort overrides, and the
 * cross-course equivalents — rather than eighteen near-identical classes.
 * The kind of item travels in 'other'.
 *
 * other:
 *  - itemtype: part | rule | rule_override | rule_cohort_override |
 *              global_rule | global_rule_override
 *  - itemid:   the item's id in its own table
 *  - name:     a readable label at the time of the change, so a deleted
 *              item can still be identified in the log
 *
 * @package    local_asyncwatch
 * @copyright 2026 Inns of Court College of Advocacy (Part of COIC)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_asyncwatch\event;

defined('MOODLE_INTERNAL') || die();

abstract class item_base extends \core\event\base {

    /** @var string[] Kinds of item these events describe. */
    const ITEM_TYPES = ['part', 'rule', 'rule_override', 'rule_cohort_override',
        'global_rule', 'global_rule_override'];

    protected function init() {
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Build the event for one item.
     */
    public static function for_item(string $itemtype, int $itemid, string $name, \context $context): self {
        return static::create([
            'context' => $context,
            'other'   => ['itemtype' => $itemtype, 'itemid' => $itemid, 'name' => $name],
        ]);
    }

    protected function validate_data() {
        parent::validate_data();
        foreach (['itemtype', 'itemid', 'name'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
        if (!in_array($this->other['itemtype'], self::ITEM_TYPES, true)) {
            throw new \coding_exception('Unknown AsyncWatch item type: ' . $this->other['itemtype']);
        }
    }

    /**
     * "rule 'Civil Unit 1: Rule 1' (id 12)" — for get_description().
     */
    protected function item_phrase(): string {
        return str_replace('_', ' ', $this->other['itemtype'])
            . " '" . $this->other['name'] . "' (id " . (int)$this->other['itemid'] . ')';
    }

    public function get_url() {
        if ($this->contextlevel == CONTEXT_COURSE) {
            return new \moodle_url('/local/asyncwatch/manage.php', ['courseid' => $this->courseid]);
        }
        return new \moodle_url('/local/asyncwatch/globalrules.php');
    }

    public static function get_other_mapping() {
        // Not part of course backup and restore.
        return false;
    }
}