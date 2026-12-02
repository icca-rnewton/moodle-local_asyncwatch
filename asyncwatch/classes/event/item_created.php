<?php
/**
 * An AsyncWatch part, rule or override was created. See item_base.
 *
 * @package    local_asyncwatch
 * @copyright 2026 Inns of Court College of Advocacy (Part of COIC)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_asyncwatch\event;

defined('MOODLE_INTERNAL') || die();

class item_created extends item_base {

    protected function init() {
        parent::init();
        $this->data['crud'] = 'c';
    }

    public static function get_name() {
        return get_string('event_item_created', 'local_asyncwatch');
    }

    public function get_description() {
        return "The user with id '{$this->userid}' created the AsyncWatch " . $this->item_phrase() . '.';
    }
}