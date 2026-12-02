<?php
/**
 * Event observers for local_asyncwatch.
 *
 * @package    local_asyncwatch
 * @copyright 2026 Inns of Court College of Advocacy (Part of COIC)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\course_module_deleted',
        'callback'  => '\local_asyncwatch\observer::course_module_deleted',
    ],
    [
        'eventname' => '\core\event\course_deleted',
        'callback'  => '\local_asyncwatch\observer::course_deleted',
    ],
];