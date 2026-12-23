<?php
/**
 * $Id: example-id $
 * $Hash: example-hash $
 */
$conf['default_value'] = 'from pre-header';
/* CONFIG START */
$conf['server']['name'] = $_SERVER['SERVER_NAME'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
$conf['debug_level'] = E_ALL & ~E_NOTICE;
$conf['log_facility'] = LOG_USER;
$conf['umask'] = 077;
$conf['safe_ips'] = [];
$conf['portal']['fixed_blocks'] = [];
/* CONFIG END */
$conf['post_footer'] = 'override';
