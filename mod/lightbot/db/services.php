<?php
defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_lightbot_record_progress' => [
        'classname'   => 'mod_lightbot\external\record_progress',
        'methodname'  => 'execute',
        'classpath'   => '',
        'description' => 'Record a Lightbot level completion for the current user.',
        'type'        => 'write',
        'capabilities' => 'mod/lightbot:submit',
        'ajax'        => true,
        'loginrequired' => true,
    ],
];
