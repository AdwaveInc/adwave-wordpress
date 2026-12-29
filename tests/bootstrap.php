<?php
/**
 * Loads the installed site. Prepended, not a PHPUnit bootstrap: WordPress needs
 * global scope.
 *
 * @package Adwave
 */

$_SERVER['HTTP_HOST'] = 'shop.test';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
